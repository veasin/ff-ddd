<?php
// test/trigger/entity.php — entityTrigger（执行层：用假 PDO 捕获发出的 SQL/参数，零真实库）
declare(strict_types=1);
include __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/../fakes.php';
use ff\ddd\ddd;
use ff\ddd\concept\entity;
use ff\ddd\trigger\entity as entityTrigger;
use function ff\ddd\test\install_fake_db;
use function ff\test;

$fake = install_fake_db();
ddd::reset();
registerConcepts();

$find = function(string $prefix) use($fake): ?array{
	foreach($fake->log as $e) if(str_starts_with($e['sql'], $prefix)) return $e;
	return null;
};

// get 未命中
$fake->log = [];
$r = ddd::of('corp/user')->id(5)->then->get();
test('entityTrigger get 未命中 = null', $r, null);
$g = $find('SELECT * FROM corp_users');
test('get 发出 SELECT ... WHERE id = ?', $g !== null && str_contains($g['sql'], 'WHERE id = ?'), true);
test('get 绑定 id=5', $g !== null && in_array(5, $g['params'], true), true);

// persist create：断言 INSERT + 参数含 email、password（hash 后串）
$fake->log = [];
$uid = ddd::of('corp/user')->create(['email' => 'e@b.com', 'password' => 'secret'])->then->persist();
test('entityTrigger persist 返回 id（假自增）', is_int($uid), true);
$ins = $find('INSERT INTO corp_users');
test('create 发出 INSERT', $ins !== null, true);
test('create INSERT 携带 email=e@b.com', $ins !== null && in_array('e@b.com', $ins['params'], true), true);
test('create INSERT password 已 hash（非原串）', $ins !== null && !in_array('secret', $ins['params'], true), true);

// exists / count：走 WHERE id = ? 的 COUNT 路径（返回值由假 PDO 不回填，仅验证 SQL）
$fake->log = [];
ddd::of('corp/user')->id($uid)->then->exists();
$e = $find('SELECT COUNT(*)');
test('exists 发出 COUNT(*) WHERE id = ?', $e !== null && str_contains($e['sql'], 'WHERE id = ?'), true);
test('exists 绑定 id', $e !== null && in_array($uid, $e['params'], true), true);

// update（单体）：断言 UPDATE ... SET nick_name=? WHERE id=?
$fake->log = [];
ddd::of('corp/user')->id($uid)->update(['nick_name' => '新名'])->then->persist();
$upd = $find('UPDATE corp_users SET');
test('单体 update 发出 UPDATE', $upd !== null, true);
test('单体 update SET nick_name=?', $upd !== null && str_contains($upd['sql'], 'nick_name = ?'), true);
test('单体 update WHERE id=?', $upd !== null && str_contains($upd['sql'], 'WHERE id = ?'), true);
test('单体 update 参数含 新名 与 uid', $upd !== null && in_array('新名', $upd['params'], true) && in_array($uid, $upd['params'], true), true);

// delete：断言 DELETE ... WHERE id = ?
$fake->log = [];
ddd::of('corp/user')->id($uid)->then->delete();
$del = $find('DELETE FROM corp_users');
test('delete 发出 DELETE WHERE id = ?', $del !== null && str_contains($del['sql'], 'WHERE id = ?'), true);

// persist 有 pending 走依赖链（实体关系内建 pending）：断言 token INSERT 回填 user_id
$fake->log = [];
$u2 = ddd::of('corp/user')->create(['email' => 'e2@b.com', 'password' => 'x'])->then->persist();
$tokId = ddd::of('corp/user')->id($u2)->tokens()->create(['token' => 't2', 'client' => 'web'])->then->persist();
test('实体关系内 pending 持久化返回 token id', is_int($tokId), true);
$tokIns = $find('INSERT INTO corp_user_tokens');
test('pending 回填 user_id 进 token INSERT', $tokIns !== null && in_array($u2, $tokIns['params'], true), true);

test();
