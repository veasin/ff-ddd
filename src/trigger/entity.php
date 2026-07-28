<?php
declare(strict_types=1);
namespace ff\ddd\trigger;

use ff\ddd\trigger;
use ff\helpers\sql;
use function ff\db;

/**
 * 单体触发：读取 / 更新 / 删除 / 存在性。由 entity 节点的 ->then 返回。
 */
class entity extends trigger{
	/**
	 * 读取单体（单行；未命中返回 null）。
	 * options: select(string|array), sort(string|array), desc(string)
	 */
	public function get(array $options = []): ?array{
		$table = $this->table();
		$query = $table->select($options['select'] ?? '*');
		$conditions = $this->buildConditions($table);
		if($conditions) $query->where(...$conditions);
		$this->applyOrder($query, $options);
		$row = db($query, 'row', $this->configName());
		return is_array($row) ? $row : null;
	}
	/** 存在性检查 */
	public function exists(): bool{
		$table = $this->table();
		$query = $table->select([sql::COUNT('*')->as('count')]);
		$conditions = $this->buildConditions($table);
		if(!$conditions) return false;
		$query->where(...$conditions);
		$n = db($query, 'value', $this->configName());
		return is_numeric($n) && (int)$n > 0;
	}
	/** 单体删除（按主键范围） */
	public function delete(): bool{
		$table = $this->table();
		$query = $table->delete();
		$conditions = $this->buildConditions($table);
		if(!$conditions) return false;
		$query->where(...$conditions);
		return db($query, 'ok', $this->configName()) === true;
	}
}
