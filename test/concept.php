<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
use ff\ddd\concept;
use ff\ddd\collection;
use ff\ddd\entity;
use ff\ddd\ddd;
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

$c = ddd::collection('corp/user');
$cc = conceptOf($c);
test('concept 构造展开 source', $cc->collection['source']['table'], 'corp_users');
test('concept 构造展开 defs', $cc->collection['defs']['active'] ?? null, ['status', 1]);

$cc->collection['scopes'][] = ['id', 5, '='];
test('直接追加 scopes 数', count($cc->collection['scopes']), 1);
test('直接追加 scopes 形状', $cc->collection['scopes'][0], ['id', 5, '=']);

$c2 = $c->update(['nick' => 'x'])->update(['age' => 30]);
test('update 多次合并', $c2->concept->collection['update'], ['nick' => 'x', 'age' => 30]);

$e = $c->create(['email' => 'a@b.com', 'password' => 'x']);
$ec = conceptOf($e);
test('create() 写入 create 态', $ec->entity['create'], ['email' => 'a@b.com', 'password' => 'x']);
test('create() 不修改原集合', $cc->collection['create'] ?? null, null);

$orig = ddd::collection('corp/user');
$oc = conceptOf($orig);
$oc->collection['scopes'] = [['status', 1, '=']];
$oc->collection['create'] = ['email' => 'c@b.com'];
$clone = new collection(null, ['scopes' => [['status', 1, '=']], 'create' => ['email' => 'c@b.com']]);
$cloneC = conceptOf($clone);
$cloneC->collection['scopes'][] = ['status', 0, '='];
test('clone 隔离：原对象 create 态不受克隆修改影响', $oc->collection['create'], ['email' => 'c@b.com']);
test('clone 隔离：克隆拥有独立范围', count($cloneC->collection['scopes']), 2);

$arr = array_merge($oc->collection ?? [], $oc->entity ?? []);
test('__serialize 含 source', $arr['source']['table'], 'corp_users');
test('__serialize 含 create', $arr['create'], ['email' => 'c@b.com']);
test('__serialize 无 concept 过程结构', array_key_exists('concept', $arr), false);

test('CONCEPT 常量默认空', concept::CONCEPT, []);

ddd::define('test/collection', ddd::registry('corp/user')[0], ddd::registry('corp/user')[1]);
test('空集合数组 => collection', ddd::collection('test/collection') instanceof collection, true);

$rt1 = ddd::collection('corp/user')->create(['email' => 'rt@b.com', 'password' => 'x']);
$rtArr = array_merge(conceptOf($rt1)->collection ?? [], conceptOf($rt1)->entity ?? []);
ddd::define('test/roundtrip', $rtArr['source'] ?? [], array_filter($rtArr, fn($k) => $k !== 'source', ARRAY_FILTER_USE_KEY));
$rt2 = ddd::entity('test/roundtrip', $rtArr);
test('round-trip 重建 create 态保留', conceptOf($rt2)->entity['create'], ['email' => 'rt@b.com', 'password' => 'x']);

// source 产物：from / time 原样透传，不再产出 table / qualify
ddd::define('src/raw', [
	'source' => ['table' => 'raw_posts p', 'time' => 'us', 'primary' => 'pid'],
]);
$rs = conceptOf(ddd::collection('src/raw'))->source();
test('source from 原样透传', $rs['from'], 'raw_posts p');
test('source TIME 原样透传', $rs['TIME'], 'us');
test('source 不再产出 table', array_key_exists('table', $rs), false);
test('source 不再产出 qualify', array_key_exists('qualify', $rs), false);
test('source MAP 主键推导', $rs['MAP']['#'], 'pid');

// 视图产物：直接符合 sql() 参数格式
ddd::reset();
ddd::define('v/user', ['source' => ['table' => 'v_users', 'primary' => 'id', '@' => ['-' => true]]], null);
ddd::define('v/post', [
	'source' => ['table' => 'v_posts', 'primary' => 'id', 'views' => [
		'list' => ['author' => ['fields' => ['name']]],
	]],
], ['relations' => ['author' => ['concept' => 'v/user', 'via' => ['user_id' => 'id']]]]);
$vs = conceptOf(ddd::collection('v/post'))->source('list');
test('视图主表 fields 用 []', $vs['fields'], []);
test('视图 join 带 fields', $vs['join'][0]['fields'], ['name' => 'name']);
test('视图 ON 用符号操作符', $vs['join'][0]['on'][0][0], '=');
test('视图 ON 左值限定 join 表', $vs['join'][0]['on'][0][1], 'author.user_id');
test('视图 ON 右值用主表列', $vs['join'][0]['on'][0][2], 'id');

test() |> \ff\cli\report(...);
