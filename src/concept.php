<?php
declare(strict_types=1);
namespace ff\ddd;

use function ff\container;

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
		return $this->type === 'col' ? isset($this->collection[$offset]) : (isset($this->entity[$offset]) || isset($this->collection[$offset]));
	}
	public function offsetGet(mixed $offset): mixed{
		$val = $this->type === 'col' ? ($this->collection[$offset] ?? null) : ($this->entity[$offset] ?? $this->collection[$offset] ?? null);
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
	/**
	 * 解析数据源：继承合并后透传，只做语义结构归一与默认值补缺。
	 * 这是 source 的唯一解析入口；db 层只消费返回值，不参与映射。
	 * 产物直接符合 ff\sql() 的数组参数格式：字段裸写、操作符用符号、值由 db 层标记。
	 * @param string|null $view 视图段名；null 表示不启用视图
	 * @return array{DB:string,TIME:string,MAP:array,'@':array,from:mixed,fields:array|null,join:array}
	 * @throws \DomainException 视图引用的 relations 键、目标概念或 via 缺失时抛出
	 */
	public function source(?string $view = null): array{
		$cfg = self::mergeSource(container('^#ddd-source') ?? [], self::mergeSource($this->collection['source'] ?? [], $this->entity['source'] ?? []));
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
				$reg = ddd::registry($this->name);
				$ent = $reg[1] ?? null;
				if(is_string($ent)) $ent = $ent::CONCEPT ?? [];
				$rel = is_array($ent) ? ($ent['relations'][$relKey] ?? null) : null;
				if($rel === null) throw new \DomainException("ddd: 概念 '{$this->name}' 的视图 '{$view}.{$alias}' 引用的 relations 键 '{$relKey}' 不存在");
				$target = $rel['concept'] ?? '';
				$treg = ddd::registry($target);
				if($treg === null) throw new \DomainException("ddd: 视图 '{$view}.{$alias}' 目标概念 '{$target}' 未注册");
				[$tcol, $tent] = $treg;
				if(is_string($tcol)) $tcol = $tcol::CONCEPT ?? [];
				if(is_string($tent)) $tent = $tent::CONCEPT ?? [];
				$tsrc = (new concept($target, is_array($tcol) ? $tcol : [], is_array($tent) ? $tent : []))->source();
				$via = $rel['via'] ?? [];
				if(!$via) throw new \DomainException("ddd: 视图 '{$view}.{$alias}' 的 via 为空");
				$on = [];
				foreach($via as $tf => $cf){
					$tf = (string)$tf;
					$cf = (string)$cf;
					$on[] = ['=', "{$alias}." . ($tsrc['MAP'][$tf === 'id' ? '#' : $tf] ?? $tf), $map[$cf === 'id' ? '#' : $cf] ?? $cf];
				}
				if($tsrc['@']['-'] !== false) $on[] = ['=', "{$alias}.{$tsrc['@']['-']}", 0];
				$t = $tsrc['from'];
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
			'from'   => $cfg['table'] ?? null,
			'fields' => $vfields,
			'join'   => $join,
		];
	}
	/**
	 * 按项合并 source 配置：关联数组递归，list/标量整项覆盖，null 删除。
	 * 只服务解析，不归一化 timestamps / @。
	 */
	private static function mergeSource(array $base, array $override): array{
		foreach($override as $k => $v){
			if($v === null) unset($base[$k]);
			elseif(is_array($v) && is_array($base[$k] ?? null) && !array_is_list($v) && !array_is_list($base[$k])) $base[$k] = self::mergeSource($base[$k], $v);
			else $base[$k] = $v;
		}
		return $base;
	}
}
