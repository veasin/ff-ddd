<?php
declare(strict_types=1);
namespace ff\ddd\trigger;

use ff\ddd\trigger;
use function ff\db;

/**
 * 单体触发：读取 / 更新 / 删除 / 存在性。由 entity 节点的 ->then 返回。
 */
class entity extends trigger{
	/** 读取单体（单行；未命中返回 null） */
	public function get(): ?array{
		[$where, $params] = $this->buildWhere();
		$sql = 'SELECT * FROM ' . $this->concept->source['table'];
		if($where) $sql .= " WHERE $where";
		$sql .= $this->orderSql();
		$row = db($sql, $params, 'row', $this->configName());
		return is_array($row) ? $row : null;
	}
	/** 存在性检查 */
	public function exists(): bool{
		[$where, $params] = $this->buildWhere();
		if(!$where) return false;
		$n = db("SELECT COUNT(*) FROM " . $this->concept->source['table'] . " WHERE $where", $params, 'value', $this->configName());
		return is_numeric($n) && (int)$n > 0;
	}
	/** 单体删除（按主键范围） */
	public function delete(): bool{
		[$where, $params] = $this->buildWhere();
		if(!$where) return false;
		$sql = 'DELETE FROM ' . $this->concept->source['table'] . " WHERE $where";
		return db($sql, $params, 'ok', $this->configName()) === true;
	}
}
