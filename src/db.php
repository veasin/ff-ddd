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
	 * @throws \DomainException $ref 依赖缺失时抛出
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
				if(isset($s[2]) && $s[2] === '=' && !array_key_exists($s[0], $data)) $data[$s[0]] = $s[1];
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
			$src = $node->concept->source();
			$where = self::buildWhere($node->concept, $src['MAP']);
			if(!$where) return false;
			if($src['@']['-'] !== false) $where[] = ['=', $src['@']['-'], 0];
			$set = [];
			foreach($update as $k => $v){
				$k = (string)$k;
				$set[$src['MAP'][$k === 'id' ? '#' : $k] ?? $k] = is_string($v) ? "'{$v}'" : $v;
			}
			if($src['@']['~'] !== false && !array_key_exists($src['@']['~'], $set)) $set[$src['@']['~']] = $src['TIME'] === 'ms' ? (int)floor(microtime(true) * 1000) : time();
			return db(['UPDATE', 'from' => $src['from'], 'set' => $set, 'where' => $where], 'ok', $src['DB']) === true;
		}
		return null;
	}
	/**
	 * 读取单条 entity 记录。
	 * 按 concept['scopes'] 构造 WHERE，可选应用 source.views 关联与排序，返回首行。
	 * @param entity      $node 目标单体节点
	 * @param array       $opt  查询选项：
	 *                          - fields: array  自定义字段列表，仅在未启用视图时生效
	 *                          - sort:   string|array  排序字段或 [field => dir] 映射
	 *                          - desc:   string  排序方向，默认 'DESC'
	 * @param string|null $view 视图段名，对应 source.views 的键；默认 'get'
	 * @return array|null 关联数组形式的单行；无记录返回 null
	 * @throws \DomainException 视图引用的 relations 键、目标概念或 via 缺失时抛出
	 */
	public static function get(entity $node, array $opt = [], ?string $view = null): ?array{
		$src = $node->concept->source($view ?? 'get');
		$query = ['SELECT', 'from' => $src['from']];
		if($src['fields'] !== null){
			$query['fields'] = $src['fields'];
			if($src['join']) $query['join'] = $src['join'];
		}
		elseif(isset($opt['fields'])) $query['fields'] = self::selectFields($opt['fields'], $src['MAP']);
		$where = self::buildWhere($node->concept, $src['MAP']);
		if($src['@']['-'] !== false) $where[] = ['=', $src['@']['-'], 0];
		if($where) $query['where'] = $where;
		if(array_key_exists('sort', $opt)) self::applyOrder($node->concept, $query, $opt, $src['MAP']);
		$row = db($query, 'row', $src['DB']);
		return is_array($row) ? $row : null;
	}
	/**
	 * 分页读取 collection 记录，并返回总数。
	 * 若 $opt['page'] === false，则不分页，一次取回全部并返回其条数作为 count；
	 * 否则先执行 COUNT 查询得到总数，为 0 时直接返回空列表，否则按 page/max 取当前页。
	 * @param collection  $node 目标集合节点
	 * @param array       $opt  查询选项：
	 *                          - fields: array  自定义字段列表，仅在未启用视图时生效
	 *                          - sort:   string|array  排序字段或 [field => dir] 映射
	 *                          - desc:   string  排序方向，默认 'DESC'
	 *                          - page:   int|false  页码（从 1 开始）；false 表示不分页
	 *                          - max:    int  每页条数，默认 20
	 * @param string|null $view 视图段名，对应 source.views 的键；默认 'list'
	 * @return array{count:int, list:array}
	 *   - count：符合 scopes 的总记录数（page === false 时为实际返回条数）
	 *   - list： 当前页的记录数组，每项为关联数组
	 * @throws \DomainException 视图引用的 relations 键、目标概念或 via 缺失时抛出
	 */
	public static function list(collection $node, array $opt = [], ?string $view = null): array{
		$src = $node->concept->source($view ?? 'list');
		$query = ['SELECT', 'from' => $src['from']];
		if($src['fields'] !== null){
			$query['fields'] = $src['fields'];
			if($src['join']) $query['join'] = $src['join'];
		}
		elseif(isset($opt['fields'])) $query['fields'] = self::selectFields($opt['fields'], $src['MAP']);
		$where = self::buildWhere($node->concept, $src['MAP']);
		if($src['@']['-'] !== false) $where[] = ['=', $src['@']['-'], 0];
		if($where) $query['where'] = $where;
		self::applyOrder($node->concept, $query, $opt, $src['MAP']);
		$page = $opt['page'] ?? 1;
		$max = $opt['max'] ?? 20;
		if($page === false){
			$list = db($query, 'list', $src['DB']);
			return ['count' => \count($list ?? []), 'list' => $list ?? []];
		}
		$count = self::count($node);
		if($count === 0) return ['count' => 0, 'list' => []];
		$query['limit'] = $max;
		$query['offset'] = ($page - 1) * $max;
		$list = db($query, 'list', $src['DB']);
		return ['count' => $count, 'list' => is_array($list) ? $list : []];
	}
	/**
	 * 统计 collection 符合 scopes 的记录总数。
	 * @param collection $node 目标集合节点
	 * @return int 记录总数；查询失败或结果非数值时返回 0
	 */
	public static function count(collection $node): int{
		$src = $node->concept->source();
		$query = ['SELECT', 'fields' => [['COUNT', '*']], 'from' => $src['from']];
		$where = self::buildWhere($node->concept, $src['MAP']);
		if($src['@']['-'] !== false) $where[] = ['=', $src['@']['-'], 0];
		if($where) $query['where'] = $where;
		$n = db($query, 'value', $src['DB']);
		return is_numeric($n) ? (int)$n : 0;
	}
	/**
	 * 软删除 collection 或 entity 对应的记录。
	 * 若节点处于未落库状态（存在 create 态或 pending/pendingRef/viaFill），
	 * 仅清理内存中的待写入状态并返回 true，不执行 SQL；
	 * 否则按 scopes 构造 WHERE，更新 deleted 时间戳。
	 * @param collection|entity $node 目标节点
	 * @return bool
	 *                                - true：软删除成功，或已清理未落库状态
	 *                                - false：WHERE 为空（拒绝全表删除）或执行失败
	 * @throws \DomainException 未启用 @['-'] 时抛出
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
		$src = $node->concept->source();
		if($src['@']['-'] === false) throw new \DomainException("ddd: 概念 '{$node->concept->name}' 未启用软删除");
		$where = self::buildWhere($node->concept, $src['MAP']);
		if(!$where) return false;
		if($src['@']['-'] !== false) $where[] = ['=', $src['@']['-'], 0];
		$now = $src['TIME'] === 'ms' ? (int)floor(microtime(true) * 1000) : time();
		$set = [$src['@']['-'] => $now];
		if($src['@']['~'] !== false) $set[$src['@']['~']] = $now;
		return db(['UPDATE', 'from' => $src['from'], 'set' => $set, 'where' => $where], 'ok', $src['DB']) === true;
	}
	/**
	 * 判断 entity 对应记录是否存在。
	 * 按 scopes 构造 WHERE 执行 COUNT 查询，条数 > 0 即存在；WHERE 为空时直接返回 false。
	 * @param entity $node 目标单体节点
	 * @return bool 存在返回 true；无 scopes 或查询失败返回 false
	 */
	public static function exists(entity $node): bool{
		$src = $node->concept->source();
		$where = self::buildWhere($node->concept, $src['MAP']);
		if(!$where) return false;
		if($src['@']['-'] !== false) $where[] = ['=', $src['@']['-'], 0];
		$n = db(['SELECT', 'fields' => [['COUNT', '*']], 'from' => $src['from'], 'where' => $where], 'value', $src['DB']);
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
		if($reg === null) return null;
		$cfg = $reg[0] ?? null;
		if(is_string($cfg)) $cfg = $cfg::CONCEPT ?? [];
		if(!is_array($cfg)) return null;
		foreach(($cfg['mutators'] ?? []) as $field => $fn){
			if(array_key_exists($field, $data) && $fn instanceof \Closure) $data[$field] = $fn($data[$field]);
		}
		$src = (new concept($concept, $cfg, null))->source();
		$out = [];
		foreach($data as $k => $v){
			$k = (string)$k;
			$out[$src['MAP'][$k === 'id' ? '#' : $k] ?? $k] = is_string($v) ? "'{$v}'" : $v;
		}
		$data = $out;
		$now = $src['TIME'] === 'ms' ? (int)floor(microtime(true) * 1000) : time();
		foreach(['+', '~'] as $k){
			if($src['@'][$k] === false) continue;
			if(!array_key_exists($src['@'][$k], $data)) $data[$src['@'][$k]] = $now;
		}
		$id = db(['INSERT', 'from' => $src['from'], 'value' => $data], 'id', $src['DB']);
		return is_numeric($id) ? (int)$id : null;
	}
	private static function buildWhere(concept $c, array $map = []): array{
		$conditions = [];
		foreach(($c['scopes'] ?? []) as $s){
			if(!isset($s[0]) || !array_key_exists(1, $s) || !isset($s[2])) continue;
			[$field, $value, $op] = $s;
			$f = (string)$field;
			$rf = $map[$f === 'id' ? '#' : $f] ?? $f;
			$conditions[] = match (strtoupper((string)$op)) {
				'IN', 'NOT IN' => [$op, $rf, ...array_map(fn($v) => is_string($v) ? "'{$v}'" : $v, (array)$value)],
				'IS NULL', 'IS NOT NULL' => [$op, $rf],
				default => [$op, $rf, is_string($value) ? "'{$value}'" : $value],
			};
		}
		return $conditions;
	}
	private static function selectFields(array $fields, array $map): array{
		$out = [];
		foreach($fields as $k => $f){
			$f = (string)$f;
			$col = $map[$f === 'id' ? '#' : $f] ?? $f;
			$key = is_string($k) ? $k : (($f === 'id' || $f === '#') ? 'id' : $f);
			$out[$key] = $col;
		}
		return $out;
	}
	private static function applyOrder(concept $c, array &$query, ?array $options = [], array $map = []): void{
		$order = $options['sort'] ?? ($c['order'] ?? null);
		if(!$order) return;
		$desc = $options['desc'] ?? 'DESC';
		if(is_string($order)) $order = [$order => $desc];
		$query['order'] = [];
		foreach($order as $field => $dir){
			$field = (string)$field;
			$query['order'][$map[$field === 'id' ? '#' : $field] ?? $field] = is_int($dir) ? $dir : (string)$dir;
		}
	}
}
