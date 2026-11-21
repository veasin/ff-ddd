<?php
declare(strict_types=1);
namespace ff\ddd;

use function ff\container;

/**
 * 单一概念节点（0.4.0 起合并 collection / entity）。
 *
 * 一份 state 同时承载配置（source/defs/relations/mutators/uniques/order）
 * 与运行时状态（scopes/create/update/pending/refs）。
 * 形态即语义：小写属性=关系导航（__get）、小写方法=范围筛选（__call）、
 * 大写方法=写意图（CREATE/UPDATE）。id()/findUnique()/CREATE() 只把范围收窄到唯一，
 * 不再切换视图类；"单体"只是 IDE 桩类的提示形态。
 */
class concept implements \ArrayAccess{
	public const array CONCEPT = [];
	/** 统一状态包：配置 + 运行时状态同处一份 */
	public array $state;
	public function __construct(
		public ?string $name = null,
		?array $state = null,
		public ?array $pendingRef = null,
		public ?array $viaFill = null,
	){
		$this->name ??= static::class;
		$this->state = $state ?? self::normalize($this->name, static::CONCEPT ?? []);
	}
	public function offsetExists(mixed $offset): bool{
		return isset($this->state[$offset]);
	}
	public function offsetGet(mixed $offset): mixed{
		$val = $this->state[$offset] ?? null;
		if($offset === 'source' && $val === null){
			throw new \DomainException("ddd: 概念 '{$this->name}' 未定义数据源");
		}
		return $val;
	}
	public function offsetSet(mixed $offset, mixed $value): void{
		$this->state[$offset] = $value;
	}
	public function offsetUnset(mixed $offset): void{
		unset($this->state[$offset]);
	}
	/**
	 * 由容器定义构造节点。$set 为运行时状态覆盖（关系导航注入），非公共定义入口。
	 * lv0（数组定义）实例化为 concept；lv1（类名定义）实例化为该类。
	 */
	public static function make(string $name, ?array $set = null): concept{
		$reg = container("^#ddd.$name");
		if($reg === null) throw new \DomainException("ddd: 未定义概念 '$name'");
		$class = concept::class;
		if(is_string($reg)){
			if(!class_exists($reg)) throw new \DomainException("ddd: 概念类 '$reg' 不存在");
			$class = $reg;
			$def = self::normalize($name, $reg::CONCEPT ?? []);
		}
		else $def = $reg;
		$rtPendingRef = null;
		$rtViaFill = null;
		if($set){
			$def = array_merge($def, $set);
			$rtPendingRef = $def['pendingRef'] ?? null;
			$rtViaFill = $def['viaFill'] ?? null;
			unset($def['pendingRef'], $def['viaFill']);
		}
		return new $class($name, $def, $rtPendingRef, $rtViaFill);
	}
	/** 单份配置归一化：展开 base 单链、补默认运行时字段、剥离废弃字段。 */
	public static function normalize(string $name, array $def): array{
		if(isset($def['base'])){
			$b = container("^#ddd.{$def['base']}");
			if($b === null) throw new \DomainException("ddd: base 概念 '{$def['base']}' 未定义");
			$parent = is_string($b) ? ($b::CONCEPT ?? []) : (is_array($b) ? $b : []);
			$def = self::mergeDef($parent, $def);
			unset($def['base']);
		}
		unset($def['trigger'], $def['entity']);
		$def['defs'] ??= [];
		$def['mutators'] ??= [];
		$def['uniques'] ??= ['id'];
		$def['relations'] ??= [];
		$def['scopes'] ??= [];
		$def['pending'] ??= [];
		$def['refs'] ??= [];
		return $def;
	}
	/** base 合并：source 递归按项合并；defs/relations 按项合并（子 null 删父项）；其余覆盖。 */
	private static function mergeDef(array $parent, array $def): array{
		$merged = $parent;
		$merge = static function(array $base, array $override) use (&$merge): array{
			foreach($override as $k => $v){
				if($v === null) unset($base[$k]);
				elseif(is_array($v) && is_array($base[$k] ?? null) && !array_is_list($v) && !array_is_list($base[$k])) $base[$k] = $merge($base[$k], $v);
				else $base[$k] = $v;
			}
			return $base;
		};
		foreach($def as $k => $v){
			if($k === 'base') continue;
			if($v === null){ unset($merged[$k]); continue; }
			if($k === 'source' && is_array($v)){
				$src = $merge($merged['source'] ?? [], $v);
				if($src) $merged['source'] = $src;
				else unset($merged['source']);
				continue;
			}
			if(in_array($k, ['defs', 'relations'], true) && is_array($v)){
				foreach($v as $sk => $sv){
					if($sv === null) unset($merged[$k][$sk]);
					else $merged[$k][$sk] = $sv;
				}
			}
			else $merged[$k] = $v;
		}
		return $merged;
	}
	public function id(mixed $val): concept{
		$node = clone $this;
		$node->state['scopes'][] = ['id', $val, '='];
		return $node;
	}
	public function findUnique(array $conds): concept{
		$node = clone $this;
		$uniques = $node->state['uniques'] ?? [];
		foreach($conds as $f => $v){
			if(!in_array($f, $uniques, true)) throw new \InvalidArgumentException("ddd: 字段 '$f' 不在 uniques 中，无法用于 findUnique");
			$node->state['scopes'][] = [$f, $v, '='];
		}
		return $node;
	}
	/** 写意图：新建（create 态）。大写是书写约定，与 db 动作无关。 */
	public function CREATE(array $data): concept{
		$node = clone $this;
		foreach($this->pendingRef ?? [] as $targetField => $ref){
			if(!array_key_exists($targetField, $data)) $data[$targetField] = ['$ref' => "{$ref['concept']}.{$ref['field']}"];
		}
		$node->state['create'] = $data;
		return $node;
	}
	/** 写意图：局部更新。返回 static，保持当前提示形态。 */
	public function UPDATE(array $data): static{
		$node = clone $this;
		$cur = $node->state['update'] ?? null;
		$node->state['update'] = $cur === null ? $data : [...$cur, ...$data];
		return $node;
	}
	public function __call(string $name, array $args): static{
		$def = $this->state['defs'][$name] ?? null;
		if($def === null) throw new \BadMethodCallException("ddd: 概念 '{$this->name}' 未定义范围 '$name'");
		if($def instanceof \Closure){
			$clone = clone $this;
			$def($clone);
			return $clone;
		}
		[$field, $value] = $def;
		$op = count($def) >= 3 ? $def[2] : '=';
		$clone = clone $this;
		if(in_array($op, ['asc', 'desc'], true) && $value === null){
			$clone->state['order'] = $field;
			return $clone;
		}
		if($value === null && !empty($args)) $value = $args[0];
		$clone->state['scopes'][] = [$field, $value, $op];
		return $clone;
	}
	public function __get(string $name): mixed{
		$rel = $this->state['relations'][$name] ?? null;
		if(!$rel) throw new \BadMethodCallException("ddd: 概念 '{$this->name}' 未定义关系 '$name'");
		return self::make($rel['concept'], $this->buildRelationSet($rel));
	}
	/**
	 * 关系导航的状态转换：via 决定字段映射、refs/pending/viaFill 决定依赖。
	 * 上游瞬态（create ∪ update ∪ scopes）经 via 注入下游；与"是否单体"无关。
	 */
	private function buildRelationSet(array $rel): array{
		$ent = $this->state;
		$oldName = $this->name;
		$via = $rel['via'] ?? [];
		$target = $rel['concept'];
		if(container("^#ddd.$target") === null) throw new \DomainException("ddd: 未定义概念 '$target'");
		$upstream = [];
		foreach(($ent['create'] ?? []) as $f => $v) $upstream[$f] = $v;
		foreach(($ent['update'] ?? []) as $f => $v) $upstream[$f] = $v;
		foreach($ent['scopes'] as $s) $upstream[$s[0]] = $s[1];
		$rev = array_flip($via);
		$scopes = array_values(array_filter(array_map(fn($s) => isset($rev[$s[0]]) ? [$rev[$s[0]], $s[1], $s[2]] : null, $ent['scopes'])));
		$refs = $ent['refs'] ?? [];
		$viaFill = $this->viaFill ?? [];
		$pendingRef = $this->pendingRef ?? [];
		$pending = $ent['pending'] ?? [];
		foreach($via as $targetField => $currentField){
			if(isset($upstream[$currentField])){
				$refs[$oldName][$currentField] = $upstream[$currentField];
				$viaFill[$targetField] = ['concept' => $oldName, 'field' => $currentField];
				continue;
			}
			if(($ent['create'] ?? null) === null) throw new \DomainException("ddd: 关系 '{$oldName}→{$target}' 依赖 '{$oldName}.{$currentField}' 缺失（非 create 态无法回填）");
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
	/**
	 * 解析数据源：默认源 + 概念 source 按项合并后归一，产物直接符合 ff\sql() 参数格式。
	 * 这是 source 的唯一解析入口；db 层只消费返回值，不参与映射。
	 * @param string|null $view 视图段名；null 表示不启用视图
	 * @return array{DB:string,TIME:string,MAP:array,'@':array,table:mixed,fields:array|null,join:array}
	 * @throws \DomainException 视图引用的 relations 键、目标概念或 via 缺失时抛出
	 */
	public function source(?string $view = null): array{
		$cfg = self::mergeSource(container('^#ddd-source') ?? [], $this->state['source'] ?? []);
		$cfg += ['db' => 'default', 'time' => 's', '@' => [], 'fields' => []];
		$map = $cfg['fields'];
		$map['#'] = $map['#'] ?? ($cfg['primary'] ?? 'id');
		unset($map['id']);
		$cols = ['+' => 'created_at', '~' => 'updated_at', '-' => 'deleted_at'];
		$at = [
			'+' => $cfg['timestamps']['created'] ?? $cfg['@']['+'] ?? false,
			'~' => $cfg['timestamps']['updated'] ?? $cfg['@']['~'] ?? false,
			'-' => $cfg['timestamps']['deleted'] ?? $cfg['@']['-'] ?? false,
		];
		foreach($at as $k => $v) $at[$k] = $v === true ? $cols[$k] : (is_string($v) ? $v : false);
		$vfields = null;
		$join = [];
		$seg = $view === null ? null : ($cfg['views'][$view] ?? null);
		if($seg){
			$vfields = [];
			foreach($seg as $alias => $item){
				if(!is_array($item)) continue;
				$alias = (string)$alias;
				if(isset($item['table'])){
					$t = $item['table'];
					$j = ['table' => [$alias => is_array($t) ? (array_is_list($t) ? ($t[0] ?? null) : reset($t)) : $t], 'type' => $item['type'] ?? 'LEFT', 'fields' => $item['fields'] ?? []];
					if(isset($item['on'])) $j['on'] = $item['on'];
					$join[] = $j;
					continue;
				}
				$relKey = isset($item['relation']) ? (string)$item['relation'] : $alias;
				$rel = $this->state['relations'][$relKey] ?? null;
				if($rel === null) throw new \DomainException("ddd: 概念 '{$this->name}' 的视图 '{$view}.{$alias}' 引用的 relations 键 '{$relKey}' 不存在");
				$target = $rel['concept'] ?? '';
				$treg = container("^#ddd.$target");
				if($treg === null) throw new \DomainException("ddd: 视图 '{$view}.{$alias}' 目标概念 '{$target}' 未注册");
				$tdef = is_string($treg) ? ($treg::CONCEPT ?? []) : $treg;
				$tsrc = (new concept($target, is_array($tdef) ? self::normalize($target, $tdef) : []))->source();
				$via = $rel['via'] ?? [];
				if(!$via) throw new \DomainException("ddd: 视图 '{$view}.{$alias}' 的 via 为空");
				$on = [];
				foreach($via as $tf => $cf){
					$tf = (string)$tf;
					$cf = (string)$cf;
					$on[] = ['=', "{$alias}." . ($tsrc['MAP'][$tf === 'id' ? '#' : $tf] ?? $tf), $map[$cf === 'id' ? '#' : $cf] ?? $cf];
				}
				if($tsrc['@']['-'] !== false) $on[] = ['=', "{$alias}.{$tsrc['@']['-']}", 0];
				$t = $tsrc['table'];
				$j = ['table' => [$alias => is_array($t) ? (array_is_list($t) ? ($t[0] ?? null) : reset($t)) : $t], 'on' => $on, 'type' => $item['type'] ?? 'LEFT'];
				$f = $item['fields'] ?? null;
				if($f === null){
					if(\count($tsrc['MAP']) > 1){
						$jf = [];
						foreach($tsrc['MAP'] as $sem => $col) $jf[$sem === '#' ? 'id' : $sem] = $col;
						$j['fields'] = $jf;
					}
					else $j['fields'] = [];
				}
				else{
					$jf = [];
					foreach($f as $k => $sem){
						$sem = (string)$sem;
						$col = $tsrc['MAP'][$sem === 'id' ? '#' : $sem] ?? $sem;
						$out = is_string($k) ? $k : (($sem === 'id' || $sem === '#') ? 'id' : $sem);
						$jf[$out] = $col;
					}
					$j['fields'] = $jf;
				}
				$join[] = $j;
			}
		}
		return [
			'DB'     => $cfg['db'],
			'TIME'   => $cfg['time'],
			'MAP'    => $map,
			'@'      => $at,
			'table'  => $cfg['table'] ?? null,
			'fields' => $vfields,
			'join'   => $join,
		];
	}
	/** 按项合并 source 配置：关联数组递归，list/标量整项覆盖，null 删除。 */
	private static function mergeSource(array $base, array $override): array{
		foreach($override as $k => $v){
			if($v === null) unset($base[$k]);
			elseif(is_array($v) && is_array($base[$k] ?? null) && !array_is_list($v) && !array_is_list($base[$k])) $base[$k] = self::mergeSource($base[$k], $v);
			else $base[$k] = $v;
		}
		return $base;
	}
}
