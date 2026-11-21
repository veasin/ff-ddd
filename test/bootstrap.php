<?php
declare(strict_types=1);
use function ff\ddd\ddd;
use function ff\container;

require_once __DIR__ . '/../src/db.php';

/**
 * 测试设施（不随包发布，仅 test/ 使用）：纯函数，无自动副作用。
 * 0.4.0 起不再有 ddd::reset()/ddd::registry()，测试隔离直接清容器键。
 * 关系 via 方向：[targetField => currentField]。
 */
function reset_ddd(): void{
	container('^#ddd', []);
	container('^#ddd-source', []);
}

function registerConcepts(): void{
	ddd('corp', [
		'source' => ['table' => 'corps', 'primary' => 'id'],
		'relations' => ['users' => ['concept' => 'corp/user', 'via' => ['corp_id' => 'id']]],
	]);
	ddd('corp/user', [
		'source'    => ['table' => 'corp_users', 'primary' => 'id'],
		'order'     => ['created_at' => 'desc'],
		'uniques'   => ['id', 'email'],
		'mutators'  => ['password' => static function($v){ return is_string($v) ? password_hash($v, PASSWORD_DEFAULT) : $v; }],
		'defs'      => ['active' => ['status', 1], 'newest' => ['created_at', null, 'desc']],
		'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
	]);
	ddd('corp/user/token', [
		'source'    => ['table' => 'corp_user_tokens', 'primary' => 'id'],
		'relations' => ['user' => ['concept' => 'corp/user', 'via' => ['user_id' => 'id']]],
	]);
	ddd('global/attr', [
		'source' => ['table' => 'global_attributes', 'primary' => 'id'],
	]);
	ddd('vip/active/users', [
		'source' => ['table' => 'corp_users', 'primary' => 'id'],
		'defs'   => ['active' => ['status', 1], 'vip' => ['is_vip', 1]],
	]);
	ddd('blog/user', [
		'source' => ['table' => 'blog_users', 'primary' => 'id'],
	]);
	ddd('blog/post', [
		'source' => [
			'table'   => 'posts',
			'primary' => 'id',
			'views'   => [
				'list'     => ['author' => ['fields' => ['name', 'avatar']]],
				'custom'   => ['author' => ['fields' => ['name']]],
				'defaults' => ['author' => []],
				'rename'   => ['author' => ['fields' => ['aname' => 'name']]],
			],
		],
		'order'     => ['created_at' => 'desc'],
		'defs'      => ['active' => ['status', 1]],
		'relations' => ['author' => ['concept' => 'blog/user', 'via' => ['user_id' => 'id']]],
	]);
}
