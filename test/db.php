<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fakes.php';
use ff\ddd\ddd;
use ff\ddd\collection;
use ff\ddd\entity;
use ff\ddd\concept;
use ff\ddd\db;
use function ff\ddd\test\install_fake_db;
use function ff\test;

ddd::reset();
$fake = install_fake_db();

ddd::define('corp/user', [
	'source'   => ['table' => 'corp_users', 'primary' => 'id'],
	'defs'     => ['active' => ['status', 1]],
	'uniques'  => ['id', 'email'],
], ['source' => ['table' => 'corp_users', 'primary' => 'id']]);
ddd::define('corp/post', [
	'source'   => ['table' => 'corp_posts', 'primary' => 'id'],
	'defs'     => ['active' => ['status', 1]],
	'uniques'  => ['id'],
], ['source' => ['table' => 'corp_posts', 'primary' => 'id']]);

// save 创建 collection
$fake->log = [];
$uid = db::save(ddd::collection('corp/user')->create(['email' => 'u1@b.com', 'password' => 'x']));
test('save collection 返回自增 id', is_int($uid), true);
test('save collection 查重 SQL', $fake->log[0]['sql'] ?? '', "SELECT COUNT(*) FROM `corp_users` WHERE `email` = 'u1@b.com'");
test('save collection INSERT SQL', $fake->log[1]['sql'] ?? '', "INSERT INTO `corp_users` (`email`, `password`) VALUES ('u1@b.com', 'x')");

// save 创建 entity（collection->create 生成 entity 视图，走 entity insert 分支）
$fake->log = [];
$pid = db::save(ddd::collection('corp/post')->create(['title' => 'p1', 'user_id' => $uid]));
test('save collection->entity 返回自增 id', is_int($pid), true);
test('save collection->entity INSERT SQL', $fake->log[0]['sql'] ?? '', "INSERT INTO `corp_posts` (`title`, `user_id`) VALUES ('p1', {$uid})");

// get（fake_pdo fetch 默认返回 null，验证不抛异常且 SQL 正确）
$fake->log = [];
$row = db::get(ddd::collection('corp/user')->id($uid));
test('get 假数据库返回 null', $row === null, true);
test('get SELECT SQL', $fake->log[0]['sql'] ?? '', "SELECT * FROM `corp_users` WHERE `id` = {$uid}");

// list（fake_pdo fetchAll 返回空数组）
$fake->log = [];
$res = db::list(ddd::collection('corp/user'));
test('list 返回结构含 count + list', isset($res['count']) && isset($res['list']), true);
test('list 假数据库 count=0', $res['count'], 0);
test('list 假数据库 list=[]', $res['list'], []);
test('list COUNT SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users`');

// count
$fake->log = [];
$c = db::count(ddd::collection('corp/user'));
test('count 返回整数', is_int($c), true);
test('count 假数据库=0', $c, 0);
test('count SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users`');

// exists（无行时返回 false）
$fake->log = [];
$e = db::exists(ddd::collection('corp/user')->id($uid));
test('exists 假数据库返回 false', $e, false);
test('exists SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `id` = 1');

// delete 实体（无行时仍返回 true，ff\db 将 exec 结果归一化为 true）
$fake->log = [];
$del = db::delete(ddd::collection('corp/post')->id($pid));
test('delete 假数据库返回 true', $del, true);
test('delete SQL', $fake->log[0]['sql'] ?? '', 'DELETE FROM `corp_posts` WHERE `id` = 2');

// 重复键：先插入一次成功，再用自定义 fake 让第二次 COUNT 返回 1
$fake->log = [];
db::save(ddd::collection('corp/user')->create(['email' => 'u1@b.com', 'password' => 'x']));
$fake->log = [];
$countingFake = new class(new \ff\ddd\test\fake_pdo()) extends \ff\ddd\test\fake_pdo{
	public int $countCalls = 0;
	public function prepare(string $query, array $options = []): \PDOStatement|false{
		if(str_contains($query, 'SELECT COUNT')){
			$this->countCalls++;
			return new class($query, $this->log, $this) extends \ff\ddd\test\fake_stmt{
				private $outer;
				public function __construct(string $sql, array &$log, $outer){
					parent::__construct($sql, $log);
					$this->outer = $outer;
				}
				public function fetch($mode = null, $cursorOrientation = \PDO::FETCH_ORI_NEXT, $cursorOffset = 0): mixed{
					$val = $this->outer->countCalls === 1 ? [1] : [0];
					$this->log[] = ['sql' => $this->sql, 'params' => []];
					return $val;
				}
			};
		}
		return parent::prepare($query, $options);
	}
};
\ff\container('#resource/pdo:', fn() => $countingFake);
\ff\resource\pdo(null);
try{
	db::save(ddd::collection('corp/user')->create(['email' => 'u1@b.com', 'password' => 'x']));
	test('重复键抛异常', false, true);
}catch(\DomainException $ex){
	test('重复键抛 DomainException', str_contains($ex->getMessage(), "值重复（概念 'corp/user'）"), true);
}finally{
	\ff\container('#resource/pdo:', fn() => $fake);
	\ff\resource\pdo(null);
}

// pending ref
$fake->log = [];
$pid2 = db::save(ddd::collection('corp/post')->create(['title' => 'p2', 'user_id' => $uid]));
test('pending ref 返回 id', is_int($pid2), true);
test('pending ref INSERT SQL', $fake->log[0]['sql'] ?? '', "INSERT INTO `corp_posts` (`title`, `user_id`) VALUES ('p2', {$uid})");

// mutator
$fake->log = [];
ddd::define('corp/user2', [
	'source'   => ['table' => 'corp_users2', 'primary' => 'id'],
	'defs'     => ['active' => ['status', 1]],
	'uniques'  => ['id', 'email'],
	'mutators' => ['password' => static fn($v) => strtoupper($v)],
], ['source' => ['table' => 'corp_users2', 'primary' => 'id']]);
$uid3 = db::save(ddd::collection('corp/user2')->create(['email' => 'u3@b.com', 'password' => 'abc']));
$ins = $fake->log[1]['sql'] ?? '';
test('mutator 大写 password', str_contains($ins, "'ABC'"), true);

test() |> \ff\cli\report(...);
