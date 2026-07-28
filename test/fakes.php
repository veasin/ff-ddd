<?php
declare(strict_types=1);
namespace ff\ddd\test;
/**
 * 测试设施：假 PDO 桩（参考 ff 测试范式，单文件自包含、解耦真实数据库）。
 * 通过 container('#resource/pdo:') 注入 ff\db()，捕获其发出的 SQL 与参数，
 * 供触发层单元测试断言"生成了正确的指令"，而非依赖真实 DB 引擎。
 */
/** 假预处理语句：execute 时记录 SQL 与绑定参数 */
class fake_stmt extends \PDOStatement{
	public string $sql;
	public array $log;
	/** FETCH_NUM 模式返回值（默认 null；需要返回标量时设为 [val]） */
	public ?array $fetchNum = null;
	public function __construct(string $sql, array &$log){
		$this->sql = $sql;
		$this->log = &$log;
	}
	public function execute(?array $params = null): bool{
		$this->log[] = ['sql' => $this->sql, 'params' => $params ?? []];
		return true;
	}
	public function fetch($mode = null, $cursorOrientation = \PDO::FETCH_ORI_NEXT, $cursorOffset = 0){
		if($mode === \PDO::FETCH_NUM) return $this->fetchNum;
		return null;
	}
	public function fetchAll($mode = null, ...$args): array{
		return [];
	}
	public function fetchColumn(int $column = 0){
		return null;
	}
	public function rowCount(): int{
		return 0;
	}
}
/** 假 PDO：签名严格对齐 \PDO，从而满足 resource\pdo() 的 ?PDO 返回类型 */
class fake_pdo extends \PDO{
	public array $log = [];
	private int $seq = 0;
	public function __construct(){
		$this->log = [];
	}
	public function prepare(string $query, array $options = []): \PDOStatement|false{
		return new fake_stmt($query, $this->log);
	}
	public function exec(string $statement): int|false{
		$this->log[] = ['sql' => $statement, 'params' => []];
		return 0;
	}
	public function lastInsertId(?string $name = null): string|false{
		return (string)++$this->seq;
	}
	public function beginTransaction(): bool{ return true; }
	public function commit(): bool{ return true; }
	public function rollback(): bool{ return true; }
}
/**
 * 安装假 DB：注入假 PDO 到 container('#resource.pdo:') 并设 #db.default，
 * 返回 fake_pdo 实例供断言 $fake->log。
 */
function install_fake_db(): fake_pdo{
	$fake = new fake_pdo();
	\ff\container('#resource/pdo:', fn() => $fake);
	\ff\container('#db.default', ['dsn' => 'fake']);
	return $fake;
}