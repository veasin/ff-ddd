<?php
// test/concept.php — concept 基类（纯单元，零 DB）
// 单文件自包含：可直接 `php test/concept.php` 运行（参考 ff 测试范式）
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
use ff\ddd\concept;
use ff\ddd\concept\collection;
use ff\ddd\concept\entity;
use ff\ddd\ddd;
use function ff\test;

// 概念注册不涉及真实库，仅展开配置
ddd::reset();
ddd::define('corp/user', [
	'source'   => ['table' => 'corp_users', 'primary' => 'id'],
	'defs'     => ['active' => ['status', 1]],
	'relations'=> ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
	'mutators' => ['password' => static function($v){ return is_string($v) ? password_hash($v, PASSWORD_DEFAULT) : $v; }],
	'uniques'  => ['id', 'email'],
]);

$c = ddd::of('corp/user');
test('concept 构造展开 source', $c->source['table'], 'corp_users');
test('concept 构造展开 defs', $c->defs['active'] ?? null, ['status', 1]);

// 可变状态：scopeAdd 通过 id() 测试 / create 通过 create() 测试
$c->id(5);
test('id() 追加范围', count($c->scopes), 1);
test('id() 形状 [field, value, op]', $c->scopes[0], ['id', 5, 'eq']);
$e = $c->create(['email' => 'a@b.com', 'password' => 'x']);
test('create() 写入 create 态', $e->create, ['email' => 'a@b.com', 'password' => 'x']);

// scopeRemove 通过 reflection 测试
$ref = new \ReflectionClass($c);
$scopeRemove = $ref->getMethod('scopeRemove');
$scopeRemove->setAccessible(true);
$scopeRemove->invoke($c, 'id');
test('scopeRemove 清空同名范围', count($c->scopes), 0);

// mergeUpdate 通过 update() 测试
$c->update(['nick' => 'x'])->update(['age' => 30]);
test('update 多次合并', $c->update, ['nick' => 'x', 'age' => 30]);

// __clone 隔离：fork（集合视图克隆状态）
$orig = ddd::of('corp/user');
$refOrig = new \ReflectionClass($orig);
$scopesProp = $refOrig->getProperty('scopes');
$scopesProp->setAccessible(true);
$scopesProp->setValue($orig, [...$scopesProp->getValue($orig), ['status', 1, 'eq']]);
// 直接设置 create 属性（setCreate 已内联到 collection::create）
$createProp = $refOrig->getProperty('create');
$createProp->setAccessible(true);
$createProp->setValue($orig, ['email' => 'c@b.com']);
$clone = $orig->fork(collection::class);   // 派生集合视图克隆状态（fork 唯一派生入口）
$scopesProp->setValue($clone, [...$scopesProp->getValue($clone), ['status', 0, 'eq']]);
test('__clone 隔离：原对象 create 态不受克隆修改影响', $orig->create, ['email' => 'c@b.com']);
test('__clone：克隆拥有独立范围', count($clone->scopes), 2);

// __serialize 纯状态（缺省省略）+ 等价 round-trip 无过程结构
$arr = $orig->__serialize();
test('__serialize 含 source', $arr['source']['table'], 'corp_users');
test('__serialize 含 create', $arr['create'], ['email' => 'c@b.com']);
test('__serialize 无 concept 过程结构', array_key_exists('concept', $arr), false);

// resolvedRefs 依赖解析（由 trigger 调用）：refs 已知值优先，pending 回填次之
test('CONCEPT 常量默认空', concept::CONCEPT, []);

// —— 视图判定（数组即编码视图类型，经 ddd::of 路由）——
// 纯集合数组（无 create，无 uniques 范围）→ collection
ddd::define('test/collection', ddd::registry('corp/user'));
test('空集合数组 => collection', ddd::of('test/collection') instanceof collection, true);
// 含 create（创建态单体）→ entity
ddd::define('test/create-entity', array_merge(ddd::registry('corp/user'), ['create' => ['email' => 'n@b.com']]));
test('含 create => entity', ddd::of('test/create-entity') instanceof entity, true);
// scopes 命中 uniques（email ∈ uniques）→ entity
ddd::define('test/scope-entity', array_merge(ddd::registry('corp/user'), ['scopes' => [['email', 'n@b.com', 'eq']]]));
test('范围命中 uniques => entity', ddd::of('test/scope-entity') instanceof entity, true);
// 仅 update（集合批量更新）→ collection（update 不代表单体）
ddd::define('test/update-collection', array_merge(ddd::registry('corp/user'), ['update' => ['status' => 0]]));
test('仅 update（集合批量）=> collection', ddd::of('test/update-collection') instanceof collection, true);
// round-trip：of 构建 → __serialize → of 重建，视图类型一致
$rt1 = ddd::of('corp/user')->create(['email' => 'rt@b.com', 'password' => 'x']);
$rtArr = $rt1->__serialize();
ddd::define('test/roundtrip', $rtArr);
$rt2 = ddd::of('test/roundtrip');
test('round-trip 重建仍为 entity', $rt2 instanceof entity, true);
test('round-trip create 态保留', $rt2->create, ['email' => 'rt@b.com', 'password' => 'x']);

test();
