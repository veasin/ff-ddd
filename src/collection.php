<?php
declare(strict_types=1);
namespace ff\ddd;

class collection{
	public const array CONCEPT = [];
	public readonly concept $concept;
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
	public function __clone(){
		$this->concept = clone $this->concept;
	}
	protected function scopeRemove(string $field, ?string $op = null): void{
		$this->concept->collection['scopes'] = array_values(array_filter($this->concept->collection['scopes'], $op === null ? fn($s) => $s[0] !== $field : fn($s) => !($s[0] === $field && $s[1] === $op)));
	}
	public function id(mixed $val): entity{
		return $this->makeEntity(['scopes' => [...$this->concept->collection['scopes'], ['id', $val, 'eq']]]);
	}
	public function create(array $data): entity{
		$set = ['scopes' => $this->concept->collection['scopes'], 'create' => $data];
		if(!empty($this->concept->pendingRef)){
			foreach($this->concept->pendingRef as $targetField => $ref){
				if(!array_key_exists($targetField, $data)) $set['create'][$targetField] = ['$ref' => "{$ref['concept']}.{$ref['field']}"];
			}
		}
		return $this->makeEntity($set, false);
	}
	public function update(array $data): static{
		$node = clone $this;
		$cur = $node->concept->collection['update'] ?? null;
		$node->concept->collection['update'] = $cur === null ? $data : [...$cur, ...$data];
		return $node;
	}
	public function findUnique(array $conds): entity{
		$set = ['scopes' => $this->concept->collection['scopes']];
		$uniques = $this->concept->collection['uniques'] ?? [];
		foreach($conds as $f => $v){
			if(!in_array($f, $uniques, true)) throw new \InvalidArgumentException("ddd: 字段 '$f' 不在 uniques 中，无法用于 findUnique");
			$set['scopes'][] = [$f, $v, 'eq'];
		}
		return $this->makeEntity($set);
	}
	private function makeEntity(array $set, bool $inheritCreate = true): entity{
		$col = $this->concept->collection;
		$keys = $inheritCreate ? ['create', 'update', 'refs', 'pending'] : ['update', 'refs', 'pending'];
		foreach($keys as $f){
			if(($col[$f] ?? null) !== null) $set[$f] = $col[$f];
		}
		if($this->concept->pendingRef !== null) $set['pendingRef'] = $this->concept->pendingRef;
		if($this->concept->viaFill !== null) $set['viaFill'] = $this->concept->viaFill;
		$entClass = $col['entity'] ?? null;
		return $entClass ? new $entClass($this->concept->name, $set) : ddd::entity($this->concept->name, $set);
	}
	public function __call(string $name, array $args): static{
		$def = $this->concept->collection['defs'][$name] ?? null;
		if($def === null) throw new \BadMethodCallException("ddd: 概念 '{$this->concept->name}' 在集合上未定义范围 '$name'");
		if($def instanceof \Closure){
			$clone = clone $this;
			$def($clone);
			return $clone;
		}
		[$field, $value] = $def;
		$op = count($def) >= 3 ? $def[2] : 'eq';
		$clone = clone $this;
		if(in_array($op, ['asc', 'desc'], true) && $value === null){
			$clone->concept->collection['order'] = $field;
			return $clone;
		}
		if($value === null && !empty($args)) $value = $args[0];
		$clone->concept->collection['scopes'][] = [$field, $value, $op];
		return $clone;
	}
	public function __get(string $name){
		throw new \Error("Undefined property: ".static::class."::\${$name}");
	}
}