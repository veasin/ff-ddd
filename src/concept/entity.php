<?php
declare(strict_types=1);
namespace ff\ddd\concept;

use ff\ddd\concept;
use ff\ddd\ddd;
use ff\ddd\trigger\entity as entityTrigger;

/**
 * 单体视图（concept 子类）：关系导航 + then→entityTrigger。
 * 关系导航：构建目标配置数组 → 直接 new collection，不修改原对象。
 * then 前只构建概念，不执行数据操作。
 */
class entity extends concept{
	/** 待修改字段（集合/单体通用） */
	public function update(array $data): static{
		$this->update = $this->update === null ? $data : [...$this->update, ...$data];
		return $this;
	}
	/** 关系方法兜底（配置 relations）：构建目标配置 → 返回集合视图 */
	public function __call(string $name, array $args): collection{
		$rel = $this->relations[$name] ?? null;
		if(!$rel) throw new \BadMethodCallException("ddd: 概念 '{$this->name}' 在单体上未定义关系 '$name'");
		return new collection($this->buildRelationConfig($rel), $rel['concept']);
	}
	/**
	 * 构建关系目标配置数组（不修改 $this）：
	 * 1. 收集上游状态（create + update + scopes）
	 * 2. 范围转换（via 反转）
	 * 3. 加载目标概念配置
	 * 4. 依赖解析（refs/viaFill 或 pendingRef/pending）
	 */
	private function buildRelationConfig(array $rel): array{
		$oldName = $this->name;
		$via = $rel['via'] ?? [];
		// 1. 收集上游状态（换概念前）：currentField => value
		$upstream = [];
		foreach(($this->create ?? []) as $f => $v) $upstream[$f] = $v;
		foreach(($this->update ?? []) as $f => $v) $upstream[$f] = $v;
		foreach($this->scopes as $s) $upstream[$s[0]] = $s[1];
		// 2. 范围转换（via 反转：旧字段 → 新字段）
		$rev = array_flip($via);
		$scopes = array_values(array_filter(array_map(fn($s) => isset($rev[$s[0]]) ? [$rev[$s[0]], $s[1], $s[2]] : null, $this->scopes)));
		// 3. 目标概念配置
		$target = $rel['concept'];
		$cfg = ddd::registry($target);
		if(is_string($cfg)) $cfg = $cfg::CONCEPT;
		if(!$cfg) throw new \DomainException("ddd: 未定义概念 '$target'");
		// 4. 依赖解析（via 遍历 → refs/viaFill 或 pendingRef/pending）
		$refs = $this->refs;
		$viaFill = $this->viaFill;
		$pendingRef = $this->pendingRef;
		$pending = $this->pending;
		foreach($via as $targetField => $currentField){
			if(isset($upstream[$currentField])){
				// 已知值：写 refs（persist 填 create）+ 记 viaFill
				$refs[$oldName][$currentField] = $upstream[$currentField];
				$viaFill[$targetField] = ['concept' => $oldName, 'field' => $currentField];
				continue;
			}
			// 缺失 + 非 create 态 → 依赖缺失
			if($this->create === null) throw new \DomainException("ddd: 关系 '{$oldName}→{$rel['concept']}' 依赖 '{$oldName}.{$currentField}' 缺失（非 create 态无法回填）");
			// 缺失 + 上游 create 态：记 pendingRef + 上游进 pending
			$pendingRef[$targetField] = ['concept' => $oldName, 'field' => $currentField];
			if(!in_array($oldName, array_column($pending, 'concept'), true)) $pending[] = ['concept' => $oldName, 'data' => $this->create];
		}
		// 5. 组装配置（缺省省略，与 __serialize 对齐）
		return array_filter([
			'source' => $cfg['source'] ?? ['table' => 'unknown', 'primary' => 'id'],
			'defs' => $cfg['defs'] ?? [],
			'relations' => $cfg['relations'] ?? [],
			'mutators' => $cfg['mutators'] ?? [],
			'order' => $cfg['order'] ?? null,
			'uniques' => $cfg['uniques'] !== ['id'] ? $cfg['uniques'] : null,
			'scopes' => $scopes,
			'create' => $this->create,
			'update' => $this->update,
			'pending' => $pending,
			'refs' => $refs,
			'viaFill' => $viaFill,
			'pendingRef' => $pendingRef,
		], fn($v) => $v !== null && $v !== []);
	}
	/** 触发：返回单体触发对象（数据操作层） */
	public object $then {
		get => new ($this->trigger ?? entityTrigger::class)(clone $this);
	}
}
