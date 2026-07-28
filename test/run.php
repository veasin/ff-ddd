<?php
// test/run.php — 测试聚合入口：为每个按 src 结构拆分的单文件用例分别启动独立子进程运行
// （参考 ff 测试范式：每个用例文件自包含、可独立 `php test/xxx.php`，互不污染全局状态）。
// 汇总各文件输出，任一文件出现失败则整体非零退出。
declare(strict_types=1);

$base = __DIR__;
$files = [
	'concept.php',
	'concept/collection.php',
	'concept/entity.php',
	'trigger.php',
	'trigger/collection.php',
	'trigger/entity.php',
	'ddd.php',
	'exceptions.php',
];

$overall = 0;
foreach($files as $f){
	$path = "$base/$f";
	if(!is_file($path)){ fwrite(STDERR, "缺失测试文件: $f\n"); exit(1); }
	echo str_repeat('=', 60) . "\n";
	echo "▶ php test/$f\n";
	$code = 0;
	$out = [];
	exec(PHP_BINARY . ' ' . escapeshellarg($path) . ' 2>&1', $out, $code);
	$text = implode("\n", $out);
	echo $text . "\n";
	// ff\test 不主动非零退出，依据输出判定失败
	if($code !== 0 || str_contains($text, '●') || str_contains($text, '测试失败')) $overall = 1;
}
echo str_repeat('=', 60) . "\n";
echo $overall === 0 ? "全部文件独立运行通过\n" : "存在失败用例\n";
exit($overall);
