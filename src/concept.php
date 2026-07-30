<?php
declare(strict_types=1);
namespace ff\ddd;

use ff\ddd\concept\collection;
use ff\ddd\concept\entity;

/**
 * 概念：配置即概念本身，且为节点基类（v4 吸收原 node）。
 * 字段即 lv0 配置数组；无 $config 包装。collection/entity 视图子类直接继承本类，状态与方法全在此。
 * 字段统一管理（不内部分组）；protected(set) 表示外部只读，仅经自身方法修改。
 * 链转换统一经配置数组隔离：fork/重建时序列化为纯数组再灌入新实例，原实例不残留。
 */
abstract class concept{
	public const array CONCEPT = [];
	// —— 配置字段（即 lv0 数组字段）——
	protected(set) ?string $name = null;          // 概念名
	protected(set) ?string $base = null;          // 继承父概念（名/类）
	protected(set) array $source;
	protected(set) array $defs = [];            // 范围方法定义：method => Def
	protected(set) array $relations = [];
	protected(set) array $mutators = [];
	protected(set) ?array $uniques = [];
	protected(set) null|string|array $order = null;          // 默认排序：null | string | {field: dir}
	protected(set) array $scopes = [];            // 已应用范围项：[field, value, op?][]
	protected(set) ?array $create = null;          // 当前概念构造数据；存在即 create 态
	protected(set) ?array $update = null;          // 当前概念瞬态更新（合并）
	protected(set) array $pending = [];            // 仅上游 create 态：[concept, data][]
	protected(set) array $refs = [];            // 上游瞬态包：concept => [field => value]
	protected(set) array $viaFill = [];            // 当前概念已知值填充映射：targetField => [concept, field]（relation 已知值分支）
	protected(set) array $pendingRef = [];            // 当前概念依赖上游回填的字段：targetField => [concept, field]
	protected(set) ?string $trigger = null;            // 自定义触发类名（lv0 配置注入；entity 需继承 trigger\entity，collection 需继承 trigger\collection）
	protected(set) ?string $entity = null;             // 自定义 entity 类名（lv0 配置注入；collection fork 目标，需继承 concept\entity）
	/** 构造：传入配置数组（lv0 或序列化产物）则据此建概念；否则取自身 CONCEPT 常量（lv1 子类） */
	public function __construct(?array $cfg = null, ?string $name = null){
		$this->hydrate($cfg ?? static::CONCEPT ?? [], $name);
	}
	/** 从 lv0 配置数组载入全部字段（定义 + 链状态一次灌完，保证 round-trip 等价） */
	private function hydrate(array $cfg, ?string $name): void{
		if(isset($cfg['base'])) $cfg = ddd::normalize($name ?? '', $cfg);
		$this->base = $cfg['base'] ?? null;
		$this->name = $name ?? static::class;
		$this->source = $cfg['source'] ?? ['table' => $name, 'primary' => 'id'];
		$this->defs = $cfg['defs'] ?? [];
		$this->relations = $cfg['relations'] ?? [];
		$this->mutators = $cfg['mutators'] ?? [];
		$this->order = $cfg['order'] ?? null;
		$this->uniques = $cfg['uniques'] ?? [$this->source['primary']];
		$this->scopes = $cfg['scopes'] ?? [];
		$this->create = $cfg['create'] ?? null;
		$this->update = $cfg['update'] ?? null;
		$this->pending = $cfg['pending'] ?? [];
		$this->refs = $cfg['refs'] ?? [];
		$this->viaFill = $cfg['viaFill'] ?? [];
		$this->pendingRef = $cfg['pendingRef'] ?? [];
		$this->trigger = $cfg['trigger'] ?? null;
		$this->entity = $cfg['entity'] ?? null;
	}
	/**
	 * 视图派生（唯一入口，统一替代旧 collection()/entity()）：序列化当前状态为纯数组，灌入目标视图类新实例，隔离。
	 * 用于 collection↔entity 跨视图切换（id/findUnique/create 派生到 entity，关系派生到 collection）。
	 * 返回基类 concept：运行时实际为具体视图实例，调用方经特化方法的返回标注收窄。
	 */
	public function fork(string $class): collection|entity{
		return new $class($this->__serialize(), $this->name ?? null);
	}

	// —— 自身方法：状态变化只经这些入口 —— //
	/** 清空 pending（delete 取消待创建用） */
	public function clearPending(): void{
		$this->pending = [];
		$this->pendingRef = [];
		$this->viaFill = [];
	}
	/** 序列化：纯状态（缺省省略），与链等价，round-trip 成立（PHP __serialize 契约） */
	public function __serialize(): array{
		return array_filter([
			'source' => $this->source,
			'base' => $this->base,
			'defs' => $this->defs,
			'relations' => $this->relations,
			'mutators' => $this->mutators,
			'uniques' => $this->uniques,
			'order' => $this->order,
			'scopes' => $this->scopes,
			'create' => $this->create,
			'update' => $this->update,
			'pending' => $this->pending,
			'refs' => $this->refs,
			'viaFill' => $this->viaFill,
			'pendingRef' => $this->pendingRef,
			'trigger' => $this->trigger,
			'entity' => $this->entity,
		], fn($v) => $v !== null && $v !== []);
	}
	/** 反序列化：据等价纯数据数组重建概念状态 */
	public function __unserialize(array $a): void{
		$this->hydrate($a, $a['name'] ?? null);
	}
}
