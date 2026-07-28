<?php
// test/exceptions.php — 致命化契约回归：原 E_USER_WARNING 现抛内置异常
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fakes.php';
use ff\ddd\ddd;
use ff\ddd\concept\collection;
use ff\ddd\concept\entity;
use function ff\test;
use function ff\ddd\test\install_fake_db;
use function ff\resource\pdo;
use ff\ddd\test\fake_pdo;
use ff\ddd\test\fake_stmt;

ddd::reset();
registerConcepts();
install_fake_db();

// 辅助：断言 $fn 抛 $class 且消息含 $sub
$throws = function(string $label, callable $fn, string $class, string $sub): void{
	test($label, $fn, function($e) use ($class, $sub){
		return $e instanceof $class && str_contains($e->getMessage(), $sub);
	});
};

// —— 未定义概念 / 概念类不存在 / base 未定义 → DomainException ——
ddd::define('bad', 'NonExistentClass');
$throws('概念类不存在抛 DomainException',
	fn() => ddd::of('bad'),
	DomainException::class, "概念类 'NonExistentClass' 不存在");

$throws('未定义概念抛 DomainException（无空 fallback 兜底）',
	fn() => ddd::of('never/defined'),
	DomainException::class, "未定义概念 'never/defined'");

$throws('base 概念未定义抛 DomainException',
	fn() => ddd::define('x', ['base' => 'ghost', 'source' => ['table' => 't']]),
	DomainException::class, "base 概念 'ghost' 未定义");

// —— 未定义范围 / 关系 → BadMethodCallException ——
$throws('集合未定义范围抛 BadMethodCallException',
	fn() => ddd::of('corp/user')->nopeScope(),
	BadMethodCallException::class, "未定义范围 'nopeScope'");

$throws('单体未定义关系抛 BadMethodCallException',
	fn() => ddd::of('corp/user')->id(1)->nopeRel(),
	BadMethodCallException::class, "未定义关系 'nopeRel'");

// —— relation 目标概念未定义 → DomainException（无空 fallback 兜底）——
// 关系导航仅在 entity 视图触发（集合视图 __call 只查 scopes）
$throws('relation 目标概念未定义抛 DomainException',
	fn() => ddd::define('a', ['relations' => ['b' => ['concept' => 'ghost/target', 'via' => ['x' => 'id']]]]) ?? ddd::of('a')->id(1)->b(),
	DomainException::class, "未定义概念 'ghost/target'");

// —— lv1 子类 CONCEPT 指定 base 未定义 → DomainException（无空 fallback 兜底）——
eval('namespace ff\\ddd\\concept; class TmpLv1Base extends \\ff\\ddd\\concept\\collection{ public const array CONCEPT = ["base" => "ghost/base", "source" => ["table" => "t"]]; }');
$throws('lv1 子类 base 未定义抛 DomainException',
	fn() => (new \ff\ddd\concept\TmpLv1Base())->__serialize(),
	DomainException::class, "base 概念 'ghost/base' 未定义");

// —— 关系依赖缺失（上游非 create 态缺 via 源字段）→ DomainException ——
// src 经 id() 转 entity 视图（id 非 via 源），但 via 源字段 'secret' 既不在范围也不在 create → 依赖缺失
$throws('关系依赖缺失抛 DomainException',
	fn() => ddd::define('dep/dst', ['source' => ['table' => 'd']]) ?? ddd::define('dep/src', ['source' => ['table' => 's'], 'relations' => ['dst' => ['concept' => 'dep/dst', 'via' => ['secret' => 'missing']]]]) ?? ddd::of('dep/src')->id(1)->dst(),
	DomainException::class, "缺失（非 create 态无法回填）");

// —— 字段值重复 → DomainException（需假 PDO 让 columnExists 返回 true）——
test('字段值重复抛 DomainException',
	function(){
		$real = new class(new fake_pdo()) extends fake_pdo{
			public function prepare(string $query, array $options = []): \PDOStatement|false{
				if(str_contains($query, 'SELECT COUNT')){
					return new class($query, $this->log) extends fake_stmt{
						public function fetch($mode = null, $cursorOrientation = \PDO::FETCH_ORI_NEXT, $cursorOffset = 0){ return [1]; }
					};
				}
				return parent::prepare($query, $options);
			}
		};
		\ff\container('#resource/pdo:', fn() => $real);
		pdo(null);
		try{
			return ddd::of('corp/user')->create(['email' => 'dupe@x.com', 'password' => 'x'])->then->persist();
		}finally{
			\ff\container('#resource/pdo:', fn() => new fake_pdo());
			pdo(null);
		}
	},
	function($e){ return $e instanceof DomainException && str_contains($e->getMessage(), "值重复（概念 'corp/user'）"); });

// —— 未定义范围确实中断，而非静默返回 $this ——
test('未定义范围中断不返回节点',
	fn() => ddd::of('corp/user')->nopeScope(),
	function($e){ return $e instanceof BadMethodCallException; });

test();
