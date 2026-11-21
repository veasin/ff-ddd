<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
use ff\ddd\concept;
use function ff\ddd\ddd;
use function ff\test;

reset_ddd();
registerConcepts();

$b = ddd('corp')->id(5)->users;
test('关系导航返回 concept（形态由提示层区分）', $b instanceof concept, true);
test('关系导航后概念名变为 corp/user', $b->name, 'corp/user');
test('范围按 via 反转转换: corp_id=5', $b->state['scopes'], [['corp_id', 5, '=']]);

$tok = ddd('corp/user')->id(1)->tokens;
test('定位后关系导航返回 concept', $tok instanceof concept, true);
test('关系后概念名变为 corp/user/token', $tok->name, 'corp/user/token');

// 关联创建：上游 create 态缺主键 → via 注入 pending，下游 CREATE 填 $ref
$chain = ddd('corp/user')->CREATE(['email' => 'u@b.com'])->tokens->CREATE(['token' => 't']);
test('关联创建下游 create 注入 $ref', $chain->state['create']['user_id'] ?? null, ['$ref' => 'corp/user.id']);
test('关联创建下游携带 pending', count($chain->state['pending']), 1);

test('未定义关系抛 BadMethodCallException',
	fn() => ddd('corp/user')->id(1)->nonexistentRel,
	\BadMethodCallException::class);
test('未定义关系异常消息含「未定义关系」',
	fn() => ddd('corp/user')->id(1)->nonexistentRel,
	fn($e) => str_contains($e->getMessage(), '关系') || str_contains($e->getMessage(), '方法'));

test() |> \ff\cli\report(...);
