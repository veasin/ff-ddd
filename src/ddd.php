<?php
declare(strict_types=1);
namespace ff\ddd;

use function ff\container;

class ddd{
	public static function define(string $name, array|string|null $col = null, array|string|null $ent = null): void{
		$colNorm = match (true) {
			$col === null => null,
			is_string($col) => $col,
			default => self::normalize($name, $col, 'col'),
		};
		$entNorm = match (true) {
			$ent === null => null,
			is_string($ent) => $ent,
			default => self::normalize($name, $ent, 'ent'),
		};
		container("^#ddd.$name", [$colNorm, $entNorm]);
	}
	public static function registry(string $name): mixed{
		return container("^#ddd.$name");
	}
	public static function concepts(): array{
		$all = container('^#ddd') ?? [];
		return array_keys($all);
	}
	public static function reset(): void{
		container('^#ddd', []);
		container('^#ddd-source', []);
	}
	/**
	 * 设置 source 项目默认值；按顶层项写入容器，多次调用后写覆盖同项。
	 * 空数组清空。默认值在 concept::source() 解析时与概念配置按项合并，概念优先。
	 */
	public static function source(array $cfg = []): void{
		if($cfg === []){
			container('^#ddd-source', []);
			return;
		}
		foreach($cfg as $k => $v) container("^#ddd-source.$k", $v);
	}
	public static function collection(string $name, ?array $set = null): collection{
		$reg = self::registry($name);
		if($reg === null) throw new \DomainException("ddd: 未定义概念 '$name'");
		[$colCfg, $entCfg] = $reg;
		if($colCfg === null) throw new \DomainException("ddd: 概念 '$name' 未定义集合配置");
		if(is_string($colCfg)){
			if(!class_exists($colCfg)) throw new \DomainException("ddd: 集合类 '$colCfg' 不存在");
			return new $colCfg($name, array_merge($colCfg::CONCEPT ?? [], $set ?? []));
		}
		return new collection($name, $set);
	}
	public static function entity(string $name, ?array $set = null): entity{
		$reg = self::registry($name);
		if($reg === null) throw new \DomainException("ddd: 未定义概念 '$name'");
		[$colCfg, $entCfg] = $reg;
		if($entCfg === null) throw new \DomainException("ddd: 概念 '$name' 未定义单体配置");
		if(is_string($entCfg)){
			if(!class_exists($entCfg)) throw new \DomainException("ddd: 单体类 '$entCfg' 不存在");
			$cfg = $entCfg::CONCEPT ?? [];
			if(is_string($colCfg)) $colCfg = $colCfg::CONCEPT ?? [];
			foreach(['uniques', 'mutators'] as $f){
				if(!isset($cfg[$f]) && is_array($colCfg) && isset($colCfg[$f])) $cfg[$f] = $colCfg[$f];
			}
			unset($cfg['defs'], $cfg['entity']);
			if($set) $cfg = array_merge($cfg, $set);
			return new $entCfg($name, $cfg);
		}
		return new entity($name, $set);
	}
	public static function normalize(string $name, array $def, string $type): array{
		if(isset($def['base'])){
			$b = container("^#ddd.{$def['base']}");
			if($b === null) throw new \DomainException("ddd: base 概念 '{$def['base']}' 未定义");
			$idx = $type === 'ent' ? 1 : 0;
			$parent = $b[$idx] ?? null;
			if($parent === null) throw new \DomainException("ddd: base 概念 '{$def['base']}' 无" . ($type === 'ent' ? '单体' : '集合') . '配置');
			if(is_string($parent)) $parent = $parent::CONCEPT;
			$merged = $parent;
			$merge = static function(array $base, array $override) use (&$merge): array{
				foreach($override as $k => $v){
					if($v === null) unset($base[$k]);
					elseif(is_array($v) && is_array($base[$k] ?? null) && !array_is_list($v) && !array_is_list($base[$k])) $base[$k] = $merge($base[$k], $v);
					else $base[$k] = $v;
				}
				return $base;
			};
			$dictKey = $type === 'ent' ? 'relations' : 'defs';
			foreach($def as $k => $v){
				if($k === 'base') continue;
				if($v === null){
					unset($merged[$k]);
					continue;
				}
				if($k === 'source' && is_array($v)){
					$src = $merge($merged['source'] ?? [], $v);
					if($src) $merged['source'] = $src;
					else unset($merged['source']);
					continue;
				}
				if($k === $dictKey && is_array($v)){
					foreach($v as $sk => $sv){
						if($sv === null) unset($merged[$dictKey][$sk]);
						else $merged[$dictKey][$sk] = $sv;
					}
				}
				else $merged[$k] = $v;
			}
			$def = $merged;
			unset($def['base']);
		}
		unset($def['trigger']);
		if($type === 'col'){
			$def['defs'] ??= [];
			$def['mutators'] ??= [];
			$def['uniques'] ??= ['id'];
			$def['scopes'] ??= [];
			$def['pending'] ??= [];
			$def['refs'] ??= [];
			unset($def['relations'], $def['create'], $def['pendingRef'], $def['viaFill']);
		}
		else{
			$def['relations'] ??= [];
			$def['scopes'] ??= [];
			$def['pending'] ??= [];
			$def['refs'] ??= [];
			unset($def['defs'], $def['entity'], $def['pendingRef'], $def['viaFill']);
		}
		return $def;
	}
}