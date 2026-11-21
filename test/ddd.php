<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fakes.php';
use ff\ddd\concept;
use ff\ddd\db;
use function ff\ddd\ddd;
use function ff\container;
use function ff\ddd\test\install_fake_db;
use function ff\test;

class UserConcept extends concept{
	public const array CONCEPT = [
		'source'    => ['table' => 'corp_users', 'primary' => 'id'],
		'defs'      => ['active' => ['status', 1], 'vip' => ['is_vip', 1]],
		'mutators'  => ['password' => static function($v){ return is_string($v) ? password_hash($v, PASSWORD_DEFAULT) : $v; }],
		'uniques'   => ['id', 'email'],
		'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
	];
	public function vip(): static{ $this->state['scopes'][] = ['is_vip', 1, '=']; return $this; }
}

$fake = install_fake_db();
reset_ddd();

// ── ddd() 四态 ──────────────────────────────────────────
ddd('corp/user', ['source' => ['table' => 'corp_users', 'primary' => 'id'], 'defs' => ['active' => ['status', 1]], 'uniques' => ['id', 'email']]);
test('定义写入容器', is_array(container('^#ddd.corp/user')), true);
test('注册表含 corp/user', array_key_exists('corp/user', container('^#ddd') ?? []), true);
test('ddd(name) 实例化 concept', ddd('corp/user') instanceof concept, true);
test('ddd(name)->id() 仍 concept', ddd('corp/user')->id(1) instanceof concept, true);

reset_ddd();
test('reset 后注册表空', container('^#ddd') ?? [], []);
test('reset 后默认源空', container('^#ddd-source') ?? [], []);

ddd(null, ['db' => 'warehouse']);
test('ddd(null, cfg) 写默认源', container('^#ddd-source.db'), 'warehouse');
ddd(null, []);
test('ddd(null, []) 清空默认源', container('^#ddd-source') ?? [], []);

ddd('tmp/x', ['source' => ['table' => 't']]);
ddd('tmp/x', null);
test('ddd(name, null) 删除定义', container('^#ddd.tmp/x'), null);
test('删除后注册表不含', array_key_exists('tmp/x', container('^#ddd') ?? []), false);
test('未定义概念抛 DomainException', fn() => ddd('never/defined'), \DomainException::class);

// ── lv1 单类 ────────────────────────────────────────────
ddd('corp/user/token', ['source' => ['table' => 'corp_user_tokens', 'primary' => 'id']]);
ddd('corp/user', UserConcept::class);
test('lv1 实例化为使用者 concept 类', ddd('corp/user') instanceof UserConcept, true);

$fake->log = [];
$uid2 = db::save(ddd('corp/user')->CREATE(['email' => 'lv1@b.com', 'password' => 'x']));
test('lv1 CREATE 返回自增 id', is_int($uid2), true);
$lv1Ins = $fake->log[0]['sql'] ?? '';
test('lv1 CREATE INSERT 携带 email', str_contains($lv1Ins, "'lv1@b.com'"), true);
test('lv1 CREATE INSERT password 已 hash', str_contains($lv1Ins, '$2y$'), true);
test('lv1 CREATE params', $fake->log[0]['params'] ?? null, []);

$fake->log = [];
db::save(ddd('corp/user')->CREATE(['email' => 'lv1vip@b.com', 'password' => 'x', 'is_vip' => 1]));
$fake->log = [];
$vipList = db::list(ddd('corp/user')->vip());
test('lv1 vip() COUNT SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `is_vip` = 1');
test('lv1 vip() COUNT params', $fake->log[0]['params'] ?? null, []);

$fake->log = [];
$tokId = db::save(ddd('corp/user')->id($uid2)->tokens->CREATE(['token' => 'lv1tok', 'client' => 'web']));
test('lv1 关系依赖链返回 id', is_int($tokId), true);
test('lv1 tokens INSERT SQL', $fake->log[0]['sql'] ?? '', "INSERT INTO `corp_user_tokens` (`token`, `client`, `user_id`) VALUES ('lv1tok', 'web', {$uid2})");
test('lv1 tokens INSERT params', $fake->log[0]['params'] ?? null, []);

$direct = new UserConcept();
test('lv1 new 可用', $direct instanceof concept, true);
test('lv1 new 继承自定义范围方法', method_exists($direct, 'vip'), true);
test('lv1 new name 回退类名', $direct->name, UserConcept::class);

// ── base 单链继承 ───────────────────────────────────────
reset_ddd();
ddd('corp/user', [
	'source'  => ['table' => 'corp_users', 'primary' => 'id'],
	'defs'    => ['active' => ['status', 1], 'newest' => ['created_at', null, 'desc']],
	'uniques' => ['id', 'email'],
]);
ddd('vip/user', [
	'base' => 'corp/user',
	'defs' => ['active' => ['is_vip', 1], 'newest' => null],
]);
$inh = container('^#ddd.vip/user');
test('base 继承 source', ($inh['source']['table'] ?? null), 'corp_users');
test('base 追加 defs（active 来自子）', ($inh['defs']['active'] ?? null), ['is_vip', 1]);
test('base 缩减生效（newest 已删）', !isset($inh['defs']['newest']), true);
$fake->log = [];
db::save(ddd('vip/user')->CREATE(['email' => 'inh@b.com', 'password' => 'x', 'is_vip' => 1]));
test('base INSERT SQL', $fake->log[0]['sql'] ?? '', "INSERT INTO `corp_users` (`email`, `password`, `is_vip`) VALUES ('inh@b.com', 'x', 1)");
test('base INSERT params', $fake->log[0]['params'] ?? null, []);

reset_ddd();
ddd('corp/user/token', ['source' => ['table' => 'corp_user_tokens', 'primary' => 'id']]);
ddd('corp/user', UserConcept::class);
ddd('vip/user', ['base' => 'corp/user', 'defs' => ['active' => ['is_vip', 1]]]);
$inh2 = container('^#ddd.vip/user');
test('base→类名：继承 source', ($inh2['source']['table'] ?? null), 'corp_users');
test('base→类名：子 defs 追加', ($inh2['defs']['active'] ?? null), ['is_vip', 1]);
test('base→类名：同链继承 relations', isset($inh2['relations']['tokens']), true);

// views 配置：base 按段名、段内别名逐项合并
reset_ddd();
ddd('blog/user', ['source' => ['table' => 'blog_users', 'primary' => 'id']]);
ddd('base/blog/post', [
	'source' => ['table' => 'posts', 'primary' => 'id', 'views' => [
		'list' => ['a' => ['table' => 'ta', 'on' => ['id' => 'id']]],
	]],
]);
ddd('blog/post', [
	'base'   => 'base/blog/post',
	'source' => ['views' => [
		'list' => ['b' => ['table' => 'tb', 'on' => ['id' => 'id']]],
		'get'  => ['c' => ['table' => 'tc', 'on' => ['id' => 'id']]],
	]],
]);
$v = container('^#ddd.blog/post')['source']['views'] ?? null;
test('base 继承 views：list.a 保留', isset($v['list']['a']), true);
test('base 继承 views：list.b 追加', isset($v['list']['b']), true);
test('base 继承 views：get.c 追加', isset($v['get']['c']), true);

// 单份 source：同处定义 defs / relations / views，无 ent→col 回退
reset_ddd();
ddd('sh/user', ['source' => ['table' => 'sh_users', 'primary' => 'id']]);
ddd('sh/post', [
	'source' => ['table' => 'sh_posts', 'primary' => 'id', 'views' => [
		'list' => ['a' => ['table' => 'ta', 'on' => ['id' => 'id']]],
		'get'  => ['c' => ['table' => 'tc', 'on' => ['id' => 'id']]],
	]],
	'relations' => ['author' => ['concept' => 'sh/user', 'via' => ['user_id' => 'id']]],
]);
$ec = ddd('sh/post');
$es = $ec->source();
test('单份 source：table 来自配置', $es['table'], 'sh_posts');
test('单份 source：list.a 可解析', $ec->source('list')['join'][0]['table']['a'] ?? null, 'ta');
test('单份 source：get.c 可解析', $ec->source('get')['join'][0]['table']['c'] ?? null, 'tc');
test('数据 view on 原样透传', $ec->source('list')['join'][0]['on'] ?? null, ['id' => 'id']);

test() |> \ff\cli\report(...);
