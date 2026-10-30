<?php
declare(strict_types=1);
namespace ff\ddd;

use function ff\db;

final class db{
	/**
	 * 持久化 DDD 节点（collection 或 entity）。
	 * 按以下顺序处理：
	 * 1. 先逐条插入 concept['pending'] 中的上游数据，记录生成的自增 ID；
	 * 2. 若节点为 create 态（sub['create'] 非空），合并 update/scopes/viaFill/$ref 后 INSERT；
	 * 3. 若节点为 update 态（sub['update'] 非空），按 scopes 构造 WHERE 后 UPDATE；
	 * 4. 都不满足则返回 null（无操作）。
	 * @param collection|entity $node 待持久化的 DDD 节点
	 * @param array             $opt  预留选项，当前未使用
	 * @return int|bool|null
	 *                                - int：create 成功时返回自增主键 ID
	 *                                - true：update 成功
	 *                                - false：update 条件为空或执行失败
	 *                                - null：无 create/update 态，或概念未定义 source
	 * @throws \DomainException 概念未定义 source、$ref 依赖缺失、唯一字段冲突时抛出
	 */
	public static function save(collection|entity $node, array $opt = []): int|bool|null{
		$refIds = [];
		foreach(($node->concept['pending'] ?? []) as $p){
			$data = self::resolveRefs($p['data'] ?? [], $node->concept, $refIds);
			$id = self::insertWithRules($p['concept'], $data);
			if($id !== null) $refIds[$p['concept']] = $id;
		}
		$sub = ($node->concept->type === 'ent' ? $node->concept->entity : $node->concept->collection) ?? [];
		if($create = ($sub['create'] ?? null)){
			$data = $create;
			if($update = ($sub['update'] ?? null)) $data = [...$data, ...$update];
			foreach(($sub['scopes'] ?? ($node->concept['scopes'] ?? [])) as $s){
				if(isset($s[2]) && $s[2] === 'eq' && !array_key_exists($s[0], $data)) $data[$s[0]] = $s[1];
			}
			foreach(($node->concept->viaFill ?? []) as $targetField => $ref){
				if(!array_key_exists($targetField, $data)){
					$up = ($node->concept['refs'] ?? [])[$ref['concept']][$ref['field']] ?? null;
					if($up !== null) $data[$targetField] = $up;
				}
			}
			return self::insertWithRules($node->concept->name, self::resolveRefs($data, $node->concept, $refIds));
		}
		if($update = ($sub['update'] ?? null)){
			if(!$update) return false;
			$where = self::buildWhere($node->concept);
			if(!$where) return false;
			$source = $node->concept['source'];
			return db(['UPDATE', 'from' => $source['table'], 'set' => $update, 'where' => $where], 'ok', $source['db'] ?? 'default') === true;
		}
		return null;
	}
	/**
	 * 读取单条 entity 记录。
	 * 按 concept['scopes'] 构造 WHERE，可选应用 with 关联与排序，返回首行。
	 * @param entity      $node 目标单体节点
	 * @param array       $opt  查询选项：
	 *                          - select: array  自定义字段列表，仅在未启用 with 时生效
	 *                          - sort:   string|array  排序字段或 [field => dir] 映射
	 *                          - desc:   string  排序方向，默认 'DESC'
	 * @param string|null $with 关联名，对应 concept['with'] 的键；默认 'get'
	 * @return array|null 关联数组形式的单行；无记录返回 null
	 * @throws \DomainException 概念未定义 source、with 配置不完整时抛出
	 */
	public static function get(entity $node, array $opt = [], ?string $with = null): ?array{
		$source = $node->concept['source'];
		$query = ['SELECT', 'from' => $source['table']];
		$qualify = self::applyWith($node->concept, $query, $with ?? 'get');
		if(!$qualify && isset($opt['select'])) $query['fields'] = $opt['select'];
		if($where = self::buildWhere($node->concept, $qualify)) $query['where'] = $where;
		if(array_key_exists('sort', $opt)) self::applyOrder($node->concept, $query, $qualify, $opt);
		$row = db($query, 'row', $source['db'] ?? 'default');
		return is_array($row) ? $row : null;
	}
	/**
	 * 分页读取 collection 记录，并返回总数。
	 * 若 $opt['page'] === false，则不分页，一次取回全部并返回其条数作为 count；
	 * 否则先执行 COUNT 查询得到总数，为 0 时直接返回空列表，否则按 page/max 取当前页。
	 * @param collection  $node 目标集合节点
	 * @param array       $opt  查询选项：
	 *                          - select: array  自定义字段列表，仅在未启用 with 时生效
	 *                          - sort:   string|array  排序字段或 [field => dir] 映射
	 *                          - desc:   string  排序方向，默认 'DESC'
	 *                          - page:   int|false  页码（从 1 开始）；false 表示不分页
	 *                          - max:    int  每页条数，默认 20
	 * @param string|null $with 关联名，对应 concept['with'] 的键；默认 'list'
	 * @return array{count:int, list:array}
	 *   - count：符合 scopes 的总记录数（page === false 时为实际返回条数）
	 *                          - list： 当前页的记录数组，每项为关联数组
	 * @throws \DomainException 概念未定义 source、with 配置不完整时抛出
	 */
	public static function list(collection $node, array $opt = [], ?string $with = null): array{
		$source = $node->concept['source'];
		$query = ['SELECT', 'from' => $source['table']];
		$qualify = self::applyWith($node->concept, $query, $with ?? 'list');
		if(!$qualify && isset($opt['select'])) $query['fields'] = $opt['select'];
		$where = self::buildWhere($node->concept, $qualify);
		if($where) $query['where'] = $where;
		self::applyOrder($node->concept, $query, $qualify, $opt);
		$dbn = $source['db'] ?? 'default';
		$page = $opt['page'] ?? 1;
		$max = $opt['max'] ?? 20;
		if($page === false){
			$list = db($query, 'list', $dbn);
			return ['count' => \count($list ?? []), 'list' => $list ?? []];
		}
		$count = self::count($node);
		if($count === 0) return ['count' => 0, 'list' => []];
		$query['limit'] = $max;
		$query['offset'] = ($page - 1) * $max;
		$list = db($query, 'list', $dbn);
		return ['count' => $count, 'list' => is_array($list) ? $list : []];
	}
	/**
	 * 统计 collection 符合 scopes 的记录总数。
	 * @param collection $node 目标集合节点
	 * @return int 记录总数；查询失败或结果非数值时返回 0
	 * @throws \DomainException 概念未定义 source 时抛出
	 */
	public static function count(collection $node): int{
		$source = $node->concept['source'];
		$query = ['SELECT', 'fields' => [['COUNT', '*']], 'from' => $source['table']];
		if($where = self::buildWhere($node->concept)) $query['where'] = $where;
		$n = db($query, 'value', $source['db'] ?? 'default');
		return is_numeric($n) ? (int)$n : 0;
	}
	/**
	 * 删除 collection 或 entity 对应的记录。
	 * 若节点处于未落库状态（存在 create 态或 pending/pendingRef/viaFill），
	 * 仅清理内存中的待写入状态并返回 true，不执行 DELETE；
	 * 否则按 scopes 构造 WHERE 执行 DELETE。
	 * @param collection|entity $node 目标节点
	 * @return bool
	 *                                - true：DELETE 成功，或已清理未落库状态
	 *                                - false：WHERE 为空（拒绝全表删除）或执行失败
	 * @throws \DomainException 概念未定义 source 时抛出
	 */
	public static function delete(collection|entity $node): bool{
		$sub = ($node instanceof collection ? $node->concept->collection : $node->concept->entity) ?? [];
		if(($sub['create'] ?? null) || !empty($node->concept['pending'] ?? []) || !empty($node->concept['pendingRef'] ?? []) || !empty($node->concept->viaFill ?? [])){
			if($sub){
				$sub['pending'] = [];
				unset($sub['create']);
			}
			$node->concept->pendingRef = null;
			$node->concept->viaFill = null;
			return true;
		}
		$source = $node->concept['source'];
		if(!$where = self::buildWhere($node->concept)) return false;
		return db(['DELETE', 'from' => $source['table'], 'where' => $where], 'ok', $source['db'] ?? 'default') === true;
	}
	/**
	 * 判断 entity 对应记录是否存在。
	 * 按 scopes 构造 WHERE 执行 COUNT 查询，条数 > 0 即存在；WHERE 为空时直接返回 false。
	 * @param entity $node 目标单体节点
	 * @return bool 存在返回 true；无 scopes 或查询失败返回 false
	 * @throws \DomainException 概念未定义 source 时抛出
	 */
	public static function exists(entity $node): bool{
		$source = $node->concept['source'];
		if(!$where = self::buildWhere($node->concept)) return false;
		$n = db(['SELECT', 'fields' => [['COUNT', '*']], 'from' => $source['table'], 'where' => $where], 'value', $source['db'] ?? 'default');
		return is_numeric($n) && (int)$n > 0;
	}
	private static function resolveRefs(array $data, concept $c, array &$refIds): array{
		foreach($data as $field => $val){
			if(is_array($val) && isset($val['$ref']) && is_string($val['$ref'])){
				[$refConcept, $f] = explode('.', $val['$ref'], 2);
				if(isset($refIds[$refConcept])) $data[$field] = $refIds[$refConcept];
				elseif(isset(($c['refs'] ?? [])[$refConcept][$f])) $data[$field] = $c['refs'][$refConcept][$f];
				else throw new \DomainException("ddd: 依赖 '{$val['$ref']}' 缺失（上游未落库或值未提供）");
			}
		}
		return $data;
	}
	private static function insertWithRules(string $concept, array $data): ?int{
		$reg = ddd::registry($concept);
		$cfg = $reg ? (is_string($reg[0]) ? ($reg[0]::CONCEPT ?? []) : ($reg[0] ?? [])) : [];
		if(!isset($cfg['source'])) return null;
		foreach(($cfg['mutators'] ?? []) as $field => $fn){
			if(array_key_exists($field, $data) && $fn instanceof \Closure) $data[$field] = $fn($data[$field]);
		}
		$primary = $cfg['source']['primary'] ?? 'id';
		foreach(($cfg['uniques'] ?? ['id']) as $field){
			if($field === $primary || !array_key_exists($field, $data)) continue;
			$q = ['SELECT', 'fields' => [['COUNT', '*']], 'from' => $cfg['source']['table'], 'where' => [$field => $data[$field]]];
			$n = db($q, 'value', $cfg['source']['db'] ?? 'default');
			if(is_numeric($n) && (int)$n > 0) throw new \DomainException("ddd: 字段 '$field' 值重复（概念 '$concept'）");
		}
		$id = db(['INSERT', 'table' => $cfg['source']['table'], 'value' => $data], 'id', $cfg['source']['db'] ?? 'default');
		return is_numeric($id) ? (int)$id : null;
	}
	private static function buildWhere(concept $c, string $qualify = ''): array{
		$conditions = [];
		foreach(($c['scopes'] ?? []) as $s){
			if(!isset($s[0]) || !isset($s[1]) || !isset($s[2])) continue;
			[$field, $value, $op] = $s;
			$rf = $qualify . ($field === 'id' ? ($c['source']['primary'] ?? 'id') : $field);
			$conditions[] = in_array($op, ['in', 'not_in'], true) ? [$op, $rf, ...(array)$value] : [$op, $rf, $value];
		}
		return $conditions;
	}
	private static function applyWith(concept $c, array &$query, ?string $name): string{
		if($name === null) return '';
		$joins = ($c['with'] ?? [])[$name] ?? [];
		if(!$joins) return '';
		$source = $c['source'];
		$q = preg_match('/^(.+?)\s+([a-zA-Z_$][a-zA-Z0-9_$]*)$/', $source['table'], $m) ? $m[2] : $source['table'];
		$query['fields'] = ["{$q}.*"];
		$query['join'] = [];
		foreach($joins as $alias => $jd){
			if($jd === null) continue;
			$reg = ddd::registry($jd['concept'] ?? '');
			$tCfg = $reg ? (is_string($reg[0]) ? ($reg[0]::CONCEPT ?? []) : ($reg[0] ?? [])) : [];
			$tTable = $tCfg['source']['table'] ?? null;
			if($tTable === null) throw new \DomainException("ddd: with '{$alias}' 关联概念未定义数据源");
			$via = $jd['via'] ?? [];
			if(!$via) throw new \DomainException("ddd: with '{$alias}' 缺少 via 配置");
			$on = [];
			foreach($via as $tf => $cf) $on["{$alias}.{$tf}"] = "{$q}.{$cf}";
			$query['join'][] = ['table' => [$alias => $tTable], 'on' => $on, 'type' => $jd['type'] ?? 'LEFT'];
			$fields = $jd['fields'] ?? null;
			if($fields === null) $query['fields'][] = "{$alias}.*";
			else foreach($fields as $k => $f) $query['fields'][is_string($k) ? $k : \count($query['fields'])] = "{$alias}.{$f}";
		}
		return "{$q}.";
	}
	private static function applyOrder(concept $c, array &$query, string $qualify, ?array $options = []): void{
		$order = $options['sort'] ?? ($c['order'] ?? null);
		if(!$order) return;
		$desc = $options['desc'] ?? 'DESC';
		if(is_string($order)) $order = [$order => $desc];
		$query['order'] = [];
		foreach($order as $field => $dir){
			$field = (string)$field;
			$rf = $qualify . ($field === 'id' ? ($c['source']['primary'] ?? 'id') : $field);
			$query['order'][$rf] = is_int($dir) ? $dir : (string)$dir;
		}
	}
}