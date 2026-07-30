<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
use ff\ddd\ddd;
use ff\ddd\collection;
use ff\ddd\entity;
use ff\ddd\trigger\collection as collectionTrigger;
use function ff\test;

ddd::reset();
ddd::define('corp/user', [
	'source'   => ['table' => 'corp_users', 'primary' => 'id'],
	'defs'     => ['active' => ['status', 1]],
	'uniques'  => ['id', 'email'],
	'mutators' => ['password' => static function($v){ return is_string($v) ? password_hash($v, PASSWORD_DEFAULT) : $v; }],
], [
	'relations'=> ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
]);

$col = ddd::collection('corp/user');
test('集合视图类型', $col instanceof collection, true);
test('集合视图 name = 概念名', conceptOf($col)->name, 'corp/user');

$col->active();
test('范围方法 active 写入 scopes', conceptOf($col)->collection['scopes'], [['status', 1, 'eq']]);

$e = ddd::collection('corp/user')->id(5);
test('id() 返回 entity 视图', $e instanceof entity, true);
test('id() 范围按 id 收窄', conceptOf($e)->entity['scopes'], [['id', 5, 'eq']]);

$ec = ddd::collection('corp/user')->create(['email' => 'a@b.com', 'password' => 'x']);
test('create() 返回 entity 视图', $ec instanceof entity, true);
test('create() 写入 create 态', conceptOf($ec)->entity['create'], ['email' => 'a@b.com', 'password' => 'x']);
test('create() 不进 pending', conceptOf($ec)->entity['pending'], []);

$fu = ddd::collection('corp/user')->findUnique(['email' => 'a@b.com']);
test('findUnique 收窄为 entity', $fu instanceof entity, true);
test('findUnique 范围命中 email=eq', conceptOf($fu)->entity['scopes'], [['email', 'a@b.com', 'eq']]);

$ct = ddd::collection('corp/user')->then;
test('集合视图 then => collectionTrigger', $ct instanceof collectionTrigger, true);

$base = ddd::collection('corp/user');
$base->active();
$ee = $base->id(7);
$base->active();
$base->active();
$origScopes = count(conceptOf($base)->collection['scopes']);
$newScopes  = count(conceptOf($ee)->entity['scopes']);
test('fork 隔离：新对象范围不受原对象后续修改影响', $newScopes < $origScopes, true);
test('fork 隔离：原对象保留自身修改', $origScopes >= 2, true);
test('fork 返回 entity 视图', $ee instanceof entity, true);

test('未定义范围方法抛 BadMethodCallException',
	fn() => ddd::collection('corp/user')->nonexistentScope(),
	\BadMethodCallException::class);
test('未定义范围异常消息含「未定义范围」',
	fn() => ddd::collection('corp/user')->nonexistentScope(),
	fn($e) => str_contains($e->getMessage(), '未定义范围'));

test();
