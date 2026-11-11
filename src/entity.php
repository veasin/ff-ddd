<?php
declare(strict_types=1);
namespace ff\ddd;

class entity{
	public const array CONCEPT = [];
	public readonly concept $concept;
	public function __construct(?string $name = null, ?array $set = null){
		if($name !== null){
			[$colCfg, $entCfg] = ddd::registry($name);
			if(is_string($entCfg)){
				$cfg = $set ?? throw new \DomainException("ddd: 概念 '$name' 单体配置为类，缺少 $set");
				$colArr = is_string($colCfg) ? ($colCfg::CONCEPT ?? []) : $colCfg;
				$this->concept = new concept($name, $colArr, ddd::normalize($name, $cfg, 'ent'));
				return;
			}
			$colArr = is_string($colCfg) ? ($colCfg::CONCEPT ?? []) : $colCfg;
			$cfg = $entCfg;
			foreach(['uniques', 'mutators'] as $f){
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
	public function __clone(){
		$this->concept = clone $this->concept;
	}
	public function update(array $data): static{
		$node = clone $this;
		$cur = $node->concept->entity['update'] ?? null;
		$node->concept->entity['update'] = $cur === null ? $data : [...$cur, ...$data];
		return $node;
	}
	public function __get(string $name): mixed{
		$rel = $this->concept->entity['relations'][$name] ?? null;
		if(!$rel) throw new \BadMethodCallException("ddd: 概念 '{$this->concept->name}' 未定义关系 '$name'");
		return ddd::collection($rel['concept'], $this->buildRelationSet($rel));
	}
	private function buildRelationSet(array $rel): array{
		$ent = $this->concept->entity;
		$oldName = $this->concept->name;
		$via = $rel['via'] ?? [];
		$target = $rel['concept'];
		if(ddd::registry($target) === null) throw new \DomainException("ddd: 未定义概念 '$target'");
		$upstream = [];
		foreach(($ent['create'] ?? []) as $f => $v) $upstream[$f] = $v;
		foreach(($ent['update'] ?? []) as $f => $v) $upstream[$f] = $v;
		foreach($ent['scopes'] as $s) $upstream[$s[0]] = $s[1];
		$rev = array_flip($via);
		$scopes = array_values(array_filter(array_map(fn($s) => isset($rev[$s[0]]) ? [$rev[$s[0]], $s[1], $s[2]] : null, $ent['scopes'])));
		$refs = $ent['refs'] ?? [];
		$viaFill = $this->concept->viaFill ?? [];
		$pendingRef = $this->concept->pendingRef ?? [];
		$pending = $ent['pending'] ?? [];
		foreach($via as $targetField => $currentField){
			if(isset($upstream[$currentField])){
				$refs[$oldName][$currentField] = $upstream[$currentField];
				$viaFill[$targetField] = ['concept' => $oldName, 'field' => $currentField];
				continue;
			}
			if(($ent['create'] ?? null) === null) throw new \DomainException("ddd: 关系 '{$oldName}→{$rel['concept']}' 依赖 '{$oldName}.{$currentField}' 缺失（非 create 态无法回填）");
			$pendingRef[$targetField] = ['concept' => $oldName, 'field' => $currentField];
			if(!in_array($oldName, array_column($pending, 'concept'), true)) $pending[] = ['concept' => $oldName, 'data' => $ent['create']];
		}
		return array_filter([
			'scopes' => $scopes,
			'create' => $ent['create'] ?? null,
			'update' => $ent['update'] ?? null,
			'pending' => $pending,
			'refs' => $refs,
			'viaFill' => $viaFill,
			'pendingRef' => $pendingRef,
		], fn($v) => $v !== null && $v !== []);
	}
}