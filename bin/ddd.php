#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * IDE Helper Generator for ff-ddd 0.4.0
 * 扫描 PHP 文件中的 ddd(name, config) 定义调用（跳过 ddd(name) / ddd(name, null) / ddd(null, cfg)），生成：
 *   .phpstorm.meta.php  — 两组 expectedArguments（形态集合）+ 集合桩 override
 *   _ddd.php            — collection / entity 两套 IDE 桩类（与运行时单类解耦）
 * Usage:
 *   php bin/ddd.php                  # 一次性生成
 *   php bin/ddd.php --watch          # 监控文件变动自动重生成
 */
if(!function_exists('ff\ddd\ddd')){
	// 未引入框架时尝试加载
	$autoloadCandidates = [
		getcwd() . '/vendor/autoload.php',
		__DIR__ . '/../vendor/autoload.php',
		__DIR__ . '/../../../autoload.php',
	];
	foreach($autoloadCandidates as $f){
		if(file_exists($f)){
			require $f;
			break;
		}
	}
}
// 仅当作为入口脚本执行时运行
$isEntry = (PHP_SAPI === 'cli') && (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__);
if(!$isEntry) return;
$cwd = getcwd();
$watch = in_array('--watch', $argv ?? [], true);
$gen = new IdeGen();
exit($gen->run($cwd, $watch));
class IdeGen{
	/** @var array<string, array> conceptName => info */
	private array $concepts = [];
	public function run(string $dir, bool $watch): int{
		echo $watch ? "监控模式：扫描 $dir ...\n" : "扫描 $dir ...\n";
		$this->scanDir($dir);
		$this->generateAll($dir);
		if($watch){
			$this->watchLoop($dir);
		}
		return 0;
	}
	// ─── 扫描 ─────────────────────────────────────────────
	private function scanDir(string $dir): void{
		$this->concepts = [];
		$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
		foreach($rii as $file){
			if($file->getExtension() !== 'php') continue;
			$path = str_replace('\\', '/', $file->getRealPath());
			if(str_contains($path, '/vendor/')) continue;
			$this->scanFile($path);
		}
		$this->resolveBaseInheritance();
		ksort($this->concepts);
	}
	private function scanFile(string $path): void{
		$code = file_get_contents($path);
		$tokens = @token_get_all($code);
		if(!$tokens) return;
		$cnt = count($tokens);
		for($i = 0; $i < $cnt; $i++){
			// 识别 ddd(...) 函数调用：T_STRING 'ddd' 或限定名 ff\ddd\ddd
			if(is_array($tokens[$i]) && $tokens[$i][0] === T_STRING
				&& strtolower($tokens[$i][1]) === 'ddd'){
				// 裸函数名
			}
			elseif(is_array($tokens[$i])
				&& in_array($tokens[$i][0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
				&& preg_match('/(?:^|\\\\)ddd$/i', $tokens[$i][1])){
				// 限定名调用
			}
			else continue;
			// 排除成员调用 / 静态调用 / 函数声明
			$p = $i - 1;
			while($p >= 0 && is_array($tokens[$p]) && $tokens[$p][0] === T_WHITESPACE) $p--;
			if($p >= 0 && is_array($tokens[$p])
				&& in_array($tokens[$p][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) continue;
			$j = $i + 1;
			while($j < $cnt && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
			if($j >= $cnt || $tokens[$j] !== '(') continue;
			$args = $this->extractArgs($tokens, $j);
			// 四态：单参实例化、name+null 删除、null+cfg 默认源均跳过
			if(count($args) < 2) continue;
			$name = $this->parseStringLiteral($args[0]);
			if($name === null || $name === '') continue;
			if(trim($args[1]) === 'null') continue;
			$cfg = $this->parseConfigOrClass($args[1]);
			if($cfg === null) continue;
			$info = [
				'name' => $name,
				'defs' => [],
				'relations' => [],
				'base' => null,
				'concept_class' => null,
				'methods' => [],
				'source_file' => $path,
			];
			if(is_string($cfg)){
				$info['concept_class'] = $cfg;
			}
			else{
				if(isset($cfg['defs']) && is_array($cfg['defs'])) $info['defs'] = array_keys($cfg['defs']);
				if(isset($cfg['relations']) && is_array($cfg['relations'])){
					foreach($cfg['relations'] as $rn => $rc){
						if(is_array($rc) && isset($rc['concept'])) $info['relations'][$rn] = $rc['concept'];
						elseif(is_string($rc)) $info['relations'][$rn] = $rc;
					}
				}
				if(isset($cfg['base']) && is_string($cfg['base'])) $info['base'] = $cfg['base'];
			}
			// 同一概念可能在不同文件重复定义，取并集以保留完整提示
			if(isset($this->concepts[$name])){
				$prev = &$this->concepts[$name];
				$prev['defs'] = array_values(array_unique(array_merge($prev['defs'], $info['defs'])));
				$prev['relations'] = array_merge($prev['relations'], $info['relations']);
				$prev['base'] ??= $info['base'];
				$prev['concept_class'] ??= $info['concept_class'];
				unset($prev);
			}
			else $this->concepts[$name] = $info;
		}
		// lv1 类：反射 CONCEPT + 自定义方法
		foreach($this->concepts as &$c){
			if($c['concept_class'] === null) continue;
			$class = $c['concept_class'];
			$this->tryLoadClass($class, $c['source_file'] ?? null);
			$cfg = $this->reflectConcept($class);
			if($cfg !== null){
				if(isset($cfg['defs']) && is_array($cfg['defs'])) $c['defs'] = array_values(array_unique(array_merge($c['defs'], array_keys($cfg['defs']))));
				if(isset($cfg['relations']) && is_array($cfg['relations'])){
					foreach($cfg['relations'] as $rn => $rc){
						$c['relations'][$rn] = is_array($rc) ? ($rc['concept'] ?? '') : $rc;
					}
					$c['relations'] = array_filter($c['relations']);
				}
				$c['base'] ??= is_string($cfg['base'] ?? null) ? $cfg['base'] : null;
			}
			$c['methods'] = array_values(array_unique(array_merge($c['methods'], $this->detectCustomMethods($class))));
		}
		unset($c);
	}
	private function extractArgs(array $tokens, int $pos): array{
		$args = [];
		$depth = 0;
		$brackDepth = 0;
		$current = '';
		$start = $pos + 1;
		for($i = $start, $cnt = count($tokens); $i < $cnt; $i++){
			$t = $tokens[$i];
			if($t === '('){
				$depth++;
				$current .= '(';
			}
			elseif($t === ')'){
				if($depth <= 0){ // 函数结束
					$trimmed = trim($current);
					if($trimmed !== '') $args[] = $trimmed;
					return $args;
				}
				$depth--;
				$current .= ')';
			}
			elseif($t === '['){
				$brackDepth++;
				$current .= '[';
			}
			elseif($t === ']'){
				$brackDepth--;
				$current .= ']';
			}
			elseif($t === ',' && $depth === 0 && $brackDepth === 0){
				$args[] = trim($current);
				$current = '';
			}
			else{
				$current .= is_array($t) ? $t[1] : $t;
			}
		}
		return $args;
	}
	private function parseStringLiteral(string $str): ?string{
		$str = trim($str);
		if($str === '' || $str === 'null') return null;
		if((str_starts_with($str, "'") && str_ends_with($str, "'"))
			|| (str_starts_with($str, '"') && str_ends_with($str, '"'))){
			return substr($str, 1, -1);
		}
		if(str_ends_with($str, '::class')){
			return substr($str, 0, -7);
		}
		return null;
	}
	/** 解析配置参数：null → null（删除态），[] → []（空定义），数组 → array，类引用 → string */
	private function parseConfigOrClass(string $arg): array|string|null{
		$arg = trim($arg);
		if($arg === '' || $arg === 'null') return null;
		if($arg === '[]') return [];
		if(str_ends_with($arg, '::class')){
			return $this->parseStringLiteral($arg);
		}
		if(str_starts_with($arg, '[')){
			return $this->parsePhpArray($arg);
		}
		// 纯字符串（可能为类名，如 'NonExistentClass' 或 'App\SomeCol'）
		$literal = $this->parseStringLiteral($arg);
		if($literal !== null && $literal !== ''){
			return $literal;
		}
		return null;
	}
	/** 解析 PHP 数组字面量（仅标量键值 + 嵌套数组） */
	private function parsePhpArray(string $source): array{
		$src = '<?php ' . $source . ';';
		$tokens = @token_get_all($src);
		if(!$tokens) return [];
		$result = [];
		$i = 1;
		$this->parseArrayPairs($tokens, $i, $result);
		return $result;
	}
	private function parseArrayPairs(array $tokens, int &$i, array &$result): void{
		$cnt = count($tokens);
		while($i < $cnt){
			$t = $tokens[$i];
			if(is_array($t) && $t[0] === T_WHITESPACE){
				$i++;
				continue;
			}
			if($t === ',' || $t === '['){
				$i++;
				continue;
			}
			if($t === ']' || $t === ';'){
				$i++;
				return;
			}
			// 尝试解析 key
			$key = null;
			if(is_array($t)
				&& ($t[0] === T_CONSTANT_ENCAPSED_STRING
					|| $t[0] === T_LNUMBER
					|| $t[0] === T_DNUMBER)){
				$key = $this->tokenLiteral($t);
				$i++;
			}
			elseif(is_array($t) && $t[0] === T_STRING){
				// null, true, false, 或常量
				$key = $t[1];
				$i++;
			}
			// 跳过 =>
			while($i < $cnt && is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) $i++;
			if($i < $cnt && is_array($tokens[$i]) && $tokens[$i][0] === T_DOUBLE_ARROW){
				$i++;
			}
			elseif($key !== null){
				// 无 =>，当作 list 元素
				$result[] = $key;
				continue;
			}
			while($i < $cnt && is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) $i++;
			// 解析 value
			$val = $this->parseValue($tokens, $i);
			if($key !== null){
				$result[$key] = $val;
			}
			elseif($val !== null){
				$result[] = $val;
			}
		}
	}
	private function parseValue(array $tokens, int &$i): mixed{
		while($i < count($tokens) && is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) $i++;
		if($i >= count($tokens)) return null;
		$t = $tokens[$i];
		if($t === '['){
			$i++;
			$arr = [];
			$this->parseArrayPairs($tokens, $i, $arr);
			return $arr;
		}
		if($t === '('){
			$this->skipParenBlock($tokens, $i);
			return null;
		}
		if($t === '{'){
			$this->skipBraceBlock($tokens, $i);
			return null;
		}
		// 跳过闭包 / 函数定义
		if(is_array($t) && ($t[0] === T_FUNCTION || $t[0] === T_STATIC)){
			$i++;
			if($t[0] === T_STATIC){
				while($i < count($tokens) && is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) $i++;
				if($i < count($tokens) && is_array($tokens[$i]) && $tokens[$i][0] === T_FUNCTION) $i++;
			}
			// 跳过参数列表
			while($i < count($tokens) && is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) $i++;
			if($i < count($tokens) && $tokens[$i] === '(') $this->skipParenBlock($tokens, $i);
			// 跳过函数体
			while($i < count($tokens) && is_array($tokens[$i]) && $tokens[$i][0] === T_WHITESPACE) $i++;
			if($i < count($tokens) && $tokens[$i] === '{') $this->skipBraceBlock($tokens, $i);
			// 跳过可能的分号（declare 等）
			return null;
		}
		if(is_array($t)){
			$v = $this->tokenLiteral($t);
			$i++;
			return $v;
		}
		$i++;
		return null;
	}
	private function skipParenBlock(array $tokens, int &$i): void{
		$depth = 0;
		$i++;
		while($i < count($tokens)){
			if($tokens[$i] === '(') $depth++;
			elseif($tokens[$i] === ')'){
				if($depth === 0){
					$i++;
					return;
				}
				$depth--;
			}
			elseif(is_array($tokens[$i]) && ($tokens[$i][0] === T_STATIC || $tokens[$i][0] === T_FUNCTION)){
				// 嵌套的闭包
				$this->parseValue($tokens, $i);
				continue;
			}
			$i++;
		}
	}
	private function skipBraceBlock(array $tokens, int &$i): void{
		$depth = 0;
		$i++;
		while($i < count($tokens)){
			if($tokens[$i] === '{') $depth++;
			elseif($tokens[$i] === '}'){
				if($depth === 0){
					$i++;
					return;
				}
				$depth--;
			}
			elseif(is_array($tokens[$i]) && ($tokens[$i][0] === T_STATIC || $tokens[$i][0] === T_FUNCTION)){
				$this->parseValue($tokens, $i);
				continue;
			}
			$i++;
		}
	}
	private function tokenLiteral(array $t): string|int|float|bool|null{
		return match ($t[0]) {
			T_CONSTANT_ENCAPSED_STRING => $this->unescapeString(substr($t[1], 1, -1)),
			T_LNUMBER => (int)$t[1],
			T_DNUMBER => (float)$t[1],
			T_STRING => match (strtolower($t[1])) {
				'null' => null,
				'true' => true,
				'false' => false,
				default => $t[1], // class constant ref
			},
			default => null,
		};
	}
	private function unescapeString(string $s): string{
		return stripcslashes($s);
	}
	/** 尝试加载 lv1 class：autoloader 优先，纯定义文件可 require（跳过含测试调用的脚本） */
	private function tryLoadClass(string $class, ?string $sourceFile): void{
		if(class_exists($class, true)) return;
		if($sourceFile === null || !file_exists($sourceFile)) return;
		$code = file_get_contents($sourceFile);
		// 含 test() / db:: / report() 的脚本有副作用，不 require
		foreach(['test(', 'db::', 'report('] as $marker){
			if(str_contains($code, $marker)) return;
		}
		try{ require_once $sourceFile; }catch(\Throwable){
		}
	}
	/** 通过反射读取 lv1 类的 CONCEPT 常量 */
	private function reflectConcept(string $class): ?array{
		if(!class_exists($class) && !trait_exists($class) && !interface_exists($class)){
			return null;
		}
		try{
			$ref = new ReflectionClass($class);
			$cfg = $ref->getConstant('CONCEPT');
			return is_array($cfg) ? $cfg : null;
		}catch(\Throwable){
			return null;
		}
	}
	/** 检测 lv1 类中自定义的公开方法（非继承、非构造/析构、非 __magic） */
	private function detectCustomMethods(string $class): array{
		if(!class_exists($class)) return [];
		try{
			$ref = new ReflectionClass($class);
			$methods = [];
			foreach($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m){
				if($m->isStatic() || $m->isConstructor() || $m->isDestructor()) continue;
				if($m->getDeclaringClass()->getName() !== $class) continue;
				$name = $m->getName();
				if(str_starts_with($name, '__')) continue;
				if($name === 'then') continue;
				$methods[] = $name;
			}
			return $methods;
		}catch(\Throwable){
			return [];
		}
	}
	/** 解析 base 单链继承：子概念合并父概念的 defs / relations / 自定义方法 */
	private function resolveBaseInheritance(): void{
		$changed = true;
		while($changed){
			$changed = false;
			foreach($this->concepts as &$c){
				if($c['base'] === null || !isset($this->concepts[$c['base']])) continue;
				$parent = $this->concepts[$c['base']];
				$before = $c['defs'];
				$c['defs'] = array_values(array_unique(array_merge($parent['defs'], $c['defs'])));
				if($c['defs'] !== $before) $changed = true;
				$before = $c['relations'];
				$c['relations'] = array_merge($parent['relations'], $c['relations']);
				if($c['relations'] !== $before) $changed = true;
				$before = $c['methods'];
				$c['methods'] = array_values(array_unique(array_merge($parent['methods'], $c['methods'])));
				if($c['methods'] !== $before) $changed = true;
			}
			unset($c);
		}
	}
	// ─── 生成 ─────────────────────────────────────────────
	private function generateAll(string $dir): void{
		file_put_contents($dir . '/.phpstorm.meta.php', $this->generateStormMeta());
		echo "  -> .phpstorm.meta.php (" . count($this->concepts) . " 个概念)\n";
		file_put_contents($dir . '/_ddd.php', $this->generateIdeHelper());
		echo "  -> _ddd.php\n";
	}
	private function generateStormMeta(): string{
		$names = array_keys($this->concepts);
		$lines = [];
		$lines[] = '<?php';
		$lines[] = "// PHPStorm 元数据：ddd('name') → _ddd 集合桩";
		$lines[] = '// 单入口下两组 argumentsSet 均保留（形态集合）；override 指向集合桩，';
		$lines[] = '// 实体形态由集合桩 id()/CREATE()/findUnique() 的协变返回覆盖表达（见 _ddd.php）。';
		$lines[] = 'namespace PHPSTORM_META;';
		$lines[] = '';
		if($names){
			$qs = array_map(fn($n) => "\t'$n',", $names);
			$lines[] = "registerArgumentsSet('ddd_col_concepts',";
			$lines[] = implode("\n", $qs);
			$lines[] = ');';
			$lines[] = "expectedArguments(\\ff\\ddd\\ddd(), 0, argumentsSet('ddd_col_concepts'));";
			$lines[] = '';
			$lines[] = "registerArgumentsSet('ddd_ent_concepts',";
			$lines[] = implode("\n", $qs);
			$lines[] = ');';
			$lines[] = "expectedArguments(\\ff\\ddd\\ddd(), 0, argumentsSet('ddd_ent_concepts'));";
			$lines[] = '';
			$colMaps = [];
			$entMaps = [];
			foreach($names as $n){
				$colMaps[] = "\t'$n' => \\_ddd\\" . $this->stubClass($n, 'collection') . '::class,';
				$entMaps[] = "\t'$n' => \\_ddd\\" . $this->stubClass($n, 'entity') . '::class,';
			}
			$lines[] = 'override(\ff\ddd\ddd(0), map([';
			$lines[] = implode("\n", $colMaps);
			$lines[] = ']));';
			$lines[] = '';
			// PhpStorm 的 override 每次调用只接受一个 directive；单入口下实体 map 不单独生效。
			// 保留供形态对照：实体形态改由集合桩的协变覆盖返回类型表达。
			$lines[] = '// ddd_ent_concepts 对应的 override map（单入口下不单独生效，保留供形态对照）：';
			$lines[] = '// override(\ff\ddd\ddd(0), map([';
			foreach($entMaps as $m) $lines[] = '//' . $m;
			$lines[] = '// ]));';
		}
		$lines[] = '';
		return implode("\n", $lines);
	}
	private function generateIdeHelper(): string{
		$lines = [];
		$lines[] = '<?php';
		$lines[] = '// _ddd.php — PHPStorm IDE 桩类（不被自动加载）';
		$lines[] = '// 两套桩类仅表达 IDE 形态；运行时只有一个 ff\ddd\concept。';
		$lines[] = '// collection 桩：范围方法 + 形态切换（id/findUnique/CREATE 协变覆盖返回 entity 桩）；';
		$lines[] = '// entity 桩：关系属性（指向 collection 桩）+ UPDATE 保持当前形态。';
		$lines[] = '';
		$lines[] = 'namespace _ddd;';
		$lines[] = '';
		$lines[] = 'use ff\ddd\concept;';
		$lines[] = '';
		foreach($this->concepts as $name => $c){
			$colClass = $this->stubClass($name, 'collection');
			$entClass = $this->stubClass($name, 'entity');
			$lines[] = $this->separatorLine($name);
			// Collection stub
			$defs = $c['defs'];
			$methods = array_values(array_diff($c['methods'], $defs, ['id', 'findUnique', 'CREATE', 'UPDATE']));
			$desc = "$name — defs: " . ($defs ? implode(', ', $defs) : '(无)');
			$descExtra = $methods ? '; custom: ' . implode(', ', $methods) : '';
			$lines[] = '/**';
			$lines[] = " * $desc$descExtra";
			$lines[] = " * @method $entClass id(mixed \$val)";
			$lines[] = " * @method $entClass findUnique(array \$conds)";
			$lines[] = " * @method $entClass CREATE(array \$data)";
			foreach($defs as $d) $lines[] = " * @method \$this $d()";
			foreach($methods as $m) $lines[] = " * @method \$this $m()";
			$lines[] = ' */';
			$lines[] = "class $colClass extends concept{";
			// 真实协变覆盖：运行时 id()/findUnique()/CREATE() 返回 concept，
			// entity 桩继承 concept，故覆盖合法；@return 让 IDE 采用实体形态。
			foreach([
				['id', 'mixed $val', '$val'],
				['findUnique', 'array $conds', '$conds'],
				['CREATE', 'array $data', '$data'],
			] as [$method, $sig, $arg]){
				$lines[] = "\t/** @return $entClass */";
				$lines[] = "\tpublic function $method($sig): concept{ return parent::$method($arg); }";
			}
			$lines[] = '}';
			$lines[] = '';

			// Entity stub
			$relDesc = $c['relations'] ? 'relations: ' . implode(', ', array_keys($c['relations'])) : '(无关系)';
			$lines[] = '/**';
			$lines[] = " * $name — $relDesc";
			foreach($c['relations'] as $relName => $target){
				$targetClass = $this->stubClass($target, 'collection');
				$lines[] = " * @property $targetClass \$$relName";
			}
			$lines[] = ' * @method static UPDATE(array $data)';
			$lines[] = ' */';
			$lines[] = "class $entClass extends concept{}";
			$lines[] = '';
		}
		return implode("\n", $lines);
	}
	// ─── 工具 ─────────────────────────────────────────────
	private function stubClass(string $conceptName, string $type): string{
		return str_replace('/', '_', $conceptName) . '_' . $type;
	}
	private function separatorLine(string $name): string{
		$left = "// ─── $name ";
		$total = 54;
		$dashes = $total - mb_strlen($left);
		if($dashes < 3) $dashes = 3;
		return $left . str_repeat('─', $dashes);
	}
	// ─── 监控 ─────────────────────────────────────────────
	private function watchLoop(string $dir): void{
		$files = [];
		echo "正在监控 PHP 文件变动（按 Ctrl+C 停止）...\n";
		$buildSnapshot = function() use ($dir): array{
			$map = [];
			$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
			foreach($rii as $file){
				if($file->getExtension() !== 'php') continue;
				$path = str_replace('\\', '/', $file->getRealPath());
				if(str_contains($path, '/vendor/')) continue;
				$map[$path] = $file->getMTime();
			}
			return $map;
		};
		$debounce = 0;
		$files = $buildSnapshot();
		while(true){
			sleep(1);
			$current = $buildSnapshot();
			$changed = false;
			foreach($current as $path => $mtime){
				if(!isset($files[$path]) || $files[$path] !== $mtime){
					$changed = true;
					break;
				}
			}
			if(!$changed){
				foreach($files as $path => $mtime){
					if(!isset($current[$path])){
						$changed = true;
						break;
					}
				}
			}
			if($changed){
				$debounce++;
				if($debounce >= 1){ // 变化后立即重扫
					$debounce = 0;
					$files = $current;
					echo "\n文件变动，重新生成...\n";
					$this->concepts = [];
					$this->scanDir($dir);
					$this->generateAll($dir);
					echo "监控中（按 Ctrl+C 停止）...\n";
				}
			}
			else{
				$debounce = 0;
			}
		}
	}
}
