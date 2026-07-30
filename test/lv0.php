<?php
declare(strict_types=1);
// lv0 概念展示 —— 4 个互联概念，展示配置即概念。
include __DIR__ . '/../vendor/autoload.php';
use ff\ddd\ddd;

ddd::reset();

ddd::define('blog/post', [
	'source'   => ['table' => 'posts', 'primary' => 'id'],
	'uniques'  => ['id', 'slug'],
	'defs'     => [
		'published' => ['status', 'published'],
		'draft'     => ['status', 'draft'],
		'recent'    => ['created_at', null, 'desc'],
	],
], [
	'relations'=> [
		'comments' => ['concept' => 'blog/comment', 'via' => ['post_id' => 'id']],
		'author'   => ['concept' => 'blog/author',  'via' => ['author_id' => 'id']],
		'category' => ['concept' => 'blog/category', 'via' => ['category_id' => 'id']],
	],
]);

ddd::define('blog/comment', [
	'source'   => ['table' => 'comments', 'primary' => 'id'],
	'uniques'  => ['id'],
	'defs'     => [
		'approved' => ['status', 'approved'],
		'pending'  => ['status', 'pending'],
	],
], [
	'relations'=> [
		'post' => ['concept' => 'blog/post', 'via' => ['post_id' => 'id']],
	],
]);

ddd::define('blog/author', [
	'source'   => ['table' => 'authors', 'primary' => 'id'],
	'uniques'  => ['id'],
], [
	'relations'=> [
		'posts' => ['concept' => 'blog/post', 'via' => ['author_id' => 'id']],
	],
]);

ddd::define('blog/category', [
	'source'   => ['table' => 'categories', 'primary' => 'id'],
	'uniques'  => ['id', 'slug'],
	'defs'     => ['active' => ['status', 'active']],
], [
	'relations'=> [
		'posts' => ['concept' => 'blog/post', 'via' => ['category_id' => 'id']],
	],
]);

// ─── lv1 示例 ──────────────────────────────────────────
use ff\ddd\collection;
use ff\ddd\entity;

class PostCol extends collection{
	public const array CONCEPT = [
		'source'    => ['table' => 'posts', 'primary' => 'id'],
		'uniques'   => ['id', 'slug'],
		'defs'      => ['published' => ['status', 'published'], 'draft' => ['status', 'draft']],
	];
	public function recent(): static{ $this->concept->collection['scopes'][] = ['created_at', null, 'desc']; return $this; }
}
class PostEnt extends entity{
	public const array CONCEPT = [
		'source'    => ['table' => 'posts', 'primary' => 'id'],
		'relations' => ['comments' => ['concept' => 'blog/comment', 'via' => ['post_id' => 'id']]],
	];
}

ddd::define('blog/post/v2', PostCol::class);
// 用法：ddd::collection('blog/post/v2')->published()->recent()->id(1)->comments()

