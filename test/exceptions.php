<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fakes.php';
use ff\ddd\ddd;
use ff\ddd\collection;
use ff\ddd\entity;
use ff\ddd\concept;
use function ff\test;
use function ff\ddd\test\install_fake_db;
use function ff\resource\pdo;
use ff\ddd\test\fake_pdo;
use ff\ddd\test\fake_stmt;

ddd::reset();
registerConcepts();
install_fake_db();

$throws = function(string $label, callable $fn, string $class, string $sub): void{
	test($label, $fn, function($e) use ($class, $sub){
		return $e instanceof $class && str_contains($e->getMessage(), $sub);
	});
};

ddd::define('bad', 'NonExistentClass');
$throws('概念类不存在抛 DomainException',
	fn() => ddd::collection('bad'),
	DomainException::class, "集合类 'NonExistentClass' 不存在");

$throws('未定义概念抛 DomainException（无空 fallback 兜底）',
	fn() => ddd::collection('never/defined'),
	DomainException::class, "未定义概念 'never/defined'");

$throws('base 概念未定义抛 DomainException',
	fn() => ddd::define('x', ['base' => 'ghost', 'source' => ['table' => 't']]),
	DomainException::class, "base 概念 'ghost' 未定义");

$throws('集合未定义范围抛 BadMethodCallException',
	fn() => ddd::collection('corp/user')->nopeScope(),
	BadMethodCallException::class, "未定义范围 'nopeScope'");

$throws('单体未定义关系抛 BadMethodCallException',
	fn() => ddd::collection('corp/user')->id(1)->nopeRel(),
	BadMethodCallException::class, "未定义关系 'nopeRel'");

$throws('relation 目标概念未定义抛 DomainException',
	fn() => ddd::define('a', [], ['relations' => ['b' => ['concept' => 'ghost/target', 'via' => ['x' => 'id']]]]) ?? ddd::collection('a')->id(1)->b(),
	DomainException::class, "未定义概念 'ghost/target'");

$throws('关系依赖缺失抛 DomainException',
	fn() => ddd::define('dep/dst', ['source' => ['table' => 'd']]) ?? ddd::define('dep/src', ['source' => ['table' => 's']], ['relations' => ['dst' => ['concept' => 'dep/dst', 'via' => ['secret' => 'missing']]]]) ?? ddd::collection('dep/src')->id(1)->dst(),
	DomainException::class, "缺失（非 create 态无法回填）");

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
			return ddd::collection('corp/user')->create(['email' => 'dupe@x.com', 'password' => 'x'])->then->persist();
		}finally{
			\ff\container('#resource/pdo:', fn() => new fake_pdo());
			pdo(null);
		}
	},
	function($e){ return $e instanceof DomainException && str_contains($e->getMessage(), "值重复（概念 'corp/user'）"); });

test('未定义范围中断不返回节点',
	fn() => ddd::collection('corp/user')->nopeScope(),
	function($e){ return $e instanceof BadMethodCallException; });

test();
