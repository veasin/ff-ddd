<?php
declare(strict_types=1);
namespace ff\ddd\concept;

use ff\ddd\concept;
use ff\ddd\trigger\collection as collectionTrigger;

/**
 * 集合视图（concept 子类）：范围方法（__call 兜底 scopes）+ 唯一化转 entity + then→collectionTrigger。
 * 状态全在 concept，本类方法直接操作自身（无 $c 中间层）。then 前只构建概念，不执行数据操作。
 */
class collection extends concept{
	// —— 范围方法（仅集合视图可操作 scopes）—— //
	/** 范围：移除某一项（field 匹配，op 可选；不传 op 清该 field 全部） */
	protected function scopeRemove(string $field, ?string $op = null): void{
		$this->scopes = array_values(array_filter($this->scopes, $op === null ? fn($s) => $s[0] !== $field : fn($s) => !($s[0] === $field && $s[1] === $op)));
	}
	// —— 视图方法 —— //
	/** 范围添加 id = val（强调单体），返回 entity 视图（克隆状态，隔离） */
	public function id(mixed $val): entity{
		$this->scopes[] = ['id', $val, 'eq'];
		return $this->fork($this->entity ?? entity::class);
	}
	/** 追加当前概念自身构造数据，转 entity 视图（克隆状态，隔离） */
	public function create(array $data): entity{
		foreach($this->pendingRef as $targetField => $ref){
			if(!array_key_exists($targetField, $data)) $data[$targetField] = ['$ref' => "{$ref['concept']}.{$ref['field']}"];
		}
		$this->pendingRef = [];
		$this->create = $data;
		return $this->fork($this->entity ?? entity::class);
	}
	/** 待修改字段（集合/单体通用） */
	public function update(array $data): static{
		$this->update = $this->update === null ? $data : [...$this->update, ...$data];
		return $this;
	}
	/** 复合唯一查找：校验 ∈ uniques，逐字段 scopeAdd，转 entity 视图 */
	public function findUnique(array $conds): entity{
		foreach($conds as $f => $v){
			if(!in_array($f, $this->uniques, true)) throw new \InvalidArgumentException("ddd: 字段 '$f' 不在 uniques 中，无法用于 findUnique");
			$this->scopes[] = [$f, $v, 'eq'];
		}
		return $this->fork($this->entity ?? entity::class);
	}
	/** 范围方法兜底（配置 defs），未匹配则报错 */
	public function __call(string $name, array $args): static{
		$def = $this->defs[$name] ?? null;
		if($def === null) throw new \BadMethodCallException("ddd: 概念 '{$this->name}' 在集合上未定义范围 '$name'");
		if($def instanceof \Closure){
			$def($this);
			return $this;
		}
		[$field, $value] = $def;
		$op = count($def) >= 3 ? $def[2] : 'eq';
		// 排序型范围（op 为 asc/desc 且 value 为 null）→ 落到 order
		if(in_array($op, ['asc', 'desc'], true) && $value === null){
			$this->order = $field;
			return $this;
		}
		if($value === null && !empty($args)) $value = $args[0];
		$this->scopes[] = [$field, $value, $op];
		return $this;
	}
	/** 触发：返回集合触发对象（数据操作层） */
	public object $then {
		get => new ($this->trigger ?? collectionTrigger::class)(clone $this);
	}
}
