<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fakes.php';
use ff\ddd\ddd;
use ff\ddd\collection;
use ff\ddd\entity;
use ff\ddd\concept;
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
$uid2 = ddd::collection('corp/user')->create(['email' => 'lv1@b.com', 'password' => 'x'])->then->persist();
test('lv1 create 正常（假自增返回）', is_int($uid2), true);
test('lv1 create 查重 SQL', $fake->log[0]['sql'] ?? '', "SELECT COUNT(*) FROM `corp_users` WHERE `email` = 'lv1@b.com'");
$lv1Ins = $fake->log[1]['sql'] ?? '';
test('lv1 create INSERT 携带 email', str_contains($lv1Ins, "'lv1@b.com'"), true);
test('lv1 create INSERT password 已 hash', str_contains($lv1Ins, '$2y$'), true);
test('lv1 create params', $fake->log[1]['params'] ?? null, []);
$fake->log = [];
ddd::collection('corp/user')->create(['email' => 'lv1vip@b.com', 'password' => 'x', 'is_vip' => 1])->then->persist();
$fake->log = [];
$vipList = ddd::collection('corp/user')->vip()->then->list();
test('lv1 vip() COUNT SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `is_vip` = 1');
test('lv1 vip() COUNT params', $fake->log[0]['params'] ?? null, []);

$fake->log = [];
$tokId = ddd::collection('corp/user')->id($uid2)->tokens()->create(['token' => 'lv1tok', 'client' => 'web'])->then->persist();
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
ddd::collection('vip/user')->create(['email' => 'inh@b.com', 'password' => 'x', 'is_vip' => 1])->then->persist();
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

test();
