<?php
// test/trigger.php — trigger 抽象基类（纯单元：buildWhere/realField/orderSql/idField，零 DB）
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
$m = $ref->getMethod('buildWhere');
[$where, $params] = $m->invoke($t);
test('buildWhere 拼接 status + id（插入顺序）', $where, 'status = ? AND id = ?');
test('buildWhere 参数顺序', $params, [1, 9]);

// realField: id => primary
$rf = $ref->getMethod('realField');
test('realField id => primary', $rf->invoke($t, 'id'), 'id');
test('realField 普通字段不变', $rf->invoke($t, 'status'), 'status');

// orderSql
$os = $ref->getMethod('orderSql');
test('orderSql 生效', $os->invoke($t), ' ORDER BY created_at DESC');

// IN / 范围操作符
$c2 = ddd::of('corp/user');
$refC2 = new \ReflectionClass($c2);
$scopesProp = $refC2->getProperty('scopes');
$scopesProp->setAccessible(true);
$scopesProp->setValue($c2, [...$scopesProp->getValue($c2), ['id', [2, 5], 'in']]);
$t2 = $c2->then;
$ref2 = new \ReflectionClass($t2);
$bw = $ref2->getMethod('buildWhere');
[$w2, $p2] = $bw->invoke($t2);
test('buildWhere IN 操作符', $w2, 'id IN (?,?)');
test('buildWhere IN 参数', $p2, [2, 5]);

test();
