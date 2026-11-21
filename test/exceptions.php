<?php
declare(strict_types=1);
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/fakes.php';
use ff\ddd\db;
use function ff\ddd\ddd;
use function ff\ddd\test\install_fake_db;
use function ff\test;

reset_ddd();
registerConcepts();
install_fake_db();

$throws = function(string $label, callable $fn, string $class, string $sub): void{
	test($label, $fn, function($e) use ($class, $sub){
		return $e instanceof $class && str_contains($e->getMessage(), $sub);
	});
};

$throws('概念类不存在抛 DomainException',
	fn() => ddd('bad', 'NonExistentClass') ?? ddd('bad'),
	DomainException::class, "概念类 'NonExistentClass' 不存在");

$throws('未定义概念抛 DomainException（无空 fallback 兜底）',
	fn() => ddd('never/defined'),
	DomainException::class, "未定义概念 'never/defined'");

$throws('base 概念未定义抛 DomainException',
	fn() => ddd('x', ['base' => 'ghost', 'source' => ['table' => 't']]),
	DomainException::class, "base 概念 'ghost' 未定义");

$throws('未定义范围抛 BadMethodCallException',
	fn() => ddd('corp/user')->nopeScope(),
	BadMethodCallException::class, "未定义范围 'nopeScope'");

$throws('findUnique 非唯一键抛 InvalidArgumentException',
	fn() => ddd('corp/user')->findUnique(['nick' => 'x']),
	InvalidArgumentException::class, "字段 'nick' 不在 uniques 中");

$throws('relation 目标概念未定义抛 DomainException',
	fn() => ddd('a', [
		'source'    => ['table' => 'a'],
		'relations' => ['b' => ['concept' => 'ghost/target', 'via' => ['x' => 'id']]],
	]) ?? ddd('a')->id(1)->b,
	DomainException::class, "未定义概念 'ghost/target'");

$throws('关系依赖缺失抛 DomainException',
	fn() => ddd('dep/dst', ['source' => ['table' => 'd']])
		?? ddd('dep/src', [
			'source'    => ['table' => 's'],
			'relations' => ['dst' => ['concept' => 'dep/dst', 'via' => ['secret' => 'missing']]],
		])
		?? ddd('dep/src')->id(1)->dst,
	DomainException::class, "缺失（非 create 态无法回填）");

$throws('delete 未启用软删除抛 DomainException',
	fn() => db::delete(ddd('corp/user')->id(1)),
	DomainException::class, '未启用软删除');

test('未定义范围中断不返回节点',
	fn() => ddd('corp/user')->nopeScope(),
	fn($e) => $e instanceof BadMethodCallException);

test() |> \ff\cli\report(...);
