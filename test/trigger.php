<?php
// test/trigger.php — trigger 抽象基类（纯单元：buildWhere/realField/applyOrder，零 DB）
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
use ff\ddd\ddd;
use ff\ddd\trigger;
use function ff\test;

ddd::reset();
ddd::define('corp/user', [
	'source'   => ['table' => 'corp_users', 'primary' => 'id'],
	'defs'     => ['active' => ['status', 1]],
	'order'    => ['created_at' => 'desc'],
	'uniques'  => ['id', 'email'],
]);

// 通过集合视图取 trigger 测基类（protected 方法经反射调用）
$col = ddd::of('corp/user');
$col->active();
$col->id(9);
$t = $col->then;
test('集合视图 then = trigger 子类', $t instanceof trigger, true);

$ref = new \ReflectionClass($t);

// realField: id => primary
$rf = $ref->getMethod('realField');
test('realField id => primary', $rf->invoke($t, 'id'), 'id');
test('realField 普通字段不变', $rf->invoke($t, 'status'), 'status');

// buildWhere: scopes → sql() where 条件
$bw = $ref->getMethod('buildWhere');
$conditions = $bw->invoke($t);
$query = ['SELECT', 'from' => 'corp_users', 'where' => $conditions];
$sqlStr = \ff\sql($query);
test('buildWhere 拼接 status + id（插入顺序）', $sqlStr, 'SELECT * FROM `corp_users` WHERE `status` = 1 AND `id` = 9');

// applyOrder: concept order → ORDER BY
$ao = $ref->getMethod('applyOrder')->getClosure($t);
$q1 = ['SELECT', 'from' => 'corp_users'];
$ao($q1);
$sql1 = \ff\sql($q1);
test('applyOrder 生成 ORDER BY created_at DESC', $sql1, 'SELECT * FROM `corp_users` ORDER BY `created_at` DESC');

// applyOrder: options sort 覆盖 concept order（ASC）
$q2 = ['SELECT', 'from' => 'corp_users'];
$ao($q2, ['sort' => 'email', 'desc' => 'ASC']);
$sql2 = \ff\sql($q2);
test('applyOrder options sort 覆盖', $sql2, 'SELECT * FROM `corp_users` ORDER BY `email` ASC');

// buildConditions IN 操作符
$c2 = ddd::of('corp/user');
$refC2 = new \ReflectionClass($c2);
$scopesProp = $refC2->getProperty('scopes');
$scopesProp->setAccessible(true);
$scopesProp->setValue($c2, [...$scopesProp->getValue($c2), ['id', [2, 5], 'in']]);
$t2 = $c2->then;
$ref2 = new \ReflectionClass($t2);
$conditions2 = $ref2->getMethod('buildWhere')->invoke($t2);
$q3 = ['SELECT', 'from' => 'corp_users', 'where' => $conditions2];
$sql3 = \ff\sql($q3);
test('buildConditions IN 操作符', str_contains($sql3, 'IN (2, 5)'), true);

test();
