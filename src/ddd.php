<?php
declare(strict_types=1);
namespace ff\ddd;

use ff\ddd\concept\collection;
use ff\ddd\concept\entity;
use function ff\container;

/**
 * DDD 业务建模入口（ff-ddd v4 实现）
 * 两级模型：
 *  - lv0：配置模式。ddd::define(name, $arr) 注册数组概念；ddd::of(name) 开链，按对应配置返回 collection/entity 视图。
 *  - lv1：继承模式。ddd::define(name, 类::class) 直接映射概念名→视图类（concept\collection 或 concept\entity 子类）；
 *        或 extends concept\collection / concept\entity 写自定义方法。
 * 铁律：抽象与数据操作分离（then 前只构建概念，->then 触发才执行）；
 *       集合→范围→集合；单体→关系→集合/实体；集合无关系，单体无范围。
 */
class ddd{
	/** 注册概念：数组或类名（注册即映射 lv0⇄lv1） */
	public static function define(string $name, array|string $def): void{
		if(is_string($def)){
			container("^#ddd.$name", $def);   // 存类名，of 时直接 new
			return;
		}
		container("^#ddd.$name", self::normalize($name, $def));
	}
	/** 取单个概念定义：数组形态返数组；类形态返类名 */
	public static function registry(string $name): mixed{
		return container("^#ddd.$name");
	}
	/** 取全部已注册概念名 */
	public static function concepts(): array{
		$all = container('^#ddd') ?? [];
		return array_keys($all);
	}
	/** 清空全部已注册概念（测试/重置用） */
	public static function reset(): void{
		container('^#ddd', []);
	}
	/**
	 * 开一条概念链（lv0 入口）。按对应配置返回 collection / entity 视图节点，不存在裸 concept 实例。
	 * - 类形态：直接 new 该类（视图类），返回 collection 或 entity 子类实例；非视图类抛异常。
	 * - 数组形态：开链即集合视角（空链未收窄），直接构造 collection。
	 */
	public static function of(string $name): collection|entity{
		$def = self::registry($name);
		if(is_string($def)){
			if(!class_exists($def)) throw new \DomainException("ddd: 概念类 '$def' 不存在");
			$node = new $def();
			return !($node instanceof concept) ? throw new \DomainException("ddd: 注册类 '$def' 必须继承 concept") : $node;
		}
		if($def === null) throw new \DomainException("ddd: 未定义概念 '$name'");
		// lv0 数组形态：数组即编码视图类型，按内容直接判定返回 collection|entity
		$isEntity = isset($def['create'])
			|| array_any($def['scopes'] ?? [], fn($s) => is_array($s) && isset($s[0]) && in_array($s[0], $def['uniques'] ?? [], true));
		return $isEntity ? new entity($def, $name) : new collection($def, $name);
	}
	/** 规范化：处理 base 继承（递归合并，null 缩减），统一结构 */
	public static function normalize(string $name, array $def): array{
		if(isset($def['base'])){
			$b = container("^#ddd.{$def['base']}");
			if($b === null) throw new \DomainException("ddd: base 概念 '{$def['base']}' 未定义");
			if(is_string($b)) $b = $b::CONCEPT;
			$merged = $b;
			foreach($def as $k => $v){
				if($k === 'base') continue;
				if($v === null){
					unset($merged[$k]);
					continue;
				}
				if(in_array($k, ['scopes', 'relations'], true) && is_array($v)){
					$parent = $b[$k] ?? [];
					foreach($v as $sk => $sv){
						if($sv === null) unset($parent[$sk]);
						else $parent[$sk] = $sv;
					}
					$merged[$k] = $parent;
				}
				else $merged[$k] = $v;
			}
			$def = $merged;
			unset($def['base']);
		}
		$def['source'] ??= ['table' => (explode('/', $name))[count(explode('/', $name)) - 1], 'primary' => 'id', 'db' => 'default'];
		$def['source']['primary'] ??= 'id';
		$def['defs'] ??= [];
		$def['relations'] ??= [];
		$def['mutators'] ??= [];
		$def['order'] ??= null;
		$def['uniques'] ??= [$def['source']['primary']];
		return $def;
	}
}
