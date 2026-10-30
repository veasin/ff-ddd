<?php
declare(strict_types=1);
use ff\ddd\ddd;

require_once __DIR__ . '/../src/db.php';

use function ff\container;

/**
 * 测试辅助：读取 collection/entity 内层 concept（public 属性）
 */
function conceptOf(ff\ddd\collection|ff\ddd\entity $view): ff\ddd\concept{
	return $view->concept;
}

/**
 * 测试设施（不随包发布，仅 test/ 使用）：纯函数，无自动副作用。
 * 各用例文件自行 include 本文件 + test/fakes.php，并调用 registerConcepts()/ddd::reset()，
 * 保证单文件可独立 `php test/xxx.php` 运行（参考 ff 测试范式：解耦、自包含、零真实库）。
 *
 * 约定：构建层（concept/视图/trigger-SQL 拼装）零 DB；触发层（->then 执行 SQL）用假 PDO 桩
 * （test/fakes.php install_fake_db()），捕获发出的 SQL 与参数做断言。
 * 关系 via 按 v4 反转：[targetField => currentField]。
 */
function registerConcepts(): void{
	ddd::define('corp', [
		'source' => ['table' => 'corps', 'primary' => 'id'],
	], [
		'relations' => ['users' => ['concept' => 'corp/user', 'via' => ['corp_id' => 'id']]],
	]);
	ddd::define('corp/user', [
		'source'   => ['table' => 'corp_users', 'primary' => 'id'],
		'order'    => ['created_at' => 'desc'],
		'uniques'  => ['id', 'email'],
		'mutators' => ['password' => static function($v){ return is_string($v) ? password_hash($v, PASSWORD_DEFAULT) : $v; }],
		'defs'     => ['active' => ['status', 1], 'newest' => ['created_at', null, 'desc']],
	], [
		'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
	]);
	ddd::define('corp/user/token', [
		'source' => ['table' => 'corp_user_tokens', 'primary' => 'id'],
	], [
		'relations'=> ['user' => ['concept' => 'corp/user', 'via' => ['user_id' => 'id']]],
	]);
	ddd::define('global/attr', [
		'source' => ['table' => 'global_attributes', 'primary' => 'id'],
	]);
	ddd::define('vip/active/users', [
		'source' => ['table' => 'corp_users', 'primary' => 'id'],
		'defs'   => ['active' => ['status', 1], 'vip' => ['is_vip', 1]],
	]);
	ddd::define('blog/user', [
		'source' => ['table' => 'blog_users', 'primary' => 'id'],
	]);
	ddd::define('blog/post', [
		'source' => ['table' => 'posts', 'primary' => 'id'],
		'order'  => ['created_at' => 'desc'],
		'defs'   => ['active' => ['status', 1]],
		'with'   => [
			'list' => [
				'author' => [
					'concept' => 'blog/user',
					'via'     => ['user_id' => 'id'],
					'fields'  => ['name', 'avatar'],
				],
			],
		],
	], null);
	ddd::define('blog/post', [
		'source' => ['table' => 'posts', 'primary' => 'id'],
		'order'  => ['created_at' => 'desc'],
		'defs'   => ['active' => ['status', 1]],
		'with'   => [
			'list' => [
				'author' => [
					'concept' => 'blog/user',
					'via'     => ['user_id' => 'id'],
					'fields'  => ['name', 'avatar'],
				],
			],
			'custom' => [
				'author' => [
					'concept' => 'blog/user',
					'via'     => ['user_id' => 'id'],
					'fields'  => ['name'],
				],
			],
			'defaults' => [
				'author' => [
					'concept' => 'blog/user',
					'via'     => ['user_id' => 'id'],
				],
			],
			'rename' => [
				'author' => [
					'concept' => 'blog/user',
					'via'     => ['user_id' => 'id'],
					'fields'  => ['aname' => 'name'],
				],
			],
		],
	], null);
}
