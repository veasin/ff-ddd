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
			$rf = $this->realField($field);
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
		if(is_string($order)) $query['order'] = [$this->realField($order) => $desc];
		elseif(is_array($order)){
			$query['order'] = [];
			foreach($order as $field => $dir) $query['order'][$this->realField((string)$field)] = strtoupper((string)$dir);
		}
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
