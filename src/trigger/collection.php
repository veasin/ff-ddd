<?php
declare(strict_types=1);
namespace ff\ddd\trigger;

use ff\ddd\trigger;
use function ff\db;

/**
 * 集合触发：列表 / 计数 / 批量删除 / 依赖链持久化。
 * 由 collection 节点的 ->then 返回。
 */
class collection extends trigger{
	/**
	 * 列表（含分页）。
	 * options: select(string|array), sort(string|array), desc(string), page(int|false), max(int)
	 * $with：with 配置段名（默认 'list'），null 禁用、其他字符串读自定义段；count 始终单表单表不 join。
	 * page===false 不分页：先查 list，count=list.count；否则先查 count(*)，>0 再查 list。
	 * 返回 ['count' => int, 'list' => array]。
	 */
	public function list(array $options = [], ?string $with = 'list'): array{
		$source = $this->concept['source'];
		$query = ['SELECT', 'from' => $source['table']];
		if(!$this->applyWith($query, $with) && isset($options['select'])) $query['fields'] = $options['select'];
		$where = $this->buildWhere();
		if($where) $query['where'] = $where;
		$this->applyOrder($query, $options);
		$page = $options['page'] ?? 1;
		$max = $options['max'] ?? 20;
		if($page === false){
			$list = db($query, 'list', $source['db'] ?? 'default');
			return ['count' => count($list ?? []), 'list' => $list ?? []];
		}
		$countQuery = ['SELECT', 'fields' => [['COUNT', '*']], 'from' => $source['table']];
		if($where) $countQuery['where'] = $where;
		$n = db($countQuery, 'value', $source['db'] ?? 'default');
		$count = is_numeric($n) ? (int)$n : 0;
		if($count === 0) return ['count' => 0, 'list' => []];
		$query['limit'] = $max;
		$query['offset'] = ($page - 1) * $max;
		$list = db($query, 'list', $source['db'] ?? 'default');
		return ['count' => $count, 'list' => $list ?? []];
	}
	/** 计数 */
	public function count(): int{
		$source = $this->concept['source'];
		$query = ['SELECT', 'fields' => [['COUNT', '*']], 'from' => $source['table']];
		$where = $this->buildWhere();
		if($where) $query['where'] = $where;
		$n = db($query, 'value', $source['db'] ?? 'default');
		return is_numeric($n) ? (int)$n : 0;
	}
	/** 批量删除（按范围）；待创建（create/pending）则取消，不落库 */
	public function delete(): bool{
		if(($this->concept['create'] ?? null) !== null || !empty($this->concept['pending'] ?? [])){
			$this->concept['pending'] = [];
			$this->concept->pendingRef = [];
			$this->concept->viaFill = [];
			return true;
		}
		$source = $this->concept['source'];
		$query = ['DELETE', 'from' => $source['table']];
		$where = $this->buildWhere();
		if(!$where) return false;
		$query['where'] = $where;
		return db($query, 'ok', $source['db'] ?? 'default') === true;
	}
}
