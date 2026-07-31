<?php
declare(strict_types=1);
namespace ff\ddd\trigger;

use ff\ddd\trigger;
use function ff\db;

/**
 * 单体触发：读取 / 更新 / 删除 / 存在性。由 entity 节点的 ->then 返回。
 */
class entity extends trigger{
	/**
	 * 读取单体（单行；未命中返回 null）。
	 * options: select(string|array), sort(string|array), desc(string)
	 * $with：with 配置段名（默认 'get'），null 禁用、其他字符串读自定义段。
	 */
	public function get(array $options = [], ?string $with = 'get'): ?array{
		$source = $this->concept['source'];
		$query = ['SELECT', 'from' => $source['table']];
		if(!$this->applyWith($query, $with) && isset($options['select'])) $query['fields'] = $options['select'];
		$where = $this->buildWhere();
		if($where) $query['where'] = $where;
		$this->applyOrder($query, $options);
		$row = db($query, 'row', $source['db'] ?? 'default');
		return is_array($row) ? $row : null;
	}
	/** 存在性检查 */
	public function exists(): bool{
		$source = $this->concept['source'];
		$query = ['SELECT', 'fields' => [['COUNT', '*']], 'from' => $source['table']];
		$where = $this->buildWhere();
		if(!$where) return false;
		$query['where'] = $where;
		$n = db($query, 'value', $source['db'] ?? 'default');
		return is_numeric($n) && (int)$n > 0;
	}
	/** 单体删除（按主键范围） */
	public function delete(): bool{
		$source = $this->concept['source'];
		$query = ['DELETE', 'from' => $source['table']];
		$where = $this->buildWhere();
		if(!$where) return false;
		$query['where'] = $where;
		return db($query, 'ok', $source['db'] ?? 'default') === true;
	}
}
