<?php
// test/ddd.php — ddd 入口（define/of/registry/reset + lv1 类映射 + base 继承/缩减）
//          构建层断言零 DB；涉及 persist 的部分用假 PDO 捕获 SQL（零真实库）
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fakes.php';
use ff\ddd\ddd;
use ff\ddd\concept\collection;
use ff\ddd\concept\entity;
use function ff\ddd\test\install_fake_db;
use function ff\test;

// ---- lv1 使用者类（概念即节点基类，视图子类 extends concept\collection / concept\entity）----
class UserCol extends collection{
	public const array CONCEPT = [
		'source'    => ['table' => 'corp_users', 'primary' => 'id'],
		'defs'     => ['active' => ['status', 1], 'vip' => ['is_vip', 1]],
		'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
		'mutators'  => ['password' => static function($v){ return is_string($v) ? password_hash($v, PASSWORD_DEFAULT) : $v; }],
		'uniques'   => ['id', 'email'],
	];
	public function vip(): static{ $this->scopes[] = ['is_vip', 1, 'eq']; return $this; }
}
class UserEnt extends entity{
	public const array CONCEPT = [
		'source'    => ['table' => 'corp_users', 'primary' => 'id'],
		'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
	];
	public function tokens(){ $this->relation('tokens'); return $this->fork(collection::class); }
}

$fake = install_fake_db();
ddd::reset();

// --- 基础注册/解析 ---
ddd::define('corp/user', ['source' => ['table' => 'corp_users', 'primary' => 'id'], 'defs' => ['active' => ['status', 1]], 'uniques' => ['id', 'email']]);
test('define 后 registry 返数组', is_array(ddd::registry('corp/user')), true);
test('concepts 含 corp/user', in_array('corp/user', ddd::concepts(), true), true);

// of() 返回可识别视图节点
test('of() => collection 视图', ddd::of('corp/user') instanceof collection, true);
test('of()->id() => entity 视图', ddd::of('corp/user')->id(1) instanceof entity, true);

// reset
ddd::reset();
test('reset 后 concepts 空', ddd::concepts(), []);

// --- lv1 节点类（CONCEPT 常量 + 自定义方法）---
ddd::define('corp/user/token', ['source' => ['table' => 'corp_user_tokens', 'primary' => 'id']]);
ddd::define('corp/user', UserCol::class);   // 注册即映射

test('lv1 of() 返回使用者集合视图类', ddd::of('corp/user') instanceof UserCol, true);
$fake->log = [];
$uid2 = ddd::of('corp/user')->create(['email' => 'lv1@b.com', 'password' => 'x'])->then->persist();
test('lv1 create 正常（假自增返回）', is_int($uid2), true);
test('lv1 create SQL', $fake->log[0]['sql'] ?? '', "INSERT INTO `corp_users` (`email`, `password`) VALUES ('lv1@b.com', 'x')");
test('lv1 create params', $fake->log[0]['params'] ?? null, []);
$fake->log = [];
ddd::of('corp/user')->create(['email' => 'lv1vip@b.com', 'password' => 'x', 'is_vip' => 1])->then->persist();
// vip() 自定义范围方法
$fake->log = [];
$vipList = ddd::of('corp/user')->vip()->then->list();
test('lv1 vip() COUNT SQL', $fake->log[0]['sql'] ?? '', 'SELECT COUNT(*) FROM `corp_users` WHERE `is_vip` = 1');
test('lv1 vip() COUNT params', $fake->log[0]['params'] ?? null, []);

// 单体自定义关系方法 + 依赖链（断言 token INSERT 回填 user_id）
$fake->log = [];
$tokId = ddd::of('corp/user')->id($uid2)->tokens()->create(['token' => 'lv1tok', 'client' => 'web'])->then->persist();
test('lv1 单体关系 tokens() 依赖链返回 id', is_int($tokId), true);
test('lv1 tokens() INSERT SQL', $fake->log[0]['sql'] ?? '', "INSERT INTO `corp_user_tokens` (`token`, `client`, `user_id`) VALUES ('lv1tok', 'web', {$uid2})");
test('lv1 tokens() INSERT params', $fake->log[0]['params'] ?? null, []);

// 直接 new 使用者集合类
$direct = new UserCol();
test('lv1 new 集合视图类可用', $direct instanceof collection, true);
test('lv1 new 集合视图类继承范围方法', method_exists($direct, 'vip'), true);
test('lv1 new 集合视图类 name 回退类名', $direct->name, 'UserCol');

// --- base 继承 + 缩减（数组）---
ddd::reset();
ddd::define('corp/user', [
	'source'   => ['table' => 'corp_users', 'primary' => 'id'],
	'defs'     => ['active' => ['status', 1], 'newest' => ['created_at', null, 'desc']],
	'relations'=> ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
	'uniques'  => ['id', 'email'],
]);
ddd::define('vip/user', [
	'base'  => 'corp/user',
	'defs'=> ['active' => ['is_vip', 1], 'newest' => null],
]);
$inh = ddd::registry('vip/user');
test('base 继承 source', ($inh['source']['table'] ?? null), 'corp_users');
test('base 继承 relations', isset($inh['relations']['tokens']), true);
test('base 追加 defs（active 来自子）', ($inh['defs']['active'] ?? null), ['is_vip', 1]);
test('base 缩减生效（newest 已删）', !isset($inh['defs']['newest']), true);
$fake->log = [];
ddd::of('vip/user')->create(['email' => 'inh@b.com', 'password' => 'x', 'is_vip' => 1])->then->persist();
test('base 唯一键查重 SQL', $fake->log[0]['sql'] ?? '', "SELECT COUNT(*) FROM `corp_users` WHERE `email` = 'inh@b.com'");
test('base 唯一键查重 params', $fake->log[0]['params'] ?? null, []);
test('base INSERT SQL', $fake->log[1]['sql'] ?? '', "INSERT INTO `corp_users` (`email`, `password`, `is_vip`) VALUES ('inh@b.com', 'x', 1)");
test('base INSERT params', $fake->log[1]['params'] ?? null, []);

// --- base 指向类名（读常量不实例化）---
ddd::reset();
ddd::define('corp/user/token', ['source' => ['table' => 'corp_user_tokens', 'primary' => 'id']]);
ddd::define('corp/user', UserCol::class);
ddd::define('vip/user', ['base' => 'corp/user', 'defs' => ['active' => ['is_vip', 1]]]);
$inh2 = ddd::registry('vip/user');
test('base→类名：继承 source', ($inh2['source']['table'] ?? null), 'corp_users');
test('base→类名：继承 relations', isset($inh2['relations']['tokens']), true);
test('base→类名：子 defs 追加', ($inh2['defs']['active'] ?? null), ['is_vip', 1]);

test();
