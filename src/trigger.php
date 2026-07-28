<?php
declare(strict_types=1);
namespace ff\ddd;

use function ff\db;

/**
 * 触发基类：then 之后的数据操作层。持 concept（配置+链状态），
 * 构建 SQL 并交 ff\db() 执行。抽象与数据操作分离：节点管构建，trigger 管执行。
 */
abstract class trigger{
	protected const OP_MAP = [
		'eq' => '=',
		'ne' => '!=',
		'gt' => '>',
		'ge' => '>=',
		'lt' => '<',
		'le' => '<=',
		'like' => 'LIKE',
		'in' => 'IN',
		'not_in' => 'NOT IN',
		'is_null' => 'IS NULL',
		'not_null' => 'IS NOT NULL',
	];
	public function __construct(protected concept $concept){}
	protected function configName(): string{
		return $this->concept->source['db'] ?? 'default';
	}
	protected function realField(string $field): string{
		return $field === 'id' ? ($this->concept->source['primary'] ?? 'id') : $field;
	}
	protected function buildWhere(): array{
		$clauses = [];
		$params = [];
		foreach($this->concept->scopes as $s){
			[$f, $val, $op] = $s;
			$rf = $this->realField($f);
			if($op === 'is_null' || $op === 'not_null'){
				$clauses[] = "$rf " . self::OP_MAP[$op];
				continue;
			}
			$sqlOp = self::OP_MAP[$op] ?? '=';
			if($op === 'in' || $op === 'not_in'){
				$vals = (array)$val;
				$clauses[] = "$rf $sqlOp (" . implode(',', array_fill(0, count($vals), '?')) . ')';
				$params = [...$params, ...$vals];
				continue;
			}
			$clauses[] = "$rf $sqlOp ?";
			$params[] = $val;
		}
		return [implode(' AND ', $clauses), $params];
	}
	protected function orderSql(): string{
		$order = $this->concept->order;
		if(!$order) return '';
		// string 简写：单字段升序（≡ {field:'asc'}）
		if(is_string($order)) return ' ORDER BY ' . $this->realField($order) . ' ASC';
		// 对象：多字段 {field: dir}
		if(is_array($order)){
			$parts = [];
			foreach($order as $field => $dir){
				$parts[] = $this->realField((string)$field) . ' ' . strtoupper((string)$dir);
			}
			return ' ORDER BY ' . implode(', ', $parts);
		}
		return '';
	}
	/**
	 * 写入前处理（纯数据层）：mutators 字段转换 + 顶层 uniques 查重。
	 * 铁律 #1：查重属于触发层职责，concept 层不碰数据库。
	 */
	protected function applyRules(string $conceptName, array $data): array{
		$cfg = ddd::registry($conceptName);
		if(is_string($cfg)) $cfg = $cfg::CONCEPT;
		if(!$cfg) return $data;
		$mutators = $cfg['mutators'] ?? [];
		foreach($mutators as $field => $fn){
			if(array_key_exists($field, $data) && $fn instanceof \Closure){
				$data[$field] = $fn($data[$field]);
			}
		}
		// 唯一键查重：顶层 uniques 驱动，跳过主键
		$primary = $cfg['source']['primary'] ?? 'id';
		foreach(($cfg['uniques'] ?? ['id']) as $field){
			if($field === $primary) continue;
			if(array_key_exists($field, $data)){
				$table = $cfg['source']['table'];
				$n = db("SELECT COUNT(*) FROM $table WHERE $field = ?", [$data[$field]], 'value', $this->configName());
				if(is_numeric($n) && (int)$n > 0){
					throw new \DomainException("ddd: 字段 '$field' 值重复（概念 '$conceptName'）");
				}
			}
		}
		return $data;
	}
	protected function applyUpdate(): bool{
		[$where, $params] = $this->buildWhere();
		if(!$where) return false;
		$sets = [];
		$setParams = [];
		$fields = $this->concept->update ?? [];
		foreach($fields as $f => $v){
			$sets[] = "$f = ?";
			$setParams[] = $v;
		}
		$sql = 'UPDATE ' . $this->concept->source['table'] . ' SET ' . implode(', ', $sets) . " WHERE $where";
		return db($sql, [...$setParams, ...$params], 'ok', $this->configName()) === true;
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
				elseif(isset($this->concept->refs[$concept][$f])){
					$data[$field] = $this->concept->refs[$concept][$f];
				}
				else{
					throw new \DomainException("ddd: 依赖 '{$val['$ref']}' 缺失（上游未落库或值未提供）");
				}
			}
		}
		return $data;
	}
	protected function insert(string $conceptName, array $data): ?int{
		$cfg = ddd::registry($conceptName);
		if(is_string($cfg)) $cfg = $cfg::CONCEPT;
		$cfg = $cfg ?? $this->concept->__serialize();
		$table = $cfg['source']['table'];
		$cols = array_keys($data);
		$place = implode(', ', array_fill(0, count($cols), '?'));
		$sql = "INSERT INTO $table (" . implode(', ', $cols) . ") VALUES ($place)";
		$id = db($sql, array_values($data), 'id', $this->configName());
		return is_numeric($id) ? (int)$id : null;
	}
	/**
	 * 持久化：解析依赖链（pending + $ref 引用图），按序插入（上游先于下游），回填自增 id；
	 * 当前概念（落点）自身态由 create/update 字段推导（不进 pending）。
	 */
	public function persist(): int|bool|null{
		$refIds = [];
		// 1. pending 上游 create 态：按序插入，回填自增 id 供下游 $ref
		foreach($this->concept->pending as $p){
			$concept = $p['concept'];
			$data = $this->resolveRefs($p['data'] ?? [], $refIds);
			$data = $this->applyRules($concept, $data);
			$id = $this->insert($concept, $data);
			if($id !== null) $refIds[$concept] = $id;
		}
		// 2. 当前概念（落点）：create 态 → INSERT（合并 update）；否则仅 update 态
		if($this->concept->create !== null){
			$data = $this->concept->create;
			if($this->concept->update !== null) $data = [...$data, ...$this->concept->update];
			// 关系传入的 concrete scope（如 id(5)）随 refs 合并进插入数据
			foreach($this->concept->scopes as $s){
				if($s[2] === 'eq' && !array_key_exists($s[0], $data)) $data[$s[0]] = $s[1];
			}
			// 关系已知值（viaFill）：上游瞬态包填入当前 create 对应字段
			foreach($this->concept->viaFill as $targetField => $ref){
				if(!array_key_exists($targetField, $data)){
					$up = $this->concept->refs[$ref['concept']][$ref['field']] ?? null;
					if($up !== null) $data[$targetField] = $up;
				}
			}
			$data = $this->resolveRefs($data, $refIds);
			$data = $this->applyRules($this->concept->name, $data);
			return $this->insert($this->concept->name, $data);
		}
		// 3. 仅更新态
		if($this->concept->update !== null) return $this->applyUpdate();
		return null;
	}
}
