<?php
declare(strict_types=1);
namespace ff\ddd\trigger;

use ff\ddd\trigger;
use function ff\db;

/**
 * 集合触发：列表 / 计数 / 批量更新 / 批量删除 / 依赖链持久化。
 * 由 collection 节点的 ->then 返回。
 */
class collection extends trigger{
	/**
	 * 列表（含分页）：select 为列选择；set 控制分页 ['page' => int|false, 'max' => int]。
	 * page===false 不分页：先查 list，count=list.count；否则先查 count(*)，>0 再查 list。
	 * 返回 ['count' => int, 'list' => array]。
	 */
	public function list(string $select = '*', array $set = ['page' => 1, 'max' => 20]): array{
		[$where, $params] = $this->buildWhere();
		$table = $this->concept->source['table'];
		$order = $this->orderSql();
		$page = $set['page'] ?? 1;
		$max = $set['max'] ?? 20;
		if($page === false){
			$sql = "SELECT $select FROM $table";
			if($where) $sql .= " WHERE $where";
			$sql .= $order;
			$list = db($sql, $params, 'list', $this->configName());
			$list = is_array($list) ? $list : [];
			return ['count' => count($list), 'list' => $list];
		}
		$countSql = "SELECT COUNT(*) FROM $table";
		if($where) $countSql .= " WHERE $where";
		$n = db($countSql, $params, 'value', $this->configName());
		$count = is_numeric($n) ? (int)$n : 0;
		if($count === 0) return ['count' => 0, 'list' => []];
		$offset = ($page - 1) * $max;
		$sql = "SELECT $select FROM $table";
		if($where) $sql .= " WHERE $where";
		$sql .= $order . " LIMIT $max OFFSET $offset";
		$list = db($sql, $params, 'list', $this->configName());
		return ['count' => $count, 'list' => is_array($list) ? $list : []];
	}
	/** 计数 */
	public function count(): int{
		[$where, $params] = $this->buildWhere();
		$sql = 'SELECT COUNT(*) FROM ' . $this->concept->source['table'];
		if($where) $sql .= " WHERE $where";
		$n = db($sql, $params, 'value', $this->configName());
		return is_numeric($n) ? (int)$n : 0;
	}
	/** 批量删除（按范围）；待创建（create/pending）则取消，不落库 */
	public function delete(): bool{
		if($this->concept->create !== null || !empty($this->concept->pending)){
			$this->concept->clearPending();
			return true;
		}
		[$where, $params] = $this->buildWhere();
		if(!$where) return false;
		$sql = 'DELETE FROM ' . $this->concept->source['table'] . " WHERE $where";
		return db($sql, $params, 'ok', $this->configName()) === true;
	}
}
