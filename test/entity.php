<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
use ff\ddd\ddd;
use ff\ddd\entity;
use ff\ddd\collection;
use ff\ddd\trigger\entity as entityTrigger;
use function ff\test;

ddd::reset();
registerConcepts();
// corp / corp/user / corp/user/token 在 registerConcepts 中已定义

$b = ddd::collection('corp')->id(5)->users();
test('关系导航返回集合视图', $b instanceof collection, true);
test('关系导航后概念名变为 corp/user', conceptOf($b)->name, 'corp/user');
test('范围按 via 反转转换: corp_id=5', conceptOf($b)->collection['scopes'], [['corp_id', 5, 'eq']]);

$tok = ddd::collection('corp/user')->id(1)->tokens();
test('单体关系返回集合视图', $tok instanceof collection, true);
test('单体关系后概念名变为 corp/user/token', conceptOf($tok)->name, 'corp/user/token');

$et = ddd::collection('corp/user')->id(5)->then;
test('单体视图 then => entityTrigger', $et instanceof entityTrigger, true);

test('未定义关系方法抛 BadMethodCallException',
	fn() => ddd::collection('corp/user')->id(1)->nonexistentRel(),
	\BadMethodCallException::class);
test('未定义关系异常消息含「未定义关系」',
	fn() => ddd::collection('corp/user')->id(1)->nonexistentRel(),
	fn($e) => str_contains($e->getMessage(), '未定义关系'));

test();
