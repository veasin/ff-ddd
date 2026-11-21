<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
use ff\ddd\concept;
use function ff\ddd\ddd;
use function ff\test;

reset_ddd();
ddd('corp/user', [
	'source'    => ['table' => 'corp_users', 'primary' => 'id'],
	'defs'      => ['active' => ['status', 1]],
	'uniques'   => ['id', 'email'],
	'mutators'  => ['password' => static function($v){ return is_string($v) ? password_hash($v, PASSWORD_DEFAULT) : $v; }],
	'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
]);

$col = ddd('corp/user');
test('集合形态实例化为 concept', $col instanceof concept, true);
test('集合形态 name = 概念名', $col->name, 'corp/user');

$col2 = $col->active();
test('范围方法 active 写入 scopes', $col2->state['scopes'], [['status', 1, '=']]);

$e = ddd('corp/user')->id(5);
test('id() 仍返回 concept（形态由提示层区分）', $e instanceof concept, true);
test('id() 范围按 id 收窄', $e->state['scopes'], [['id', 5, '=']]);

$ec = ddd('corp/user')->CREATE(['email' => 'a@b.com', 'password' => 'x']);
test('CREATE() 仍返回 concept', $ec instanceof concept, true);
test('CREATE() 写入 create 态', $ec->state['create'], ['email' => 'a@b.com', 'password' => 'x']);
test('CREATE() 不进 pending', $ec->state['pending'], []);

$fu = ddd('corp/user')->findUnique(['email' => 'a@b.com']);
test('findUnique 收窄为 concept', $fu instanceof concept, true);
test('findUnique 范围命中 email=', $fu->state['scopes'], [['email', 'a@b.com', '=']]);

$base = ddd('corp/user')->active();
$ee = $base->id(7);
$base = $base->active()->active();
$origScopes = count($base->state['scopes']);
$newScopes = count($ee->state['scopes']);
test('fork 隔离：新对象范围不受原对象后续修改影响', $newScopes < $origScopes, true);
test('fork 隔离：原对象保留自身修改', $origScopes >= 2, true);
test('UPDATE() 保持当前形态', $base->UPDATE(['x' => 1]) instanceof concept, true);

test('未定义范围方法抛 BadMethodCallException',
	fn() => ddd('corp/user')->nonexistentScope(),
	\BadMethodCallException::class);
test('未定义范围异常消息含「未定义范围」',
	fn() => ddd('corp/user')->nonexistentScope(),
	fn($e) => str_contains($e->getMessage(), '未定义范围'));

test() |> \ff\cli\report(...);
