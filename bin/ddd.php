#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * IDE Helper Generator for ff-ddd
 * 扫描 PHP 文件中的 ddd::define() 调用，生成：
 *   .phpstorm.meta.php  — PHPStorm 元数据（override / expectedArguments）
 *   _ddd.php            — IDE 桩类（@method 注解 for defs / relations）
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
		for($i = 0; $i < $cnt - 2; $i++){
			// 寻找 ddd::define(
			if(!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING) continue;
			if(strtolower($tokens[$i][1]) !== 'ddd') continue;
			if(!is_array($tokens[$i + 1]) || $tokens[$i + 1][0] !== T_DOUBLE_COLON) continue;
			if(!is_array($tokens[$i + 2]) || $tokens[$i + 2][0] !== T_STRING) continue;
			if(strtolower($tokens[$i + 2][1]) !== 'define') continue;
			$j = $i + 3;
			while($j < $cnt && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
			if($j >= $cnt || $tokens[$j] !== '(') continue;
			$args = $this->extractArgs($tokens, $j);
			if(count($args) < 1) continue;
			$name = $this->parseStringLiteral($args[0]);
			if($name === null || $name === '') continue;
			if(isset($this->concepts[$name])) continue;
			$info = [
				'name' => $name,
				'has_col' => false,
				'has_ent' => false,
				'defs' => [],
				'relations' => [],
				'base_col' => null,
				'base_ent' => null,
				'col_class' => null,
				'ent_class' => null,
				'col_methods' => [],
				'ent_methods' => [],
				'source_file' => $path,
			];
			// 第二个参数（collection 配置）
			if(isset($args[1])){
				$col = $this->parseConfigOrClass($args[1]);
				if($col === null){
					// 空数组或 null → has_col 保持 false
				}
				elseif(is_string($col)){
					$info['col_class'] = $col;
					$info['has_col'] = true;
				}
				else{
					$info['has_col'] = true;
					if(isset($col['defs']) && is_array($col['defs'])){
						$info['defs'] = array_keys($col['defs']);
					}
					if(isset($col['base'])){
						$info['base_col'] = $col['base'];
					}
				}
			}
			// 第三个参数（entity 配置）
			if(isset($args[2])){
				$ent = $this->parseConfigOrClass($args[2]);
				if($ent === null){
					// 空数组
				}
				elseif(is_string($ent)){
					$info['ent_class'] = $ent;
					$info['has_ent'] = true;
				}
				else{
					$info['has_ent'] = true;
					if(isset($ent['relations']) && is_array($ent['relations'])){
						foreach($ent['relations'] as $relName => $relConfig){
							if(is_array($relConfig) && isset($relConfig['concept'])){
								$info['relations'][$relName] = $relConfig['concept'];
							}
						}
					}
					if(isset($ent['base'])){
						$info['base_ent'] = $ent['base'];
					}
				}
			}
			$this->concepts[$name] = $info;
		}
		// lv1 class 反射读取 CONCEPT + 自定义方法
		foreach($this->concepts as &$c){
			if($c['col_class'] !== null){
				$this->tryLoadClass($c['col_class'], $c['source_file'] ?? null);
				if(empty($c['defs']) || $c['base_col'] === null){
					$cfg = $this->reflectConcept($c['col_class']);
					if($cfg !== null){
						if(empty($c['defs']) && isset($cfg['defs'])){
							$c['defs'] = array_keys($cfg['defs']);
						}
						if($c['base_col'] === null && isset($cfg['base'])){
							$c['base_col'] = $cfg['base'];
						}
					}
				}
				$c['col_methods'] = $this->detectCustomMethods($c['col_class']);
			}
			if($c['ent_class'] !== null){
				$this->tryLoadClass($c['ent_class'], $c['source_file'] ?? null);
				if(empty($c['relations']) || $c['base_ent'] === null){
					$cfg = $this->reflectConcept($c['ent_class']);
					if($cfg !== null){
						if(empty($c['relations']) && isset($cfg['relations'])){
							foreach($cfg['relations'] as $rn => $rc){
								$c['relations'][$rn] = $rc['concept'] ?? $rc;
							}
						}
						if($c['base_ent'] === null && isset($cfg['base'])){
							$c['base_ent'] = $cfg['base'];
						}
					}
				}
				$c['ent_methods'] = $this->detectCustomMethods($c['ent_class']);
			}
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
	/** 解析参数：null/[] → null, 数组 → array, 类引用 → string */
	private function parseConfigOrClass(string $arg): array|string|null{
		$arg = trim($arg);
		if($arg === '' || $arg === 'null' || $arg === '[]') return null;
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
	private function tokenLiteral(array $t): string|int|float|null{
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
	/** 尝试加载 lv1 class（依赖 autoloader，不 require 源文件以避免副作用） */
	private function tryLoadClass(string $class, ?string $sourceFile): void{
		// class_exists 会触发 autoloader，已通过 vendor/autoload.php 注册
		if(class_exists($class, true)) return;
		// 源文件如果是纯定义文件（不含测试代码），可尝试 require
		if($sourceFile !== null && file_exists($sourceFile)
			&& !str_contains(str_replace('\\', '/', $sourceFile), '/test/')) try{
			require $sourceFile;
		}catch(\Throwable){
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
	/** 解析 base 继承：子概念获取父概念的 defs/relations */
	private function resolveBaseInheritance(): void{
		// 多次遍历直到稳定
		$changed = true;
		while($changed){
			$changed = false;
			foreach($this->concepts as &$c){
				if($c['base_col'] !== null && isset($this->concepts[$c['base_col']])){
					$parent = $this->concepts[$c['base_col']];
					$before = $c['defs'];
					$c['defs'] = array_unique(array_merge($parent['defs'], $c['defs']));
					if($c['defs'] !== $before) $changed = true;
					$beforeM = $c['col_methods'];
					$c['col_methods'] = array_unique(array_merge($parent['col_methods'] ?? [], $c['col_methods']));
					if($c['col_methods'] !== $beforeM) $changed = true;
				}
				if($c['base_ent'] !== null && isset($this->concepts[$c['base_ent']])){
					$parent = $this->concepts[$c['base_ent']];
					$before = $c['relations'];
					$c['relations'] = array_merge($parent['relations'], $c['relations']);
					if($c['relations'] !== $before) $changed = true;
					$beforeM = $c['ent_methods'];
					$c['ent_methods'] = array_unique(array_merge($parent['ent_methods'] ?? [], $c['ent_methods']));
					if($c['ent_methods'] !== $beforeM) $changed = true;
				}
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
		$colNames = [];
		$entNames = [];
		foreach($this->concepts as $name => $c){ echo "$name relations=" . json_encode($c["relations"] ?? []) . "
";
			if($c['has_col']) $colNames[] = $name;
			if($c['has_ent']) $entNames[] = $name;
		}
		$lines = [];
		$lines[] = '<?php';
		$lines[] = '// PHPStorm 元数据：ddd::collection(\'name\') / ddd::entity(\'name\') → _ddd 桩类';
		$lines[] = 'namespace PHPSTORM_META;';
		$lines[] = '';
		if($colNames){
			$qs = array_map(fn($n) => "\t'$n',", $colNames);
			$lines[] = "registerArgumentsSet('ddd_col_concepts',";
			$lines[] = implode("\n", $qs);
			$lines[] = ');';
			$lines[] = "expectedArguments(\\ff\\ddd\\ddd::collection(), 0, argumentsSet('ddd_col_concepts'));";
			$lines[] = '';
		}
		if($entNames){
			$qs = array_map(fn($n) => "\t'$n',", $entNames);
			$lines[] = "registerArgumentsSet('ddd_ent_concepts',";
			$lines[] = implode("\n", $qs);
			$lines[] = ');';
			$lines[] = "expectedArguments(\\ff\\ddd\\ddd::entity(), 0, argumentsSet('ddd_ent_concepts'));";
			$lines[] = '';
		}
		$colMaps = [];
		$entMaps = [];
		foreach($this->concepts as $n => $c){
			if($c['has_col']){
				$colMaps[] = "\t'$n' => \\_ddd\\" . $this->stubClass($n, 'collection') . '::class,';
			}
			if($c['has_ent']){
				$entMaps[] = "\t'$n' => \\_ddd\\" . $this->stubClass($n, 'entity') . '::class,';
			}
		}
		if($colMaps){
			$lines[] = 'override(\ff\ddd\ddd::collection(0), map([';
			$lines[] = implode("\n", $colMaps);
			$lines[] = ']));';
		}
		if($entMaps){
			$lines[] = '';
			$lines[] = 'override(\ff\ddd\ddd::entity(0), map([';
			$lines[] = implode("\n", $entMaps);
			$lines[] = ']));';
		}
		$lines[] = '';
		return implode("\n", $lines);
	}
	private function generateIdeHelper(): string{
		$lines = [];
		$lines[] = '<?php';
		$lines[] = '// _ddd.php — PHPStorm IDE 桩类（不被自动加载）';
		$lines[] = '// extends 真实类以继承基础方法 + @method 仅标注自定义 def/relation 方法。';
		$lines[] = '';
		$lines[] = 'namespace _ddd;';
		$lines[] = '';
		$lines[] = 'use ff\ddd\collection;';
		$lines[] = 'use ff\ddd\entity;';
		$lines[] = '';
		foreach($this->concepts as $name => $c){ echo "$name relations=" . json_encode($c["relations"] ?? []) . "
";
			$colClass = $this->stubClass($name, 'collection');
			$entClass = $this->stubClass($name, 'entity');
			$lines[] = $this->separatorLine($name);
			// Collection stub
			{
				$desc = "$name — defs: " . ($c['defs'] ? implode(', ', $c['defs']) : '(无)');
				$extraMethods = array_diff($c['col_methods'], $c['defs']);
				$descExtra = $extraMethods ? '; custom: ' . implode(', ', $extraMethods) : '';
				$lines[] = '/**';
				$lines[] = " * $desc$descExtra";
				if($c['has_ent']){
					$lines[] = " * @method $entClass id(mixed \$val)";
					$lines[] = " * @method $entClass create(array \$data)";
					$lines[] = " * @method $entClass findUnique(array \$conds)";
				}
				foreach($c['defs'] as $d){
					$lines[] = " * @method \$this $d()";
				}
				foreach($extraMethods as $m){
					$lines[] = " * @method \$this $m()";
				}
				$lines[] = ' */';
				$lines[] = "class $colClass extends collection{}";
				$lines[] = '';
			}

			// Entity stub
			{
				$relDesc = $c['relations'] ? 'relations: ' . implode(', ', array_keys($c['relations'])) : '(无关系)';
				$lines[] = '/**';
				$lines[] = " * $name — $relDesc";
				foreach($c['relations'] as $relName => $target){
					$targetClass = $this->stubClass($target, 'collection');
					$lines[] = " * @property $targetClass \$$relName";
				}
				$lines[] = ' */';
				$lines[] = "class $entClass extends entity{}";
				$lines[] = '';
			}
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
