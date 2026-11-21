<?php
declare(strict_types=1);
// lv0 / lv1 概念展示（0.4.0）—— 4 个互联概念，单一配置 + 单一概念类。
include __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/bootstrap.php';
use function ff\ddd\ddd;

reset_ddd();

// lv0：一份配置同时声明范围（defs）与关系（relations）
ddd('blog/post', [
    'source'    => ['table' => 'posts', 'primary' => 'id'],
    'uniques'   => ['id', 'slug'],
    'defs'      => [
        'published' => ['status', 'published'],
        'draft'     => ['status', 'draft'],
        'recent'    => ['created_at', null, 'desc'],
    ],
    'relations' => [
        'comments' => ['concept' => 'blog/comment', 'via' => ['post_id' => 'id']],
        'author'   => ['concept' => 'blog/author', 'via' => ['author_id' => 'id']],
        'category' => ['concept' => 'blog/category', 'via' => ['category_id' => 'id']],
    ],
]);
ddd('blog/comment', [
    'source'    => ['table' => 'comments', 'primary' => 'id'],
    'uniques'   => ['id'],
    'defs'      => [
        'approved' => ['status', 'approved'],
        'pending'  => ['status', 'pending'],
    ],
    'relations' => [
        'post' => ['concept' => 'blog/post', 'via' => ['post_id' => 'id']],
    ],
]);
ddd('blog/author', [
    'source'    => ['table' => 'authors', 'primary' => 'id'],
    'uniques'   => ['id'],
    'relations' => [
        'posts' => ['concept' => 'blog/post', 'via' => ['author_id' => 'id']],
    ],
]);
ddd('blog/category', [
    'source'    => ['table' => 'categories', 'primary' => 'id'],
    'uniques'   => ['id', 'slug'],
    'defs'      => ['active' => ['status', 'active']],
    'relations' => [
        'posts' => ['concept' => 'blog/post', 'via' => ['category_id' => 'id']],
    ],
]);

// lv1：单一概念类，不再分 Col / Ent
use ff\ddd\concept;

class PostConcept extends concept{
    public const array CONCEPT = [
        'base'   => 'blog/post',
        'defs'   => ['featured' => ['is_featured', 1]],
    ];
    public function recent(): static{
        $node = clone $this;
        $node->state['order'] = 'created_at';
        return $node;
    }
}
ddd('blog/post/v2', PostConcept::class);

// 用法：ddd('blog/post/v2')->published()->recent()->id(1)->comments()
