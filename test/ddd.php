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

class UserCol extends collection{
	public const array CONCEPT = [
		'source'    => ['table' => 'corp_users', 'primary' => 'id'],
		'defs'     => ['active' => ['status', 1], 'vip' => ['is_vip', 1]],
		'mutators'  => ['password' => static function($v){ return is_string($v) ? password_hash($v, PASSWORD_DEFAULT) : $v; }],
		'uniques'   => ['id', 'email'],
	];
	public function vip(): static{ $this->concept->collection['scopes'][] = ['is_vip', 1, 'eq']; return $this; }
}
class UserEnt extends entity{
	public const array CONCEPT = [
		'source'    => ['table' => 'corp_users', 'primary' => 'id'],
		'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
	];
}

$fake = install_fake_db();
ddd::reset();

ddd::define('corp/user', ['source' => ['table' => 'corp_users', 'primary' => 'id'], 'defs' => ['active' => ['status', 1]], 'uniques' => ['id', 'email']], []);
test('define 后 registry 返数组', is_array(ddd::registry('corp/user')), true);
test('concepts 含 corp/user', in_array('corp/user', ddd::concepts(), true), true);

test('collection() => collection 视图', ddd::collection('corp/user') instanceof collection, true);
test('collection()->id() => entity 视图', ddd::collection('corp/user')->id(1) instanceof entity, true);

ddd::reset();
test('reset 后 concepts 空', ddd::concepts(), []);

ddd::define('corp/user/token', ['source' => ['table' => 'corp_user_tokens', 'primary' => 'id']], []);
ddd::define('corp/user', UserCol::class, UserEnt::class);

test('lv1 collection() 返回使用者集合视图类', ddd::collection('corp/user') instanceof UserCol, true);
$fake->log = [];
$uid2 = db::save(ddd::collection('corp/user')->create(['email' => 'lv1@b.com', 'password' => 'x']));
test('lv1 create 正常（假自增返回）', is_int($uid2), true);
test('lv1 create 查重 SQL', $fake->log[0]['sql'] ?? '', "SELECT COUNT(*) FROM `corp_users` WHERE `email` = 'lv1@b.com'");
$lv1Ins = $fake->log[1]['sql'] ?? '';
test('lv1 create INSERT 携带 email', str_contains($lv1Ins, "'lv1@b.com'"), true);
test('lv1 create INSERT password 已 hash', str_contains($lv1Ins, '$2y$'), true);
test('lv1 create params', $fake->log[1]['params'] ?? null, []);
$fake->log = [];
db::save(ddd::collection('corp/user')->create(['email' => 'lv1vip@b.com', 'password' => 'x', 'is_vip' => 1]));
$fake->log = [];
$vipList = db::list(ddd::collection('corp/user')->vip());
test('lv1 vip() COUNT SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `is_vip` = 1');
test('lv1 vip() COUNT params', $fake->log[0]['params'] ?? null, []);

$fake->log = [];
$tokId = db::save(ddd::collection('corp/user')->id($uid2)->tokens->create(['token' => 'lv1tok', 'client' => 'web']));
test('lv1 单体关系 tokens() 依赖链返回 id', is_int($tokId), true);
test('lv1 tokens() INSERT SQL', $fake->log[0]['sql'] ?? '', "INSERT INTO `corp_user_tokens` (`token`, `client`, `user_id`) VALUES ('lv1tok', 'web', {$uid2})");
test('lv1 tokens() INSERT params', $fake->log[0]['params'] ?? null, []);

$direct = new UserCol();
test('lv1 new 集合视图类可用', $direct instanceof collection, true);
test('lv1 new 集合视图类继承范围方法', method_exists($direct, 'vip'), true);
test('lv1 new 集合视图类 name 回退类名', conceptOf($direct)->name, 'UserCol');

ddd::reset();
ddd::define('corp/user', [
	'source'   => ['table' => 'corp_users', 'primary' => 'id'],
	'defs'     => ['active' => ['status', 1], 'newest' => ['created_at', null, 'desc']],
	'uniques'  => ['id', 'email'],
], []);
ddd::define('vip/user', [
	'base'  => 'corp/user',
	'defs'=> ['active' => ['is_vip', 1], 'newest' => null],
], []);
$inh = ddd::registry('vip/user');
test('base 继承 source', ($inh[0]['source']['table'] ?? null), 'corp_users');
test('base 追加 defs（active 来自子）', ($inh[0]['defs']['active'] ?? null), ['is_vip', 1]);
test('base 缩减生效（newest 已删）', !isset($inh[0]['defs']['newest']), true);
$fake->log = [];
db::save(ddd::collection('vip/user')->create(['email' => 'inh@b.com', 'password' => 'x', 'is_vip' => 1]));
test('base 唯一键查重 SQL', $fake->log[0]['sql'] ?? '', "SELECT COUNT(*) FROM `corp_users` WHERE `email` = 'inh@b.com'");
test('base 唯一键查重 params', $fake->log[0]['params'] ?? null, []);
test('base INSERT SQL', $fake->log[1]['sql'] ?? '', "INSERT INTO `corp_users` (`email`, `password`, `is_vip`) VALUES ('inh@b.com', 'x', 1)");
test('base INSERT params', $fake->log[1]['params'] ?? null, []);

ddd::reset();
ddd::define('corp/user/token', ['source' => ['table' => 'corp_user_tokens', 'primary' => 'id']], []);
ddd::define('corp/user', UserCol::class, UserEnt::class);
ddd::define('vip/user', ['base' => 'corp/user', 'defs' => ['active' => ['is_vip', 1]]]);
$inh2 = ddd::registry('vip/user');
test('base→类名：继承 source', ($inh2[0]['source']['table'] ?? null), 'corp_users');
test('base→类名：子 defs 追加', ($inh2[0]['defs']['active'] ?? null), ['is_vip', 1]);

// with 配置：col normalize 默认 [] / base 整键替换 / ent 整数组 fallback（entity 定义时整数组遮蔽 col）
ddd::reset();
ddd::define('blog/user', ['source' => ['table' => 'blog_users', 'primary' => 'id']], null);
ddd::define('base/blog/post', [
	'source' => ['table' => 'posts', 'primary' => 'id'],
	'with'   => [
		'list' => ['a' => ['concept' => 'blog/user', 'via' => ['user_id' => 'id']]],
	],
], null);
ddd::define('blog/post', [
	'base'  => 'base/blog/post',
	'with'  => [
		'list' => ['b' => ['concept' => 'blog/user', 'via' => ['post_id' => 'id']]],
		'get'  => ['c' => ['concept' => 'blog/user', 'via' => ['user_id' => 'id']]],
	],
], []);
$w = ddd::registry('blog/post')[0]['with'] ?? null;
test('normalize col with 默认存在', is_array($w), true);
test('base 继承 with：整键替换（父 list.a 不再存在）', !isset($w['list']['a']), true);
test('base 继承 with：子 list.b 保留', isset($w['list']['b']), true);
test('base 继承 with：子 get.c 保留', isset($w['get']['c']), true);

// ent 整数组 fallback：entity 未定义 with 时读取 col 的 with
ddd::reset();
ddd::define('fb/user', ['source' => ['table' => 'fb_users', 'primary' => 'id']], null);
ddd::define('fb/post', [
	'source' => ['table' => 'fb_posts', 'primary' => 'id'],
	'with'   => [
		'list' => ['a' => ['concept' => 'fb/user', 'via' => ['user_id' => 'id'], 'fields' => ['name']]],
		'get'  => ['b' => ['concept' => 'fb/user', 'via' => ['user_id' => 'id']]],
	],
], []);
$entC = conceptOf(ddd::collection('fb/post')->id(1));
test('ent with fallback：整数组继承 col', ($entC['with']['list']['a']['fields'] ?? null), ['name']);
test('ent with fallback：get 段继承 col', isset($entC['with']['get']['b']), true);

// entity 自定 with：整数组遮蔽 col，不按段回退
ddd::reset();
ddd::define('sh/user', ['source' => ['table' => 'sh_users', 'primary' => 'id']], null);
ddd::define('sh/post', [
	'source' => ['table' => 'sh_posts', 'primary' => 'id'],
	'with'   => [
		'list' => ['a' => ['concept' => 'sh/user', 'via' => ['user_id' => 'id']]],
		'get'  => ['b' => ['concept' => 'sh/user', 'via' => ['user_id' => 'id']]],
	],
], [
	'with' => [
		'get' => ['c' => ['concept' => 'sh/user', 'via' => ['user_id' => 'id']]],
	],
]);
$entC2 = conceptOf(ddd::entity('sh/post'));
test('ent 自定 with：col 的 list 段被遮蔽', !isset($entC2['with']['list']), true);
test('ent 自定 with：get 段取 entity', isset($entC2['with']['get']['c']), true);

test() |> \ff\cli\report(...);
