# veasin/ff-ddd

基于 **veasin/ff** 函数式框架的 DDD 业务建模层（0.4.0 —— 单一概念链）。
概念配置驱动：**抽象与数据操作分离** —— `db` 静态类调用前只构建概念状态，`db` 静态类负责数据操作。

## 安装

```bash
composer require veasin/ff-ddd
```

`veasin/ff` 为依赖项，框架函数（如 `ff\db`、`ff\container`）通过 composer 的 `autoload.files` 自动加载。
本包的 `ddd()` 函数同样由 `autoload.files` 加载（PHP 函数无法经 PSR-4 自动加载）。

## 核心概念

| 术语 | 说明 |
|------|------|
| 概念 | 领域模型最小单元。运行时只有一个 `ff\ddd\concept`，由 `ddd(name, config)` 定义、`ddd(name)` 实例化 |
| 形态 | 集合 / 单体**只是 IDE 提示形态**，不再是运行时类；链上靠返回类型约定切换 |
| 范围 | 小写方法，对概念节点逐层叠加筛选条件 |
| 关系 | 小写属性，导航到目标概念，触发根转化 + 范围转换 |
| 写意图 | 大写方法 `CREATE()` / `UPDATE()`；不用管道表达写意图 |
| 配置 | 一份数组或 lv1 类常量，含 `source` / `defs` / `relations` / `mutators` / `uniques` / `order` / `base` |

**铁律**

1. 抽象与数据操作分离（`db` 调用前只构建概念状态）
2. 数据操作统一走 `ff\ddd\db` 静态类：`save` / `get` / `list` / `count` / `delete` / `exists`
3. 链语义固定：**小写属性 = 关系导航，小写方法 = 范围筛选，大写方法 = 写意图**
4. 一切显式，无自动推导；无 `entity → collection` 字段回退

## 四态入口 `ddd()`

`ddd()` 是唯一入口函数（取代 0.3.0 的 `ddd` 基类），通过参数个数与值区分四种语义：

```php
use function ff\ddd\ddd;

ddd('corp/user');                       // 实例化已定义概念 → concept
ddd('corp/user', $config);              // 定义 / 覆盖概念 → null
ddd('corp/user', null);                 // 删除概念定义 → null
ddd(null, ['table' => 'fallback']);     // 设置 source 项目默认值 → null
```

| 调用 | 语义 | 返回 |
|---|---|---|
| `ddd(string $name)` | 实例化已定义概念 | `concept` |
| `ddd(string $name, array\|string $config)` | 定义 / 覆盖概念（数组或 lv1 类名） | `null` |
| `ddd(string $name, null)` | 删除该概念定义 | `null` |
| `ddd(null, array $config)` | 设置 source 项目默认值（按顶层项覆盖，`[]` 清空） | `null` |

`func_num_args()` 区分「只传 name」（实例化）与「传 name + null」（删除）。未定义概念实例化时抛 `\DomainException`。

元数据直接走容器保留键，本包不提供 `registry` / `reset` / `source` 公共 API：

| 键 | 用途 |
|---|---|
| `^#ddd.$name` | 名为 `$name` 的概念定义（数组或类名） |
| `^#ddd` | 概念注册表（动态读前缀可得） |
| `^#ddd-source` | source 项目默认值（按顶层项展开为 `^#ddd-source.$k`） |

测试隔离自行清 `^#ddd` 与 `^#ddd-source`（见 `test/bootstrap.php` 的 `reset_ddd()`）。

## 链语义

```php
use function ff\ddd\ddd;
use ff\ddd\db;

$node = ddd('corp/user')                  // 集合形态（IDE 提示）
    ->active()                            // 小写方法：范围筛选
    ->id(5)                               // 收窄到唯一 → 单体形态（IDE 提示）
    ->tokens;                             // 小写属性：关系导航 → corp/user/token 集合

db::save($node->CREATE(['token' => 'x'])); // 大写方法：写意图
db::save(ddd('corp/user')->id(5)->UPDATE(['nick' => '新名']));
```

- `id()` / `findUnique()` / `CREATE()` 把范围收窄到唯一元素，**不再切换运行时类**；IDE 返回类型是 entity 桩。
- `UPDATE()` 返回 `static`，保持当前形态。
- 管道仍可用于把节点交给 `db` 动作（`$node |> db::save(...)`），但不再是写意图的表达方式。

## 配置结构（单一）

### 子类型

```typescript
// 范围项：在某字段 field 上施加一次筛选
//   op 缺省 '='；顺序固定 [field, value, op?]
type ScopeItem = [field: string, value: unknown, op?: string];

// 范围定义 = 范围方法返回值：
//   · ScopeItem —— 字面范围项
//   · 闭包      —— 运行时追加范围项
type Def = ScopeItem | ((c: Concept) => void);

// 操作符直接使用 SQL 符号 / 关键字，不做别名映射
type Op = '=' | '!=' | '<>' | '<' | '<=' | '>' | '>='
        | '+' | '-' | '*' | '/' | '%'
        | 'LIKE' | 'IN' | 'NOT IN' | 'IS NULL' | 'IS NOT NULL';

type RelationDef = {
  concept: string;                        // 目标概念名
  via: Record<string, string>;            // map：targetField => currentField
};

// 视图项：source.views 的段内项；有 table 即数据形态，否则按语义形态引用 relations
type ViewItem = SemanticView | DataView;

type SemanticView = {
  relation?: string;                      // relations 的键；缺省 = 外层 key（同时作为 SQL 别名）
  fields?: string[] | Record<string, string>; // 目标概念的语义字段
  type?: 'LEFT' | 'INNER' | 'RIGHT';      // 缺省 'LEFT'
};

type DataView = {
  table: string;                          // 目标表
  on: Record<string, string>;             // 目标列 => 当前列（原始列名）
  fields?: string[] | Record<string, string>; // 原始列
  type?: 'LEFT' | 'INNER' | 'RIGHT';      // 缺省 'LEFT'
};
```

### source 配置

`source` 是概念 → 数据的适配层；与项目默认值 `ddd(null, config)` 按项递归合并。产物是 7 键中间表示（`DB` / `TIME` / `MAP` / `@` / `table` / `fields` / `join`），其中 `table` / `fields` / `join` 三键即 `ff\sql()` 片段，由 `db::*()` 直接取用（ff 0.5.0 起 `sql()` 表来源统一为 `table`）。

```typescript
interface SourceConfig {
  table: string;                                    // 表名；可带别名 'posts p'
  primary?: string;                                 // 主键列；fields['#'] 优先
  db?: string;                                      // 连接名；默认 'default'
  time?: 's' | 'ms';                                // 时间戳单位；默认 's'
  fields?: Record<string, string>;                  // 语义字段 => 列；'#' 为主键保留键
  timestamps?: TimestampsConfig;                    // 完整写法
  '@'?: TimestampsShort;                            // 简写；按项覆盖 timestamps 的对应项
  views?: Record<string, Record<string, ViewItem>>; // 段名 => (别名/关系名 => 连接项)
}

type TimestampsConfig = {
  created?: boolean | string | null;                // true => created_at；写入 BIGINT 时间戳
  updated?: boolean | string | null;                // true => updated_at
  deleted?: boolean | string | null;                // true => deleted_at；启用即软删除，0 = 存活
};

type TimestampsShort = {
  '+'?: boolean | string | null;                    // created
  '~'?: boolean | string | null;                    // updated
  '-'?: boolean | string | null;                    // deleted
};
```

- 配置层与解析产物均用 `table` / `fields`；`MAP` 为产物独有的字段映射。
- `fields` 方向固定为 **语义字段 ⇒ 列名**；主键键固定为 `#`，不写 `id`。
- 未列出的字段按恒等映射处理；映射作用于 WHERE / ORDER / JOIN / INSERT / UPDATE。
- `@['-']` 启用时，读取、更新、删除、join 追加 `deleted = 0`；未启用时 `delete` 抛 `DomainException`。
- 开放域（`time` / `db` / `type` / `on` / `fields`）原样透传，不做校验或转换；`table` 原样写入产物 `table`。

### 单份配置字段

```typescript
interface ConceptConfig {
  base?:      string | null;                 // 继承父概念；单一链条
  source?:    SourceConfig;                  // 数据源；与项目默认按项合并
  defs?:      Record<string, Def>;           // 小写范围方法
  relations?: Record<string, RelationDef>;   // 小写关系属性
  mutators?:  Record<string, (v: unknown) => unknown>;
  uniques?:   string[];                      // 默认 ['id']，仅 findUnique() 校验
  order?:     null | string | Record<string, 'asc' | 'desc'>;
  // —— 运行时状态（链式构建自动填充，不写死在定义中） ——
  scopes:     ScopeItem[];
  create:     Record<string, unknown> | null;
  update:     Record<string, unknown> | null;
  pending:    Pending[];
  refs:       Record<string, Record<string, unknown>>;
}
```

```php
ddd('corp/user', [
    'source'    => [
        'table'   => 'corp_users',
        'primary' => 'user_id',
        'fields'  => ['#' => 'user_id', 'nick' => 'nick_name'],
        '@'       => ['+' => true, '~' => true, '-' => true],
        'views'   => ['list' => ['tokens' => ['fields' => ['token']]]],
    ],
    'defs'      => ['active' => ['status', 1], 'vip' => ['is_vip', 1]],
    'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
    'uniques'   => ['id', 'email'],
    'mutators'  => ['password' => static fn($v) => password_hash($v, PASSWORD_DEFAULT)],
    'order'     => ['created_at' => 'desc'],
    // 'base'   => 'base/user',
]);
```

`defs` / `relations` 同在一份配置里，不再有集合/单体两份配置，也没有 `entity` 字段或 ent→col 回退。

### base 继承（单链）

- `base` 指向父概念，沿单链合并；子优先、子值为 `null` 删除父对应项
- `source` 递归按项合并（`fields` / `timestamps` / `@` / `views` 逐层）
- `base` 在 `normalize()` 阶段展开，展开后移除该字段
- 运行期定义读取走 `^#ddd.$name`，base 同样从该键取父定义

### 归一化（normalize）

一次 `normalize()` 取代原 `normalizeCol` / `normalizeEnt`：

- 展开 `base`，合并父配置后移除 `base`
- `defs` / `mutators` → `[]`，`uniques` → `['id']`
- `scopes` / `pending` / `refs` → `[]`，`create` / `update` → `null`
- 不按形态剥离字段，也不补单体专属项

### 两级模型

- **lv0（配置模式）**：`ddd(name, configArray)` 注册；`ddd(name)` 开链；`db::*()` 执行
- **lv1（继承模式）**：单一类，不再分 Col / Ent 两套

```php
use ff\ddd\concept;

class UserConcept extends concept{
    public const array CONCEPT = [
        'source'    => ['table' => 'corp_users', 'primary' => 'id'],
        'defs'      => ['active' => ['status', 1]],
        'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
    ];
}
ddd('corp/user', UserConcept::class);
```

## 依赖判定（via）

目标 `CREATE()` 字段需要上游值时：

1. 已显式提供字面量 → 用字面量
2. 否则取上游状态包：
   - 包内含已知值 → 写 `refs`、下游标 `$ref`、不 pending
   - 包内不含且该上游为 `CREATE()` 态 → 下游标 `$ref`、上游进 `pending`、持久化回填
   - 包内不含且上游非 create 态 → 依赖缺失，抛 `\DomainException`

无 `via` 映射的字段不参与。`CREATE()` 是 create 态的唯一入口，`UPDATE()` 不产生依赖包（局部更新不改变范围身份）。
关系导航由 `via`（`targetField => currentField`）决定字段映射与 `refs` / `pending`，与「是否单体」无关。

## views 查询级联

`views` 用于「查询主概念时同时 JOIN 关联目标、带出主表之外的字段」，配置在 `source.views`。段名由 `db::get()` / `db::list()` 的末参数选择，默认分别为 `get` / `list`。

```php
ddd('blog/post', [
    'source' => [
        'table'   => 'posts',
        'primary' => 'id',
        'views'   => [
            'list' => [
                'author' => ['fields' => ['name', 'avatar'], 'type' => 'LEFT'],
                'stats'  => [
                    'table'  => 'post_stats',
                    'on'     => ['post_id' => 'id'], // 目标列 => 当前列（原始列名）
                    'fields' => ['view_count' => 'views'],
                ],
            ],
            'get' => [...],
        ],
    ],
    'relations' => ['author' => ['concept' => 'blog/user', 'via' => ['user_id' => 'id']]],
]);
```

- 视图项含 `table` 即数据形态；否则为语义形态，按 `relations` 生成目标表与 ON
- 语义形态的 `on` 忽略，数据形态的 `relation` 忽略
- 视图生效时 `options['fields']` 被忽略；分页 `list()` 的 count 始终单表、不 join
- 传 `null` 仍读默认段；要禁用 join 请传不存在的段名
- `relations` 键不存在 / 目标概念未注册 / `via` 为空 → `DomainException`
- 目标概念启用 `@['-']` 时，ON 追加 `目标别名.<deleted> = 0`；数据形态不感知软删除

```php
db::list(ddd('blog/post'), ['page' => 1]);                    // list 段
db::list(ddd('blog/post'), ['page' => 1], 'custom');           // 自定义段
db::list(ddd('blog/post'), ['page' => 1], 'none');             // 段名不存在：不启用 join
db::get(ddd('blog/post')->id(5));                              // get 段
```

## 数据操作 API

数据操作统一走 `ff\ddd\db` 静态类，直接调用 `ff\db()` 执行 SQL：

```php
use ff\ddd\db;
use function ff\ddd\ddd;

// 创建 / 更新（写意图 = 大写方法）
db::save(ddd('corp/user')->CREATE(['email' => 'a@b.com', 'password' => 'x']));
db::save(ddd('corp/user')->id(5)->UPDATE(['nick' => '新名']));

// 查询
db::get(ddd('corp/user')->id(5));
db::list(ddd('corp/user')->active(), ['page' => 1, 'max' => 20], 'list');

// 计数 / 存在性 / 删除
db::count(ddd('corp/user')->active());
db::exists(ddd('corp/user')->findUnique(['email' => 'a@b.com']));
db::delete(ddd('corp/user')->id(5));
```

六个动作签名统一为 `concept $node`：

- `save(concept $node, array $opt = []): int|bool|null`
- `get(concept $node, array $opt = [], ?string $view = null): ?array`
- `list(concept $node, array $opt = [], ?string $view = null): array`
- `count(concept $node): int`
- `delete(concept $node): bool`
- `exists(concept $node): bool`

管道兼容：`$node |> db::save(...)`。

## 自定义领域方法

业务方法可直接写在领域服务类中，内部调用 `db::*`；也可通过 lv1 类扩展 `concept` 声明自定义范围方法（生成器会反射为 IDE 提示）：

```php
use ff\ddd\db;
use ff\ddd\concept;
use function ff\ddd\ddd;

class UserConcept extends concept{
    public const array CONCEPT = [
        'source' => ['table' => 'corp_users', 'primary' => 'id'],
        'defs'   => ['active' => ['status', 1]],
    ];
    public function named(string $name): static{
        return $this->UPDATE(['nick' => $name]);
    }
}
ddd('corp/user', UserConcept::class);

class UserDirsService{
    public function launch(int $id): array{
        $user = db::get(ddd('corp/user')->id($id));
        // ... 执行业务逻辑
        return $user;
    }
}
```

## 快速开始

```php
use function ff\ddd\ddd;
use function ff\container;
use ff\ddd\db;

// 0. 测试隔离（无 ddd::reset()，直接清容器键）
container('^#ddd', []);
container('^#ddd-source', []);

// 1. 注册概念（一份配置）
ddd('corp', [
    'source'    => ['table' => 'corps', 'primary' => 'id'],
    'relations' => ['users' => ['concept' => 'corp/user', 'via' => ['corp_id' => 'id']]],
]);
ddd('corp/user', [
    'source'    => ['table' => 'corp_users', 'primary' => 'id'],
    'order'     => ['created_at' => 'desc'],
    'uniques'   => ['id', 'email'],
    'mutators'  => ['password' => static fn($v) => password_hash($v, PASSWORD_DEFAULT)],
    'defs'      => ['active' => ['status', 1], 'newest' => ['created_at', null, 'desc']],
    'relations' => ['tokens' => ['concept' => 'corp/user/token', 'via' => ['user_id' => 'id']]],
]);
ddd('corp/user/token', [
    'source'    => ['table' => 'corp_user_tokens', 'primary' => 'id'],
    'relations' => ['user' => ['concept' => 'corp/user', 'via' => ['user_id' => 'id']]],
]);

// 2. 列表 / 范围筛选
db::list(ddd('corp/user')->active());

// 3. 读取单体
db::get(ddd('corp/user')->id(5));

// 4. 新建 / 更新
db::save(ddd('corp/user')->CREATE(['email' => 'a@b.com', 'password' => 'secret']));
db::save(ddd('corp/user')->id(5)->UPDATE(['nick' => '新名']));

// 5. 关联创建（依赖链自动处理：先存 user 得 id，再回填 token.user_id）
db::save(
    ddd('corp')
        ->id(5)
        ->users
        ->CREATE(['email' => 'u@b.com', 'password' => 'x'])
        ->tokens
        ->CREATE(['token' => 'xxx', 'client' => 'web'])
);

// 6. 删除 / 计数 / 存在性
db::delete(ddd('corp/user')->id(5));
db::count(ddd('corp/user')->active());
db::exists(ddd('corp/user')->findUnique(['email' => 'a@b.com']));

// 7. 配置继承（base 单链）
ddd('corp/vip/user', [
    'base' => 'corp/user',
    'defs' => ['vip' => ['is_vip', 1]],
]);
db::list(ddd('corp/vip/user')->vip());
```

## IDE 辅助

```bash
# 自动生成 .phpstorm.meta.php + _ddd.php（桩类命名空间 _ddd）
php vendor/bin/ddd.php

# 监控模式：文件变动自动重生成
php vendor/bin/ddd.php --watch
```

生成器扫描 `ddd(name, config)` 定义调用，跳过 `ddd(name)` / `ddd(name, null)` / `ddd(null, config)` 三态；
单份配置同时读取 `defs` / `relations` / `base` / lv1 `CONCEPT` 与自定义方法。

- `.phpstorm.meta.php`：保留 `ddd_col_concepts` / `ddd_ent_concepts` 两组 `expectedArguments`（都指向 `ddd()`）；
  `override(\ff\ddd\ddd(0), map([...]))` 指向集合桩。PhpStorm 的 `override` 每次调用只接受一个 directive，
  单入口下实体形态改由集合桩的返回类型覆盖表达；实体 override map 以注释保留供形态对照。
- `_ddd.php`：继续输出 `{概念名}_collection` / `{概念名}_entity` 两套桩类（`/` 换 `_`），与运行时单类解耦：
  - collection 桩：`@method $this <def>()`（范围）、`@method <ent桩> id()/findUnique()/CREATE()`（形态切换，
    并生成 `@return <ent桩>` 的真实协变覆盖，确保 IDE 采用实体提示）
  - entity 桩：`@property <col桩> $<relation>`（关系导航）、`@method static UPDATE(array $data)`（保持当前形态）
- 支持 `--watch`：每秒轮询 PHP 文件 mtime，变动自动重生成
- `base` 单链继承自动合并 defs / relations / 自定义方法；同一概念在多处定义取并集

## 从 0.3.0 迁移

| 0.3.0 | 0.4.0 |
|---|---|
| `ddd::collection('x')->active()` | `ddd('x')->active()` |
| `ddd::collection('x')->id(5)` | `ddd('x')->id(5)` |
| `ddd::entity('x')` | `ddd('x')` |
| `->create([...])` / `->update([...])` | `->CREATE([...])` / `->UPDATE([...])` |
| `ddd::define('x', $col, $ent)` | `ddd('x', $config)` |
| `ddd::source($cfg)` | `ddd(null, $cfg)` |
| `ddd::registry('x')` | `container('^#ddd.x')` |
| `ddd::reset()` | 直接清容器键 `^#ddd` / `^#ddd-source` |
| `class X extends collection` / `class Y extends entity` | `class Z extends concept` |
| 函数签名 `entity $node` / `collection $node` | `concept $node`（基数提示由桩类承担） |
| 两份配置 + ent→col 回退 | 一份配置，定义期合并 |
