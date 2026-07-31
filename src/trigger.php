<?php
declare(strict_types=1);
namespace ff\ddd;

use function ff\db;

/**
 * 触发基类：then 之后的数据操作层。持 concept（配置+链状态），
 * 通过 sql() 数组构建查询并交 ff\db() 执行。抽象与数据操作分离：节点管构建，trigger 管执行。
 */
abstract class trigger{
	public function __construct(protected concept $concept){}
	/** with join 生效时，主表 where/order 字段的前缀（主表无别名，用表名限定防歧义） */
	protected string $qualify = '';
	private function conceptFor(string $name): concept{
		$reg = ddd::registry($name);
		if($reg === null) return $this->concept;
		[$colCfg, $entCfg] = $reg;
		$colArr = is_string($colCfg) ? ($colCfg::CONCEPT ?? []) : ($colCfg ?? []);
		$entArr = is_string($entCfg) ? ($entCfg::CONCEPT ?? []) : ($entCfg ?? []);
		return new concept($name, $colArr, $entArr);
	}
	protected function realField(string $field): string{
		return $field === 'id' ? (($this->concept['source'] ?? [])['primary'] ?? 'id') : $field;
	}
	/** concept scopes → sql() where 条件（expression 格式） */
	protected function buildWhere(): array{
		$conditions = [];
		foreach(($this->concept['scopes'] ?? []) as [$field, $value, $op]){
			$rf = $this->qualify . $this->realField($field);
			$conditions[] = match ($op) {
				'eq' => ['eq', $rf, $value],
				'ne' => ['ne', $rf, $value],
				'gt' => ['gt', $rf, $value],
				'ge' => ['ge', $rf, $value],
				'lt' => ['lt', $rf, $value],
				'le' => ['le', $rf, $value],
				'like' => ['like', $rf, $value],
				'in' => ['in', $rf, ...(array)$value],
				'not_in' => ['not in', $rf, ...(array)$value],
				'is_null' => ['isnull', $rf],
				'not_null' => ['is not null', $rf],
			};
		}
		return $conditions;
	}
	/** 应用排序到查询数组（options sort/desc 覆盖 concept order） */
	protected function applyOrder(array &$query, ?array $options = []): void{
		$order = $options['sort'] ?? $this->concept['order'] ?? null;
		if(!$order) return;
		$desc = $options['desc'] ?? 'DESC';
		if(is_string($order)) $query['order'] = [$this->qualify . $this->realField($order) => $desc];
		elseif(is_array($order)){
			$query['order'] = [];
			foreach($order as $field => $dir) $query['order'][$this->qualify . $this->realField((string)$field)] = strtoupper((string)$dir);
		}
	}
	/** 解析目标概念的源表名（lv0 数组 / lv1 类），未定义或无 source 返回 null */
	private function tableFor(string $name): ?string{
		$reg = ddd::registry($name);
		if($reg === null) return null;
		[$colCfg] = $reg;
		$arr = is_string($colCfg) ? ($colCfg::CONCEPT ?? []) : ($colCfg ?? []);
		return $arr['source']['table'] ?? null;
	}
	/** 主表限定符：source.table 带别名（如 'posts p'）取别名，否则取表名 */
	private function qualifierFor(array $source): string{
		return preg_match('/^(.+?)\s+([a-zA-Z_$][a-zA-Z0-9_$]*)$/', $source['table'], $m)
			? $m[2] : $source['table'];
	}
	/**
	 * 应用 with 查询级联：把 concept['with'][$name] 段翻译为 join 查询。
	 * 主表不设别名（字段用限定符限定：表带别名用别名，否则用表名）；join 表别名 = 关联名（配置 key）。
	 * fields 为字段列表 → 直接输出 "{别名}.{字段}"（不设别名，重名自然覆盖）；
	 * fields 为 "输出键 => 字段" → 重命名，输出 "{别名}.{字段}" AS "{输出键}"。
	 * ON 条件中当前概念字段用主表限定符限定（防 join 表同名列歧义）；
	 * 生效时改写 $query['fields']/$query['join'] 并返回 true，$name 为 null、段缺失或为空则不改写返回 false。
	 */
	protected function applyWith(array &$query, ?string $name): bool{
		$this->qualify = '';
		if($name === null) return false;
		$joins = ($this->concept['with'] ?? [])[$name] ?? [];
		if(!$joins) return false;
		$source = $this->concept['source'];
		$q = $this->qualifierFor($source);
		$this->qualify = "{$q}.";
		$query['fields'] = ["{$q}.*"];
		$query['join'] = [];
		foreach($joins as $alias => $jd){
			if($jd === null) continue;
			$tTable = isset($jd['concept']) ? $this->tableFor($jd['concept']) : null;
			if($tTable === null) throw new \DomainException("ddd: with '{$alias}' 关联概念未定义数据源");
			$via = $jd['via'] ?? [];
			if(!$via) throw new \DomainException("ddd: with '{$alias}' 缺少 via 配置");
			$on = [];
			foreach($via as $tf => $cf) $on["{$alias}.{$tf}"] = "{$q}.{$cf}";
			$query['join'][] = [
				'table' => [$alias => $tTable],
				'on' => $on,
				'type' => $jd['type'] ?? 'LEFT',
			];
			$fields = $jd['fields'] ?? null;
			if($fields === null) $query['fields'][] = "{$alias}.*";
			else foreach($fields as $k => $f){
				if(is_string($k)) $query['fields'][$k] = "{$alias}.{$f}";
				else $query['fields'][] = "{$alias}.{$f}";
			}
		}
		return true;
	}
	/**
	 * 写入前处理（纯数据层）：mutators 字段转换 + 顶层 uniques 查重。
	 * 铁律 #1：查重属于触发层职责，concept 层不碰数据库。
	 */
	protected function applyRules(string $conceptName, array $data): array{
		$c = $this->conceptFor($conceptName);
		if(!isset($c['source'])) return $data;
		$mutators = $c['mutators'] ?? [];
		foreach($mutators as $field => $fn){
			if(array_key_exists($field, $data) && $fn instanceof \Closure){
				$data[$field] = $fn($data[$field]);
			}
		}
		$primary = $c['source']['primary'] ?? 'id';
		foreach(($c['uniques'] ?? ['id']) as $field){
			if($field === $primary) continue;
			if(array_key_exists($field, $data)){
				$table = $c['source']['table'];
				$query = ['SELECT', 'fields' => [['COUNT', '*']], 'from' => $table, 'where' => [$field => $data[$field]]];
				$n = db($query, 'value', $c['source']['db'] ?? 'default');
				if(is_numeric($n) && (int)$n > 0){
					throw new \DomainException("ddd: 字段 '$field' 值重复（概念 '$conceptName'）");
				}
			}
		}
		return $data;
	}
	/**
	 * 解析数据中的 $ref 标记：优先取 refs 已知值；否则取 pending 回填的自增 id（若已回填）；
	 * 否则抛依赖缺失异常。data 为单条 create 字段集。
	 */
	protected function resolveRefs(array $data, array $refIds): array{
		foreach($data as $field => $val){
			if(is_array($val) && isset($val['$ref']) && is_string($val['$ref'])){
				[$concept, $f] = explode('.', $val['$ref'], 2);
				if(isset($refIds[$concept])){
					$data[$field] = $refIds[$concept];
				}
				elseif(isset(($this->concept['refs'] ?? [])[$concept][$f])){
					$data[$field] = $this->concept['refs'][$concept][$f];
				}
				else{
					throw new \DomainException("ddd: 依赖 '{$val['$ref']}' 缺失（上游未落库或值未提供）");
				}
			}
		}
		return $data;
	}
	protected function insert(string $conceptName, array $data): ?int{
		$c = $this->conceptFor($conceptName);
		if(!isset($c['source'])) throw new \DomainException("ddd: 概念 '$conceptName' 未定义数据源");
		$query = ['INSERT', 'table' => $c['source']['table'], 'value' => $data];
		$id = db($query, 'id', $c['source']['db'] ?? 'default');
		return is_numeric($id) ? (int)$id : null;
	}
	/**
	 * 持久化：解析依赖链（pending + $ref 引用图），按序插入（上游先于下游），回填自增 id；
	 * 当前概念（落点）自身态由 create/update 字段推导（不进 pending）。
	 */
	public function persist(): int|bool|null{
		$refIds = [];
		foreach(($this->concept['pending'] ?? []) as $p){
			$concept = $p['concept'];
			$data = $this->resolveRefs($p['data'] ?? [], $refIds);
			$data = $this->applyRules($concept, $data);
			$id = $this->insert($concept, $data);
			if($id !== null) $refIds[$concept] = $id;
		}
		if(($create = $this->concept['create']) !== null){
			$data = $create;
			if(($update = $this->concept['update']) !== null) $data = [...$data, ...$update];
			foreach(($this->concept['scopes'] ?? []) as $s){
				if($s[2] === 'eq' && !array_key_exists($s[0], $data)) $data[$s[0]] = $s[1];
			}
			foreach(($this->concept->viaFill ?? []) as $targetField => $ref){
				if(!array_key_exists($targetField, $data)){
					$up = ($this->concept['refs'] ?? [])[$ref['concept']][$ref['field']] ?? null;
					if($up !== null) $data[$targetField] = $up;
				}
			}
			$data = $this->resolveRefs($data, $refIds);
			$data = $this->applyRules($this->concept->name, $data);
			return $this->insert($this->concept->name, $data);
		}
		if(($fields = $this->concept['update']) !== null){
			if(!$fields) return false;
			$source = $this->concept['source'];
			$where = $this->buildWhere();
			if(!$where) return false;
			$query = ['UPDATE', 'from' => $source['table'], 'set' => $fields, 'where' => $where];
			return db($query, 'ok', $source['db'] ?? 'default') === true;
		}
		return null;
	}
}
