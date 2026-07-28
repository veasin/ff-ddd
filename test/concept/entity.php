<?php
// test/concept/entity.php — 单体视图（纯单元：关系导航/then→entityTrigger/范围转换，零 DB）
declare(strict_types=1);
include __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../bootstrap.php';
use ff\ddd\ddd;
use ff\ddd\concept\entity;
use ff\ddd\concept\collection;
use ff\ddd\trigger\entity as entityTrigger;
use function ff\test;

ddd::reset();
ddd::define('corp', [
	'source'   => ['table' => 'corps', 'primary' => 'id'],
	'relations'=> ['users' => ['concept' => 'corp/user', 'via' => ['corp_id' => 'id']]],
]);
ddd::define('corp/user', [
	'source'   => ['table' => 'corp_users', 'primary' => 'id'],
	'relations'=> ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
	'uniques'  => ['id', 'email'],
]);
ddd::define('corp/user/token', ['source' => ['table' => 'corp_user_tokens', 'primary' => 'id']]);

// 关系导航：corp -> corp/user（via corp_id => id，反转）
$b = ddd::of('corp')->id(5)->users();
test('关系导航返回集合视图', $b instanceof collection, true);
test('关系导航后概念名变为 corp/user', $b->name, 'corp/user');
test('范围按 via 反转转换: corp_id=5', $b->scopes, [['corp_id', 5, 'eq']]);

// 单体关系导航 + 范围转换
$tok = ddd::of('corp/user')->id(1)->tokens();
test('单体关系返回集合视图', $tok instanceof collection, true);
test('单体关系后概念名变为 corp/user/token', $tok->name, 'corp/user/token');

// then => entityTrigger
$et = ddd::of('corp/user')->id(5)->then;
test('单体视图 then => entityTrigger', $et instanceof entityTrigger, true);

// 关系未定义 → 抛异常（契约错误）
test('未定义关系方法抛 BadMethodCallException',
	fn() => ddd::of('corp/user')->id(1)->nonexistentRel(),
	\BadMethodCallException::class);
test('未定义关系异常消息含「未定义关系」',
	fn() => ddd::of('corp/user')->id(1)->nonexistentRel(),
	fn($e) => str_contains($e->getMessage(), '未定义关系'));

test();
