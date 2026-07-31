<?php
declare(strict_types=1);
namespace ff\ddd;
class concept implements \ArrayAccess{
	public const array CONCEPT = [];
	public readonly string $type;
	public function __construct(public ?string $name = null,
		public ?array $collection = null,
		public ?array $entity = null,
		public ?array $pendingRef = null,
		public ?array $viaFill = null,
	){
		$this->name ??= static::class;
		$this->type = $entity !== null ? 'ent' : 'col';
	}
	public function offsetExists(mixed $offset): bool{
		return match ($this->type) {
			'col' => isset($this->collection[$offset]),
			'ent' => in_array($offset, ['source', 'uniques', 'mutators', 'with'], true) ? isset($this->entity[$offset]) || isset($this->collection[$offset]) : isset($this->entity[$offset]),
		};
	}
	public function offsetGet(mixed $offset): mixed{
		$val = match ($this->type) {
			'col' => $this->collection[$offset] ?? null,
			'ent' => in_array($offset, ['source', 'uniques', 'mutators', 'with'], true) ? ($this->entity[$offset] ?? $this->collection[$offset] ?? null) : ($this->entity[$offset] ?? null),
		};
		if($offset === 'source' && $val === null){
			throw new \DomainException("ddd: 概念 '{$this->name}' 未定义数据源");
		}
		return $val;
	}
	public function offsetSet(mixed $offset, mixed $value): void{
		match ($this->type) {
			'col' => $this->collection[$offset] = $value,
			'ent' => $this->entity[$offset] = $value,
		};
	}
	public function offsetUnset(mixed $offset): void{
		if($this->type === 'col') unset($this->collection[$offset]);
		else unset($this->entity[$offset]);
	}
}
