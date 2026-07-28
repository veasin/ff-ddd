<?php
// test/trigger.php — trigger 抽象基类（纯单元：buildConditions/realField/applyOrder，零 DB）
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
use ff\ddd\ddd;
use ff\ddd\trigger;
use ff\helpers\sql;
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

// buildConditions: scopes → ff-sql 条件 → 生成 SQL
$table = sql::table('corp_users', 'id');
$bc = $ref->getMethod('buildConditions');
$conditions = $bc->invoke($t, $table);
$query = sql::table('corp_users', 'id')->select()->where(...$conditions);
$sqlStr = (string)$query;
test('buildConditions 生成 WHERE status = ? AND id = ?', str_contains($sqlStr, 'WHERE `status` = ? AND `id` = ?'), true);
test('buildConditions 参数顺序', $query->params, [1, 9]);

// applyOrder: concept order → ORDER BY
$ao = $ref->getMethod('applyOrder');
$q1 = sql::table('corp_users', 'id')->select();
$ao->invoke($t, $q1);
$sql1 = (string)$q1;
test('applyOrder 生成 ORDER BY created_at DESC', str_contains($sql1, 'ORDER BY `created_at` DESC'), true);

// applyOrder: options sort 覆盖 concept order（ASC 为默认方向，builder 不显式输出）
$q2 = sql::table('corp_users', 'id')->select();
$ao->invoke($t, $q2, ['sort' => 'email', 'desc' => 'ASC']);
$sql2 = (string)$q2;
test('applyOrder options sort 覆盖', str_contains($sql2, 'ORDER BY `email`'), true);

// buildConditions IN 操作符
$c2 = ddd::of('corp/user');
$refC2 = new \ReflectionClass($c2);
$scopesProp = $refC2->getProperty('scopes');
$scopesProp->setAccessible(true);
$scopesProp->setValue($c2, [...$scopesProp->getValue($c2), ['id', [2, 5], 'in']]);
$t2 = $c2->then;
$ref2 = new \ReflectionClass($t2);
$table2 = sql::table('corp_users', 'id');
$conditions2 = $ref2->getMethod('buildConditions')->invoke($t2, $table2);
$q3 = sql::table('corp_users', 'id')->select()->where(...$conditions2);
$sql3 = (string)$q3;
test('buildConditions IN 操作符', str_contains($sql3, 'IN ('), true);
test('buildConditions IN 参数', $q3->params, [2, 5]);

test();
