<?php
// test/trigger/collection.php — collectionTrigger（执行层：用假 PDO 捕获发出的 SQL/参数，零真实库）
declare(strict_types=1);
include __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../fakes.php';
use ff\ddd\ddd;
use ff\ddd\trigger\collection as collectionTrigger;
use function ff\ddd\test\install_fake_db;
use function ff\test;

$fake = install_fake_db();
ddd::reset();
registerConcepts();

// 辅助：在日志中按 SQL 前缀找第一条记录（仅用于含密码 hash 等非确定性 SQL 的定位）
$find = function(string $prefix) use($fake): ?array{
	foreach($fake->log as $e) if(str_starts_with($e['sql'], $prefix)) return $e;
	return null;
};
// 辅助：可配置 count 的 fake_pdo（共享 $fake->log）
$makeCountFake = function(int $count) use($fake): object{
	return new class($fake, $count) extends \ff\ddd\test\fake_pdo{
		public function __construct(private \ff\ddd\test\fake_pdo $inner, private int $count){
			$this->log = &$this->inner->log;
		}
		public function prepare(string $query, array $options = []): \PDOStatement{
			$log = &$this->inner->log;
			$count = $this->count;
			return new class($query, $log, $count) extends \ff\ddd\test\fake_stmt{
				public function __construct(string $sql, array &$log, private int $count){
					parent::__construct($sql, $log);
				}
				public function fetch($mode = null, $cursorOrientation = \PDO::FETCH_ORI_NEXT, $cursorOffset = 0){
					if($mode === \PDO::FETCH_NUM) return [$this->count];
					return null;
				}
			};
		}
	};
};

// list（不分页）：发出 SELECT，返回 ['count', 'list']
$fake->log = [];
$r = ddd::collection('corp/user')->then->list(['page' => false]);
test('list 不分页 SQL', $fake->log[0]['sql'] ?? '', 'SELECT * FROM `corp_users` ORDER BY `created_at` DESC');
test('list 不分页 params', $fake->log[0]['params'] ?? null, []);
test('list 返回 [count, list]', array_key_exists('count', $r) && array_key_exists('list', $r), true);
test('list 不分页 count=count(list)', $r['count'], count($r['list']));

// list（分页）：先查 count(*)，>0 再查 SELECT ... LIMIT
\ff\resource\pdo(null);
$fake->log = [];
$countFake = $makeCountFake(35);
\ff\container('#resource/pdo:', fn() => $countFake);
$r = ddd::collection('corp/user')->then->list(['page' => 2, 'max' => 10]);
test('分页 COUNT SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users`');
test('分页 COUNT params', $fake->log[0]['params'] ?? null, []);
test('分页 SELECT SQL', $fake->log[1]['sql'] ?? '', 'SELECT * FROM `corp_users` ORDER BY `created_at` DESC LIMIT 10 OFFSET 10');
test('分页 SELECT params', $fake->log[1]['params'] ?? null, []);
test('分页返回 count=35', $r['count'], 35);

// list（分页 count=0）：不发 list 查询
\ff\resource\pdo(null);
$fake->log = [];
$countFakeZero = $makeCountFake(0);
\ff\container('#resource/pdo:', fn() => $countFakeZero);
$r = ddd::collection('corp/user')->then->list(['page' => 1, 'max' => 20]);
test('count=0 COUNT SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users`');
test('count=0 无第二条查询', $fake->log[1] ?? null, null);
test('count=0 返回空 list', $r['list'], []);

// 恢复原始 fake PDO
\ff\resource\pdo(null);
\ff\container('#resource/pdo:', fn() => $fake);

// count：发出 COUNT(*)（集合视角，无 WHERE）
$fake->log = [];
ddd::collection('corp/user')->then->count();
test('count SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users`');
test('count params', $fake->log[0]['params'] ?? null, []);

// exists：走 count 路径
$fake->log = [];
ddd::collection('corp/user')->id(1)->then->exists();
test('exists SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `id` = 1');
test('exists params', $fake->log[0]['params'] ?? null, []);

// persist 依赖链：corp -> users -> tokens（pending 仅上游 create 态 + $ref 回填）
$fake->log = [];
$fake->resetSeq();
$tid = ddd::collection('corp')->id(5)->users()
	->create(['email' => 'u5@b.com', 'password' => 'x'])
	->tokens()
	->create(['token' => 'tok-xxx', 'client' => 'web'])
	->then->persist();
test('persist 返回 token id（假自增）', is_int($tid), true);

$uniqueFind = $find('SELECT COUNT(*)');
test('依赖链唯一键查重存在', $uniqueFind !== null, true);
test('依赖链唯一键查重 WHERE email', $uniqueFind['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `email` = \'u5@b.com\'');

$userInsert = $find('INSERT INTO `corp_users`');
test('依赖链 user INSERT 存在', $userInsert !== null, true);
test('依赖链 user INSERT 携带 email', $userInsert !== null && str_contains($userInsert['sql'], "'u5@b.com'"), true);
test('依赖链 user INSERT 不重复 corp_id（上游 id 通过 refs 注入 token，非 user 自身字段）', $userInsert !== null && !str_contains($userInsert['sql'], '`corp_id`'), true);
test('依赖链 user INSERT params', $userInsert['params'] ?? null, []);

$tokenInsert = $find('INSERT INTO `corp_user_tokens`');
test('依赖链 token INSERT 存在', $tokenInsert !== null, true);
test('依赖链 token INSERT SQL', $tokenInsert['sql'] ?? '', 'INSERT INTO `corp_user_tokens` (`token`, `client`, `user_id`, `corp_id`) VALUES (\'tok-xxx\', \'web\', 1, 5)');
test('依赖链 token INSERT params', $tokenInsert['params'] ?? null, []);

// update（批量）：断言 UPDATE SQL
$fake->log = [];
$fake->resetSeq();
ddd::collection('corp/user')->create(['email' => 'a5@b.com', 'password' => 'x', 'corp_id' => 5, 'status' => 1])->then->persist();
ddd::collection('corp')->id(5)->users()->active()->update(['status' => 0])->then->persist();
$upd = $find('UPDATE `corp_users`');
test('批量 update SQL', $upd['sql'] ?? '', 'UPDATE `corp_users` SET `status` = 0 WHERE `corp_id` = 5 AND `status` = 1');
test('批量 update params', $upd['params'] ?? null, []);

// delete（按范围）：断言 DELETE SQL
$fake->log = [];
ddd::collection('corp/user')->id(9)->then->delete();
test('delete SQL', $fake->log[0]['sql'] ?? '', 'DELETE FROM `corp_users` WHERE `id` = 9');
test('delete params', $fake->log[0]['params'] ?? null, []);

// delete 取消待创建（create 态）：不发出任何 SQL
$fake->log = [];
$cancel = ddd::collection('corp/user')->create(['email' => 'cancel@b.com', 'password' => 'z']);
$cancel->then->delete();
test('delete 取消待创建不发出任何 SQL', $fake->log, []);

test();
