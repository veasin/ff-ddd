<?php
declare(strict_types=1);
namespace ff\ddd;

use ff\ddd\trigger\entity as entityTrigger;

class entity{
	public const array CONCEPT = [];
	protected readonly concept $concept;
	public function __construct(?string $name = null, ?array $set = null){
		if($name !== null){
			[$colCfg, $entCfg] = ddd::registry($name);
			if(is_string($entCfg)){
				$cfg = $set ?? throw new \DomainException("ddd: 概念 '$name' 单体配置为类，缺少 $set");
				$this->concept = new concept($name, null, ddd::normalize($name, $cfg, 'ent'));
				return;
			}
			$colArr = is_string($colCfg) ? ($colCfg::CONCEPT ?? []) : $colCfg;
			$cfg = $entCfg;
			foreach(['source', 'uniques', 'mutators'] as $f){
				if(!isset($cfg[$f]) && isset($colArr[$f])) $cfg[$f] = $colArr[$f];
			}
			unset($cfg['defs'], $cfg['entity']);
			$rtPendingRef = null;
			$rtViaFill = null;
			if($set){
				$cfg = array_merge($cfg, $set);
				$rtPendingRef = $cfg['pendingRef'] ?? null;
				$rtViaFill = $cfg['viaFill'] ?? null;
				unset($cfg['pendingRef'], $cfg['viaFill']);
			}
			$this->concept = new concept($name, $colArr, $cfg, $rtPendingRef, $rtViaFill);
		}
		elseif($set !== null){
			$this->concept = new concept(static::class, null, ddd::normalize(static::class, $set, 'ent'));
		}
		else{
			$this->concept = new concept(static::class, null, ddd::normalize(static::class, static::CONCEPT ?? throw new \DomainException("ddd: 单体未定义配置"), 'ent'));
		}
	}
	public function update(array $data): static{
		$cur = $this->concept->entity['update'] ?? null;
		$this->concept->entity['update'] = $cur === null ? $data : [...$cur, ...$data];
		return $this;
	}
	public function __call(string $name, array $args): collection{
		$rel = $this->concept->entity['relations'][$name] ?? null;
		if(!$rel) throw new \BadMethodCallException("ddd: 概念 '{$this->concept->name}' 在单体上未定义关系 '$name'");
		return ddd::collection($rel['concept'], $this->buildRelationSet($rel));
	}
	private function buildRelationSet(array $rel): array{
		$oldName = $this->concept->name;
		$via = $rel['via'] ?? [];
		$target = $rel['concept'];
		$reg = ddd::registry($target);
		if($reg === null) throw new \DomainException("ddd: 未定义概念 '$target'");
		$upstream = [];
		foreach(($this->concept->entity['create'] ?? []) as $f => $v) $upstream[$f] = $v;
		foreach(($this->concept->entity['update'] ?? []) as $f => $v) $upstream[$f] = $v;
		foreach($this->concept->entity['scopes'] as $s) $upstream[$s[0]] = $s[1];
		$rev = array_flip($via);
		$scopes = array_values(array_filter(array_map(fn($s) => isset($rev[$s[0]]) ? [$rev[$s[0]], $s[1], $s[2]] : null, $this->concept->entity['scopes'])));
		$refs = $this->concept->entity['refs'] ?? [];
		$viaFill = $this->concept->viaFill ?? [];
		$pendingRef = $this->concept->pendingRef ?? [];
		$pending = $this->concept->entity['pending'] ?? [];
		foreach($via as $targetField => $currentField){
			if(isset($upstream[$currentField])){
				$refs[$oldName][$currentField] = $upstream[$currentField];
				$viaFill[$targetField] = ['concept' => $oldName, 'field' => $currentField];
				continue;
			}
			if(($this->concept->entity['create'] ?? null) === null) throw new \DomainException("ddd: 关系 '{$oldName}→{$rel['concept']}' 依赖 '{$oldName}.{$currentField}' 缺失（非 create 态无法回填）");
			$pendingRef[$targetField] = ['concept' => $oldName, 'field' => $currentField];
			if(!in_array($oldName, array_column($pending, 'concept'), true)) $pending[] = ['concept' => $oldName, 'data' => $this->concept->entity['create']];
		}
		return array_filter([
			'scopes' => $scopes,
			'create' => $this->concept->entity['create'] ?? null,
			'update' => $this->concept->entity['update'] ?? null,
			'pending' => $pending,
			'refs' => $refs,
			'viaFill' => $viaFill,
			'pendingRef' => $pendingRef,
		], fn($v) => $v !== null && $v !== []);
	}
	public object $then {
		get => new ($this->concept->entity['trigger'] ?? entityTrigger::class)(clone $this->concept);
	}
}
