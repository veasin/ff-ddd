<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fakes.php';
use ff\ddd\ddd;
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
	'source'   => ['table' => 'corp_posts', 'primary' => 'id', '@' => ['-' => true]],
	'defs'     => ['active' => ['status', 1]],
	'uniques'  => ['id'],
], ['source' => ['table' => 'corp_posts', 'primary' => 'id', '@' => ['-' => true]]]);

// save 创建 collection
$fake->log = [];
$uid = db::save(ddd::collection('corp/user')->create(['email' => 'u1@b.com', 'password' => 'x']));
test('save collection 返回自增 id', is_int($uid), true);
test('save collection INSERT SQL', $fake->log[0]['sql'] ?? '', "INSERT INTO `corp_users` (`email`, `password`) VALUES ('u1@b.com', 'x')");

// save 创建 entity
$fake->log = [];
$pid = db::save(ddd::collection('corp/post')->create(['title' => 'p1', 'user_id' => $uid]));
test('save collection->entity 返回自增 id', is_int($pid), true);
test('save collection->entity INSERT SQL', $fake->log[0]['sql'] ?? '', "INSERT INTO `corp_posts` (`title`, `user_id`) VALUES ('p1', {$uid})");

// get
$fake->log = [];
$row = db::get(ddd::collection('corp/user')->id($uid));
test('get 假数据库返回 null', $row === null, true);
test('get SELECT SQL', $fake->log[0]['sql'] ?? '', "SELECT * FROM `corp_users` WHERE `id` = {$uid}");

// list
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

// exists
$fake->log = [];
$e = db::exists(ddd::collection('corp/user')->id($uid));
test('exists 假数据库返回 false', $e, false);
test('exists SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `id` = 1');

// delete 软删除
$fake->log = [];
$del = db::delete(ddd::collection('corp/post')->id($pid));
test('delete 假数据库返回 true', $del, true);
test('delete 软删除 UPDATE', str_starts_with($fake->log[0]['sql'] ?? '', 'UPDATE `corp_posts` SET `deleted_at` = '), true);
test('delete 追加软删除过滤', str_contains($fake->log[0]['sql'] ?? '', 'WHERE `id` = 2 AND `deleted_at` = 0'), true);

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
$ins = $fake->log[0]['sql'] ?? '';
test('mutator 大写 password', str_contains($ins, "'ABC'"), true);

// MAP：语义字段 => 列；time => 'ms'；@ 自定义列名
$memberSrc = [
	'table'   => 'corp_members',
	'primary' => 'mid',
	'fields'  => ['#' => 'member_id', 'name' => 'member_name', 'email' => 'member_email'],
	'time'    => 'ms',
	'@'       => ['+' => 'created', '~' => 'updated', '-' => 'deleted'],
];
ddd::define('corp/member', ['source' => $memberSrc, 'defs' => ['named' => ['name', 'A']]], ['source' => $memberSrc]);

$fake->log = [];
$mid = db::save(ddd::collection('corp/member')->create(['name' => 'A', 'email' => 'a@x']));
test('MAP create 返回自增 id', is_int($mid), true);
$mapIns = $fake->log[0]['sql'] ?? '';
test('MAP INSERT 列名映射', str_starts_with($mapIns, 'INSERT INTO `corp_members` (`member_name`, `member_email`, `created`, `updated`) VALUES ('), true);
preg_match("/VALUES \\('A', 'a@x', (\\d+), (\\d+)\\)/", $mapIns, $m);
test('time=ms 时间戳 13 位', isset($m[1]) && strlen($m[1]) === 13 && strlen($m[2]) === 13, true);

$fake->log = [];
db::get(ddd::collection('corp/member')->id(7), ['fields' => ['id', 'name']]);
test('MAP get 主键列与语义输出', $fake->log[0]['sql'] ?? '', 'SELECT `member_id` `id`, `member_name` `name` FROM `corp_members` WHERE `member_id` = 7 AND `deleted` = 0');

$fake->log = [];
db::save(ddd::collection('corp/member')->id(7)->update(['name' => 'B']));
$mapUpd = $fake->log[0]['sql'] ?? '';
test('MAP UPDATE 列名映射', str_starts_with($mapUpd, "UPDATE `corp_members` SET `member_name` = 'B', `updated` = "), true);
test('UPDATE 追加软删除过滤', str_contains($mapUpd, 'WHERE `member_id` = 7 AND `deleted` = 0'), true);

// 软删除读取过滤
$fake->log = [];
db::get(ddd::collection('corp/post')->id(9));
test('软删除 get 过滤', $fake->log[0]['sql'] ?? '', 'SELECT * FROM `corp_posts` WHERE `id` = 9 AND `deleted_at` = 0');

$fake->log = [];
db::count(ddd::collection('corp/post')->active());
test('软删除 count 过滤', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_posts` WHERE `status` = 1 AND `deleted_at` = 0');

$fake->log = [];
db::save(ddd::collection('corp/post')->id(9)->update(['title' => 'x']));
test('软删除 update 过滤', $fake->log[0]['sql'] ?? '', "UPDATE `corp_posts` SET `title` = 'x' WHERE `id` = 9 AND `deleted_at` = 0");

// views：语义形态自动过滤目标软删除；数据形态不感知软删除
ddd::define('blog/user', [
	'source' => ['table' => 'blog_users', 'primary' => 'id', '@' => ['-' => true]],
], null);
ddd::define('blog/post', [
	'source' => [
		'table'   => 'posts',
		'primary' => 'id',
		'views'   => [
			'list' => [
				'author' => ['fields' => ['name', 'avatar']],
				'stats'  => ['table' => 'post_stats', 'on' => ['post_id' => 'id'], 'fields' => ['view_count' => 'views']],
			],
			'data' => [
				'stats' => ['table' => 'post_stats', 'on' => ['post_id' => 'id'], 'fields' => ['view_count' => 'views']],
			],
		],
	],
	'defs' => ['published' => ['status', 1]],
], [
	'relations' => ['author' => ['concept' => 'blog/user', 'via' => ['user_id' => 'id']]],
]);

$fake->log = [];
db::list(ddd::collection('blog/post')->published(), ['page' => false]);
test('语义 view join 与软删除过滤', $fake->log[0]['sql'] ?? '', "SELECT `posts`.*, `author`.`name` `name`, `author`.`avatar` `avatar`, `stats`.`views` `view_count` FROM `posts` LEFT JOIN `blog_users` `author` ON (`author`.`user_id` = `posts`.`id` AND `author`.`deleted_at` = 0) LEFT JOIN `post_stats` `stats` ON (`stats`.`post_id` = `posts`.`id`) WHERE `posts`.`status` = 1");

$fake->log = [];
db::list(ddd::collection('blog/post'), ['page' => false], 'data');
test('数据 view 不感知软删除', $fake->log[0]['sql'] ?? '', "SELECT `posts`.*, `stats`.`views` `view_count` FROM `posts` LEFT JOIN `post_stats` `stats` ON (`stats`.`post_id` = `posts`.`id`)");

// 视图生效时忽略 opt['fields']
$fake->log = [];
db::list(ddd::collection('blog/post'), ['page' => false, 'fields' => ['id']]);
test('视图生效时忽略 opt fields', str_contains($fake->log[0]['sql'] ?? '', '`author`.`name`'), true);

// 操作符直传：符号与关键字原样交给 sql()
$fake->log = [];
$opc = ddd::collection('corp/user');
conceptOf($opc)->collection['scopes'] = [['id', [1, 2, 3], 'IN']];
db::count($opc);
test('IN 关键字直传', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `id` IN (1, 2, 3)');

$fake->log = [];
$opc = ddd::collection('corp/user');
conceptOf($opc)->collection['scopes'] = [['id', [1, 2], 'NOT IN']];
db::count($opc);
test('NOT IN 关键字直传', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `id` NOT IN (1, 2)');

$fake->log = [];
$opc = ddd::collection('corp/user');
conceptOf($opc)->collection['scopes'] = [['email', null, 'IS NULL']];
db::count($opc);
test('IS NULL 一元关键字直传', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `email` IS NULL');

$fake->log = [];
$opc = ddd::collection('corp/user');
conceptOf($opc)->collection['scopes'] = [['email', null, 'IS NOT NULL']];
db::count($opc);
test('IS NOT NULL 一元关键字直传', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `email` IS NOT NULL');

// 值单引号：db 层标记字符串，sql() 负责转义
$fake->log = [];
$opc = ddd::collection('corp/user');
conceptOf($opc)->collection['scopes'] = [['email', "a'b@x", '=']];
db::count($opc);
test('字符串值单引号转义', $fake->log[0]['sql'] ?? '', "SELECT COUNT(*) FROM `corp_users` WHERE `email` = 'a''b@x'");

// from 带别名：INSERT 取表名部分，丢弃别名
ddd::define('corp/alias', ['source' => ['table' => 'alias_users u', 'primary' => 'id']], ['source' => ['table' => 'alias_users u', 'primary' => 'id']]);
$fake->log = [];
db::save(ddd::collection('corp/alias')->create(['email' => 'a@b']));
test('INSERT from 带别名取表名', $fake->log[0]['sql'] ?? '', "INSERT INTO `alias_users` (`email`) VALUES ('a@b')");

test() |> \ff\cli\report(...);
