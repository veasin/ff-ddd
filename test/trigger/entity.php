<?php
// test/trigger/entity.php — entityTrigger（执行层：用假 PDO 捕获发出的 SQL/参数，零真实库）
declare(strict_types=1);
include __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../fakes.php';
use ff\ddd\ddd;
use ff\ddd\entity;
use ff\ddd\trigger\entity as entityTrigger;
use function ff\ddd\test\install_fake_db;
use function ff\test;

$fake = install_fake_db();
ddd::reset();
registerConcepts();

$find = function(string $prefix) use($fake): ?array{
	foreach($fake->log as $e) if(str_starts_with($e['sql'], $prefix)) return $e;
	return null;
};

// get 未命中
$fake->log = [];
$r = ddd::collection('corp/user')->id(5)->then->get();
test('entityTrigger get 未命中 = null', $r, null);
test('get SQL', $fake->log[0]['sql'] ?? '', 'SELECT * FROM `corp_users` WHERE `id` = 5');
test('get params', $fake->log[0]['params'] ?? null, []);

// persist create：断言 INSERT + password 已 hash
$fake->log = [];
$fake->resetSeq();
$uid = ddd::collection('corp/user')->create(['email' => 'e@b.com', 'password' => 'secret'])->then->persist();
test('entityTrigger persist 返回 id（假自增）', is_int($uid), true);
$uniqueFind = $find('SELECT COUNT(*)');
test('create 唯一键查重 WHERE email', $uniqueFind['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `email` = \'e@b.com\'');
$ins = $find('INSERT INTO `corp_users`');
test('create 发出 INSERT', $ins !== null, true);
test('create INSERT 携带 email=e@b.com', $ins !== null && str_contains($ins['sql'], "'e@b.com'"), true);
test('create INSERT password 已 hash（非原串）', $ins !== null && !str_contains($ins['sql'], "'secret'"), true);
test('create INSERT params', $ins['params'] ?? null, []);

// exists / count：走 WHERE id 的 COUNT 路径
$fake->log = [];
ddd::collection('corp/user')->id($uid)->then->exists();
test('exists SQL', $fake->log[0]['sql'] ?? '', "SELECT COUNT(*) FROM `corp_users` WHERE `id` = {$uid}");
test('exists params', $fake->log[0]['params'] ?? null, []);

// update（单体）
$fake->log = [];
ddd::collection('corp/user')->id($uid)->update(['nick_name' => '新名'])->then->persist();
test('单体 update SQL', $fake->log[0]['sql'] ?? '', "UPDATE `corp_users` SET `nick_name` = '新名' WHERE `id` = {$uid}");
test('单体 update params', $fake->log[0]['params'] ?? null, []);

// delete
$fake->log = [];
ddd::collection('corp/user')->id($uid)->then->delete();
test('delete SQL', $fake->log[0]['sql'] ?? '', "DELETE FROM `corp_users` WHERE `id` = {$uid}");
test('delete params', $fake->log[0]['params'] ?? null, []);

// persist 有 pending 走依赖链
$fake->log = [];
$fake->resetSeq();
$u2 = ddd::collection('corp/user')->create(['email' => 'e2@b.com', 'password' => 'x'])->then->persist();
$tokId = ddd::collection('corp/user')->id($u2)->tokens()->create(['token' => 't2', 'client' => 'web'])->then->persist();
test('实体关系内 pending 持久化返回 token id', is_int($tokId), true);
$tokIns = $find('INSERT INTO `corp_user_tokens`');
test('pending 回填 user_id 进 token INSERT', $tokIns['sql'] ?? '', "INSERT INTO `corp_user_tokens` (`token`, `client`, `user_id`) VALUES ('t2', 'web', {$u2})");
test('pending 回填 token INSERT params', $tokIns['params'] ?? null, []);

// with 查询级联（get 段 join；单体 from col fallback）
ddd::define('blog/user', ['source' => ['table' => 'blog_users', 'primary' => 'id']], null);
ddd::define('blog/post', [
	'source' => ['table' => 'posts', 'primary' => 'id'],
	'with'   => [
		'get' => [
			'author' => [
				'concept' => 'blog/user',
				'via'     => ['user_id' => 'id'],
				'fields'  => ['name', 'avatar'],
			],
		],
	],
], []);

$fake->log = [];
ddd::collection('blog/post')->id(5)->then->get();
test('get with join SQL', $fake->log[0]['sql'] ?? '', 'SELECT `posts`.*, `author`.`name` `author`.`name`, `author`.`avatar` `author`.`avatar` FROM `posts` LEFT JOIN `blog_users` `author` ON (`author`.`user_id` = `id`) WHERE `id` = 5');
test('get with join params', $fake->log[0]['params'] ?? null, []);

$fake->log = [];
ddd::collection('blog/post')->id(5)->then->get([], null);
test('get with 禁用（null）回退单表', $fake->log[0]['sql'] ?? '', 'SELECT * FROM `posts` WHERE `id` = 5');

test();
