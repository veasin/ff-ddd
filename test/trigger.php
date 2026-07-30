<?php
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

$col = ddd::collection('corp/user');
$col->active();
$cc = conceptOf($col);
$cc->collection['scopes'][] = ['id', 9, 'eq'];
$t = $col->then;
test('集合视图 then = trigger 子类', $t instanceof trigger, true);

$ref = new \ReflectionClass($t);

$rf = $ref->getMethod('realField');
test('realField id => primary', $rf->invoke($t, 'id'), 'id');
test('realField 普通字段不变', $rf->invoke($t, 'status'), 'status');

$bw = $ref->getMethod('buildWhere');
$conditions = $bw->invoke($t);
$query = ['SELECT', 'from' => 'corp_users', 'where' => $conditions];
$sqlStr = \ff\sql($query);
test('buildWhere 拼接 status + id（插入顺序）', $sqlStr, 'SELECT * FROM `corp_users` WHERE `status` = 1 AND `id` = 9');

$ao = $ref->getMethod('applyOrder')->getClosure($t);
$q1 = ['SELECT', 'from' => 'corp_users'];
$ao($q1);
$sql1 = \ff\sql($q1);
test('applyOrder 生成 ORDER BY created_at DESC', $sql1, 'SELECT * FROM `corp_users` ORDER BY `created_at` DESC');

$q2 = ['SELECT', 'from' => 'corp_users'];
$ao($q2, ['sort' => 'email', 'desc' => 'ASC']);
$sql2 = \ff\sql($q2);
test('applyOrder options sort 覆盖', $sql2, 'SELECT * FROM `corp_users` ORDER BY `email` ASC');

$c2 = ddd::collection('corp/user');
$conc2 = conceptOf($c2);
$conc2->collection['scopes'][] = ['id', [2, 5], 'in'];
$t2 = $c2->then;
$ref2 = new \ReflectionClass($t2);
$conditions2 = $ref2->getMethod('buildWhere')->invoke($t2);
$q3 = ['SELECT', 'from' => 'corp_users', 'where' => $conditions2];
$sql3 = \ff\sql($q3);
test('buildConditions IN 操作符', str_contains($sql3, 'IN (2, 5)'), true);

test();
