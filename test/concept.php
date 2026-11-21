<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
use ff\ddd\concept;
use function ff\ddd\ddd;
use function ff\container;
use function ff\test;

reset_ddd();
ddd('corp/user', [
	'source'    => ['table' => 'corp_users', 'primary' => 'id'],
	'defs'      => ['active' => ['status', 1]],
	'uniques'   => ['id', 'email'],
	'mutators'  => ['password' => static function($v){ return is_string($v) ? password_hash($v, PASSWORD_DEFAULT) : $v; }],
	'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
]);

$c = ddd('corp/user');
test('concept 构造展开 source', $c->state['source']['table'], 'corp_users');
test('concept 构造展开 defs', $c->state['defs']['active'] ?? null, ['status', 1]);

$c->state['scopes'][] = ['id', 5, '='];
test('直接追加 scopes 数', count($c->state['scopes']), 1);
test('直接追加 scopes 形状', $c->state['scopes'][0], ['id', 5, '=']);

$c2 = $c->UPDATE(['nick' => 'x'])->UPDATE(['age' => 30]);
test('UPDATE 多次合并', $c2->state['update'], ['nick' => 'x', 'age' => 30]);

$e = $c->CREATE(['email' => 'a@b.com', 'password' => 'x']);
test('CREATE() 写入 create 态', $e->state['create'], ['email' => 'a@b.com', 'password' => 'x']);
test('CREATE() 不修改原节点', $c->state['create'] ?? null, null);

$orig = ddd('corp/user');
$orig->state['scopes'] = [['status', 1, '=']];
$orig->state['create'] = ['email' => 'c@b.com'];
$clone = new concept(null, ['scopes' => [['status', 1, '=']], 'create' => ['email' => 'c@b.com']]);
$clone->state['scopes'][] = ['status', 0, '='];
test('clone 隔离：原对象 create 态不受克隆修改影响', $orig->state['create'], ['email' => 'c@b.com']);
test('clone 隔离：克隆拥有独立范围', count($clone->state['scopes']), 2);

test('state 含 source', $orig->state['source']['table'], 'corp_users');
test('state 含 create', $orig->state['create'], ['email' => 'c@b.com']);
test('state 无 concept 过程结构', array_key_exists('concept', $orig->state), false);

test('CONCEPT 常量默认空', concept::CONCEPT, []);

$def = container('^#ddd.corp/user');
ddd('test/concept', $def);
test('定义后实例化为 concept', ddd('test/concept') instanceof concept, true);

$rt1 = ddd('corp/user')->CREATE(['email' => 'rt@b.com', 'password' => 'x']);
ddd('test/roundtrip', $rt1->state);
$rt2 = ddd('test/roundtrip');
test('round-trip 重建 create 态保留', $rt2->state['create'], ['email' => 'rt@b.com', 'password' => 'x']);

ddd('src/raw', [
	'source' => ['table' => 'raw_posts p', 'time' => 'us', 'primary' => 'pid'],
]);
$rs = ddd('src/raw')->source();
test('source table 原样透传', $rs['table'], 'raw_posts p');
test('source TIME 原样透传', $rs['TIME'], 'us');
test('source 不再产出 from', array_key_exists('from', $rs), false);
test('source 不再产出 qualify', array_key_exists('qualify', $rs), false);
test('source MAP 主键推导', $rs['MAP']['#'], 'pid');

reset_ddd();
ddd('v/user', ['source' => ['table' => 'v_users', 'primary' => 'id', '@' => ['-' => true]]]);
ddd('v/post', [
	'source'    => ['table' => 'v_posts', 'primary' => 'id', 'views' => ['list' => ['author' => ['fields' => ['name']]]]],
	'relations' => ['author' => ['concept' => 'v/user', 'via' => ['user_id' => 'id']]],
]);
$vs = ddd('v/post')->source('list');
test('视图主表 fields 用 []', $vs['fields'], []);
test('视图 join 带 fields', $vs['join'][0]['fields'], ['name' => 'name']);
test('视图 ON 用符号操作符', $vs['join'][0]['on'][0][0], '=');
test('视图 ON 左值限定 join 表', $vs['join'][0]['on'][0][1], 'author.user_id');
test('视图 ON 右值用主表列', $vs['join'][0]['on'][0][2], 'id');

test() |> \ff\cli\report(...);
