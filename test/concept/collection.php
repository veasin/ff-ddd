<?php
// test/concept/collection.php — 集合视图（纯单元：范围/id/create/findUnique/then→collectionTrigger/fork 隔离，零 DB）
declare(strict_types=1);
include __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../bootstrap.php';
use ff\ddd\ddd;
use ff\ddd\concept\collection;
use ff\ddd\concept\entity;
use ff\ddd\trigger\collection as collectionTrigger;
use function ff\test;

ddd::reset();
ddd::define('corp/user', [
	'source'   => ['table' => 'corp_users', 'primary' => 'id'],
	'defs'     => ['active' => ['status', 1]],
	'relations'=> ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
	'uniques'  => ['id', 'email'],
	'mutators' => ['password' => static function($v){ return is_string($v) ? password_hash($v, PASSWORD_DEFAULT) : $v; }],
]);

$col = ddd::of('corp/user');
test('集合视图类型', $col instanceof collection, true);
test('集合视图 name = 概念名', $col->name, 'corp/user');

// 范围方法兜底
$col->active();
test('范围方法 active 写入 scopes', $col->scopes, [['status', 1, 'eq']]);

// id() => entity 视图（独立 of 起始，仅 id 范围）
$e = ddd::of('corp/user')->id(5);
test('id() 返回 entity 视图', $e instanceof entity, true);
test('id() 范围按 id 收窄', $e->scopes, [['id', 5, 'eq']]);

// create() => entity 视图 + create 态（不进 pending）
$ec = ddd::of('corp/user')->create(['email' => 'a@b.com', 'password' => 'x']);
test('create() 返回 entity 视图', $ec instanceof entity, true);
test('create() 写入 create 态', $ec->create, ['email' => 'a@b.com', 'password' => 'x']);
test('create() 不进 pending', $ec->pending, []);

// findUnique 校验 uniques
$fu = ddd::of('corp/user')->findUnique(['email' => 'a@b.com']);
test('findUnique 收窄为 entity', $fu instanceof entity, true);
test('findUnique 范围命中 email=eq', $fu->scopes, [['email', 'a@b.com', 'eq']]);

// then => collectionTrigger（集合态）
$ct = ddd::of('corp/user')->then;
test('集合视图 then => collectionTrigger', $ct instanceof collectionTrigger, true);

// fork 克隆隔离：集合→单体，原对象后续修改不影响新对象
$base = ddd::of('corp/user');
$base->active();
$ee = $base->id(7);          // fork：clone 自身状态
$base->active();             // 再改原对象
$origScopes = count($base->scopes);
$newScopes  = count($ee->scopes);
test('fork 隔离：新对象范围不受原对象后续修改影响', $newScopes < $origScopes, true);
test('fork 隔离：原对象保留自身修改', $origScopes >= 2, true);
test('fork 返回 entity 视图', $ee instanceof entity, true);

// 未定义范围方法 → 抛异常（契约错误）
test('未定义范围方法抛 BadMethodCallException',
	fn() => ddd::of('corp/user')->nonexistentScope(),
	\BadMethodCallException::class);
test('未定义范围异常消息含「未定义范围」',
	fn() => ddd::of('corp/user')->nonexistentScope(),
	fn($e) => str_contains($e->getMessage(), '未定义范围'));

test();
