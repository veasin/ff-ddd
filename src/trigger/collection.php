<?php
declare(strict_types=1);
namespace ff\ddd\trigger;

use ff\ddd\trigger;
use ff\helpers\sql;
use function ff\db;

/**
 * 集合触发：列表 / 计数 / 批量删除 / 依赖链持久化。
 * 由 collection 节点的 ->then 返回。
 */
class collection extends trigger{
	/**
	 * 列表（含分页）。
	 * options: select(string|array), sort(string|array), desc(string), page(int|false), max(int)
	 * page===false 不分页：先查 list，count=list.count；否则先查 count(*)，>0 再查 list。
	 * 返回 ['count' => int, 'list' => array]。
	 */
	public function list(array $options = []): array{
		$table = $this->table();
		$query = $table->select($options['select'] ?? '*');
		$conditions = $this->buildConditions($table);
		if($conditions) $query->where(...$conditions);
		$this->applyOrder($query, $options);
		$page = $options['page'] ?? 1;
		$max = $options['max'] ?? 20;
		if($page === false){
			$list = db($query, 'list', $this->configName());
			return ['count' => count($list ?? []), 'list' => $list ?? []];
		}
		$countQuery = $table->select([sql::COUNT('*')->as('count')]);
		if($conditions) $countQuery->where(...$conditions);
		$n = db($countQuery, 'value', $this->configName());
		$count = is_numeric($n) ? (int)$n : 0;
		if($count === 0) return ['count' => 0, 'list' => []];
		$query->page($page, $max);
		$list = db($query, 'list', $this->configName());
		return ['count' => $count, 'list' => $list ?? []];
	}
	/** 计数 */
	public function count(): int{
		$table = $this->table();
		$query = $table->select([sql::COUNT('*')->as('count')]);
		$conditions = $this->buildConditions($table);
		if($conditions) $query->where(...$conditions);
		$n = db($query, 'value', $this->configName());
		return is_numeric($n) ? (int)$n : 0;
	}
	/** 批量删除（按范围）；待创建（create/pending）则取消，不落库 */
	public function delete(): bool{
		if($this->concept->create !== null || !empty($this->concept->pending)){
			$this->concept->clearPending();
			return true;
		}
		$table = $this->table();
		$query = $table->delete();
		$conditions = $this->buildConditions($table);
		if(!$conditions) return false;
		$query->where(...$conditions);
		return db($query, 'ok', $this->configName()) === true;
	}
}
