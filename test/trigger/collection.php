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

// 辅助：在日志中按 SQL 前缀找第一条记录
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
$r = ddd::of('corp/user')->then->list(['page' => false]);
$s = $find('SELECT * FROM `corp_users`');
test('list 不分页发出 SELECT', $s !== null, true);
test('list SQL 含 ORDER BY', $s !== null && str_contains($s['sql'], 'ORDER BY `created_at` DESC'), true);
test('list 返回 [count, list]', array_key_exists('count', $r) && array_key_exists('list', $r), true);
test('list 不分页 count=count(list)', $r['count'], count($r['list']));

// list（分页）：先查 count(*)，>0 再查 SELECT ... LIMIT
\ff\resource\pdo(null);
$fake->log = [];
$countFake = $makeCountFake(35);
\ff\container('#resource/pdo:', fn() => $countFake);
$r = ddd::of('corp/user')->then->list(['page' => 2, 'max' => 10]);
$c = $find('SELECT COUNT(*)');
$l = $find('SELECT * FROM `corp_users`');
test('分页先查 COUNT(*)', $c !== null, true);
test('分页 COUNT 无 LIMIT', $c !== null && !str_contains($c['sql'], 'LIMIT'), true);
test('分页查 list 含 LIMIT', $l !== null && str_contains($l['sql'], 'LIMIT 10, 10'), true);
test('分页返回 count=35', $r['count'], 35);

// list（分页 count=0）：不发 list 查询
\ff\resource\pdo(null);
$fake->log = [];
$countFakeZero = $makeCountFake(0);
\ff\container('#resource/pdo:', fn() => $countFakeZero);
$r = ddd::of('corp/user')->then->list(['page' => 1, 'max' => 20]);
$c = $find('SELECT COUNT(*)');
$l = $find('SELECT * FROM `corp_users`');
test('count=0 发出 COUNT(*)', $c !== null, true);
test('count=0 不发 list 查询', $l, null);
test('count=0 返回空 list', $r['list'], []);

// 恢复原始 fake PDO
\ff\resource\pdo(null);
\ff\container('#resource/pdo:', fn() => $fake);

// count：发出 COUNT(*)（集合视角，无 WHERE）
$fake->log = [];
ddd::of('corp/user')->then->count();
$c = $find('SELECT COUNT(*)');
test('count 发出 COUNT(*)', $c !== null && str_contains($c['sql'], 'FROM `corp_users`'), true);
test('count 无 WHERE（集合全量）', $c !== null && !str_contains($c['sql'], 'WHERE'), true);

// exists：走 count 路径
$fake->log = [];
ddd::of('corp/user')->id(1)->then->exists();
$e = $find('SELECT COUNT(*)');
test('exists 走 COUNT(*) 路径', $e !== null, true);

// persist 依赖链：corp -> users -> tokens（pending 仅上游 create 态 + $ref 回填）
$fake->log = [];
$tid = ddd::of('corp')->id(5)->users()
	->create(['email' => 'u5@b.com', 'password' => 'x'])
	->tokens()
	->create(['token' => 'tok-xxx', 'client' => 'web'])
	->then->persist();
test('persist 返回 token id（假自增）', is_int($tid), true);

$userInsert = $find('INSERT INTO `corp_users`');
test('依赖链 user INSERT 存在', $userInsert !== null, true);
test('依赖链 user INSERT 携带 email', $userInsert !== null && in_array('u5@b.com', $userInsert['params'], true), true);
test('依赖链 user INSERT 不重复 corp_id（上游 id 通过 refs 注入 token，非 user 自身字段）', $userInsert !== null && !in_array(5, $userInsert['params'], true), true);

$tokenInsert = $find('INSERT INTO `corp_user_tokens`');
test('依赖链 token INSERT 存在', $tokenInsert !== null, true);
test('依赖链 token INSERT 回填 user_id（自增 id=1）', $tokenInsert !== null && in_array(1, $tokenInsert['params'], true), true);

// update（批量）：断言 UPDATE SQL + SET 与 WHERE 参数
$fake->log = [];
ddd::of('corp/user')->create(['email' => 'a5@b.com', 'password' => 'x', 'corp_id' => 5, 'status' => 1])->then->persist();
// v4 关系 via 反转：下游 addresses 等；此处用 corp->users active 批量更新
ddd::of('corp')->id(5)->users()->active()->update(['status' => 0])->then->persist();
$upd = $find('UPDATE `corp_users` SET');
test('批量 update 发出 UPDATE', $upd !== null, true);
if($upd){
	test('update SET status=?', str_contains($upd['sql'], '`status` = ?'), true);
	test('update WHERE 含 corp_id 与 status', str_contains($upd['sql'], '`corp_id` = ?') && str_contains($upd['sql'], '`status` = ?'), true);
	test('update 参数含 status=0', in_array(0, $upd['params'], true), true);
}

// delete（按范围）：断言 DELETE SQL
$fake->log = [];
ddd::of('corp/user')->id(9)->then->delete();
$del = $find('DELETE FROM `corp_users`');
test('delete 发出 DELETE', $del !== null, true);
test('delete WHERE id = ?', $del !== null && str_contains($del['sql'], 'WHERE `id` = ?'), true);
test('delete 绑定 id=9', $del !== null && in_array(9, $del['params'], true), true);

// delete 取消待创建（create 态）：不发出任何 SQL
$fake->log = [];
$cancel = ddd::of('corp/user')->create(['email' => 'cancel@b.com', 'password' => 'z']);
$cancel->then->delete();
test('delete 取消待创建不发出任何 SQL', $fake->log, []);

test();
