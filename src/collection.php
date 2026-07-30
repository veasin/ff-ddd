<?php
declare(strict_types=1);
namespace ff\ddd;

use ff\ddd\trigger\collection as collectionTrigger;

class collection{
	public const array CONCEPT = [];
	protected readonly concept $concept;
	public function __construct(?string $name = null, ?array $set = null){
		if($name !== null){
			[$colCfg, $entCfg] = ddd::registry($name);
			if(is_string($colCfg)){
				$cfg = $set ?? throw new \DomainException("ddd: 概念 '$name' 集合配置为类，缺少 $set");
				$this->concept = new concept($name, ddd::normalize($name, $cfg, 'col'), null);
				return;
			}
			$cfg = $colCfg;
			$rtPendingRef = null;
			$rtViaFill = null;
			if($set){
				$cfg = array_merge($cfg, $set);
				$rtPendingRef = $cfg['pendingRef'] ?? null;
				$rtViaFill = $cfg['viaFill'] ?? null;
				unset($cfg['pendingRef'], $cfg['viaFill']);
			}
			$this->concept = new concept($name, $cfg, null, $rtPendingRef, $rtViaFill);
		}
		elseif($set !== null){
			$cfg = ddd::normalize(static::class, $set, 'col');
			$this->concept = new concept(static::class, $cfg, null);
		}
		else{
			$cfg = ddd::normalize(static::class, static::CONCEPT ?? throw new \DomainException("ddd: 集合未定义配置"), 'col');
			$this->concept = new concept(static::class, $cfg, null);
		}
	}
	protected function scopeRemove(string $field, ?string $op = null): void{
		$this->concept->collection['scopes'] = array_values(array_filter($this->concept->collection['scopes'], $op === null ? fn($s) => $s[0] !== $field : fn($s) => !($s[0] === $field && $s[1] === $op)));
	}
	public function id(mixed $val): entity{
		$set = ['scopes' => [...$this->concept->collection['scopes'], ['id', $val, 'eq']]];
		foreach(['create', 'update', 'refs', 'pending'] as $f){
			if(($this->concept->collection[$f] ?? null) !== null) $set[$f] = $this->concept->collection[$f];
		}
		if($this->concept->pendingRef !== null) $set['pendingRef'] = $this->concept->pendingRef;
		if($this->concept->viaFill !== null) $set['viaFill'] = $this->concept->viaFill;
		$entClass = $this->concept->collection['entity'] ?? null;
		return $entClass ? new $entClass($this->concept->name, $set) : ddd::entity($this->concept->name, $set);
	}
	public function create(array $data): entity{
		$set = ['scopes' => $this->concept->collection['scopes'], 'create' => $data];
		foreach(['update', 'refs', 'pending'] as $f){
			if(($this->concept->collection[$f] ?? null) !== null) $set[$f] = $this->concept->collection[$f];
		}
		if($this->concept->pendingRef !== null) $set['pendingRef'] = $this->concept->pendingRef;
		if($this->concept->viaFill !== null) $set['viaFill'] = $this->concept->viaFill;
		if(!empty($this->concept->pendingRef)){
			foreach($this->concept->pendingRef as $targetField => $ref){
				if(!array_key_exists($targetField, $data)) $set['create'][$targetField] = ['$ref' => "{$ref['concept']}.{$ref['field']}"];
			}
		}
		$entClass = $this->concept->collection['entity'] ?? null;
		return $entClass ? new $entClass($this->concept->name, $set) : ddd::entity($this->concept->name, $set);
	}
	public function update(array $data): static{
		$cur = $this->concept->collection['update'] ?? null;
		$this->concept->collection['update'] = $cur === null ? $data : [...$cur, ...$data];
		return $this;
	}
	public function findUnique(array $conds): entity{
		$set = ['scopes' => $this->concept->collection['scopes']];
		$uniques = $this->concept->collection['uniques'];
		foreach($conds as $f => $v){
			if(!in_array($f, $uniques, true)) throw new \InvalidArgumentException("ddd: 字段 '$f' 不在 uniques 中，无法用于 findUnique");
			$set['scopes'][] = [$f, $v, 'eq'];
		}
		foreach(['create', 'update', 'refs', 'pending'] as $f){
			if(($this->concept->collection[$f] ?? null) !== null) $set[$f] = $this->concept->collection[$f];
		}
		if($this->concept->pendingRef !== null) $set['pendingRef'] = $this->concept->pendingRef;
		if($this->concept->viaFill !== null) $set['viaFill'] = $this->concept->viaFill;
		$entClass = $this->concept->collection['entity'] ?? null;
		return $entClass ? new $entClass($this->concept->name, $set) : ddd::entity($this->concept->name, $set);
	}
	public function __call(string $name, array $args): static{
		$def = $this->concept->collection['defs'][$name] ?? null;
		if($def === null) throw new \BadMethodCallException("ddd: 概念 '{$this->concept->name}' 在集合上未定义范围 '$name'");
		if($def instanceof \Closure){
			$def($this);
			return $this;
		}
		[$field, $value] = $def;
		$op = count($def) >= 3 ? $def[2] : 'eq';
		if(in_array($op, ['asc', 'desc'], true) && $value === null){
			$this->concept->collection['order'] = $field;
			return $this;
		}
		if($value === null && !empty($args)) $value = $args[0];
		$this->concept->collection['scopes'][] = [$field, $value, $op];
		return $this;
	}
	public object $then {
		get => new ($this->concept->collection['trigger'] ?? collectionTrigger::class)(clone $this->concept);
	}
}
