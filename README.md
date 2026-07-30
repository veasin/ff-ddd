# veasin/ff-ddd

基于 **veasin/ff** 函数式框架的 DDD 业务建模层。
概念配置驱动：**抽象与数据操作分离** —— `then` 之前只构建概念配置，`then` 触发才执行数据操作。

## 安装

```bash
composer require veasin/ff-ddd
```

`veasin/ff` 为依赖项，框架函数（如 `ff\db`、`ff\container`）通过 composer 的 `autoload.files` 自动加载。

## 核心概念

| 术语 | 说明 |
|------|------|
| 概念 | 领域模型最小单元，由 `ddd::define()` 定义，概念名全小写 `/` 分隔，如 `corp/user` |
| 集合 | 概念的一组实例，可被范围方法分割 |
| 单体 | 集合经 `id()`/`create()` 缩小到的唯一元素 |
| 范围 | 对集合的筛选条件，链上每一步都在叠加 |
| 关系 | 概念间的关联（从属导航），触发根转化 + 范围转换 |
| 配置 | 概念的全部定义，then 前链式操作的最终产物 |

**铁律**
1. 抽象与数据操作分离（`then` 前只构建配置）
2. 集合 → 范围方法 → 新集合；单体 → 关系方法 → 集合/单体
3. 一切显式，无自动推导（概念必须 `define`）

## 配置结构

`ddd::define(name, $config)` 接收以下结构（`mixed` 表示任意 PHP 值；`Op` 见范围运算符）：

```typescript
type Op = 'eq' | 'ne' | 'gt' | 'ge' | 'lt' | 'le' | 'like' | 'in' | 'not_in' | 'is_null' | 'not_null';

type ConceptConfig = {
  source?:    { table: string; primary?: string };                    // 数据表与主键，默认主键 'id'
  scopes?:    Record<string, [field: string, value: mixed, op?: Op]>; // 范围：字段=值（op 默认 'eq'）
  relations?: Record<string, { concept: string; via?: Record<string, string> }>; // 关系：目标概念 + 外键映射
  rules?:     Record<string, Array<'required' | 'unique' | 'hash'>>;   // 一级校验规则
  order?:     [field: string, dir: 'asc' | 'desc'] | null;            // 默认排序
  uniques?:   string[];                                                // 唯一字段（findUnique 依据），默认 ['id']
  base?:      string;                                                  // 继承另一概念名（复用其配置）
  trigger?:   string;                                                  // 自定义触发类（集合需继承 trigger\collection，单体需继承 trigger\entity；lv0 配置注入）
  entity?:    string;                                                  // 自定义 entity 类（集合专有；id/create/findUnique fork 目标，需继承 concept\entity；lv0 配置注入）
};

// 显式定义（类形态）：概念类把上述结构写在 public const array CONFIG 里，再用 ddd::define(name, 类::class) 注册
```

- `scopes` 的 `[field, value, op?]`：`value` 为 `null` 时通常配合 `op` 表达区间/空值（如 `['created_at', null, 'desc']` 仅排序用）。
- `relations.via`：`{父字段 => 子字段}`，关系导航时做范围转换与依赖链外键回填。
- `base`：派生概念继承父配置，子项优先；子某 key 为 `null` 即删父项（整体或 scopes/relations 单项缩减）。

## 自定义 Trigger 扩展

业务方法（如 `launch()`、`toggleSkip()`）属于"找到实体后的数据操作"，应放在 Trigger 上。通过 lv0 配置注入 `trigger` 即可，不必绕三层继承：

```php
use ff\ddd\ddd;
use ff\ddd\trigger\entity as entityTrigger;

// 1. 自定义 Trigger：继承单体触发基类，写业务方法
class DirsTrigger extends entityTrigger {
    public function launch(): array {
        $dir = $this->get();            // 复用原生 get()
        // ... 执行业务逻辑（文件系统、exec 等）
        return $dir;
    }
}

// 2. lv0 配置注入 trigger 类名
ddd::define('dirs', [
    'source'  => ['table' => 'dirs', 'primary' => 'id'],
    'trigger' => DirsTrigger::class,
]);

// 3. 使用：链式走到 then，自动返回自定义 Trigger 实例
$dir = ddd::of('dirs')->id(5)->then->launch();
```

同样支持集合 Trigger 扩展（继承 `trigger\collection`）。若需自定义 Entity（如有额外导航方法），配置 `entity` 指定 fork 目标：

```php
ddd::define('dirs', [
    'source' => ['table' => 'dirs', 'primary' => 'id'],
    'entity' => DirsEntity::class,   // id()/create()/findUnique() fork 到 DirsEntity
]);
```

## 快速开始

```php
use function ff\{container, db};
use ff\ddd\ddd;

// 1. 注册概念（一切显式；支持的配置 key：source / scopes / relations / rules / order / uniques）
//    集合概念名用复数（corps / corp/users）以暗示"一组实例"；单体由 id()/create() 缩小得到
ddd::define('corps', [
    'source'   => ['table' => 'corps', 'primary' => 'id'],
    'relations'=> ['users' => ['concept' => 'corp/users', 'via' => ['id' => 'corp_id']]],
]);
ddd::define('corp/users', [
    'source'   => ['table' => 'corp_users', 'primary' => 'id'],
    'order'    => ['created_at', 'desc'],
    'rules'    => ['email' => ['required', 'unique'], 'password' => ['required', 'hash']],
    'relations'=> ['tokens' => ['concept' => 'corp/user/token', 'via' => ['id' => 'user_id']]],
    'scopes'   => ['active' => ['status', 1], 'newest' => ['created_at', null, 'desc']],
]);
ddd::define('corp/user/token', ['source' => ['table' => 'corp_user_tokens', 'primary' => 'id']]);

// 2. 列表（集合，范围方法 active() 来自配置的 scopes）
ddd::of('corp/users')->active()->then->get();

// 3. 读取单体（of() 按链状态返回可识别的 collection/entity；then 后再分流到对应 trigger）
ddd::of('corp/users')->id(5)->then->get();

// 4. 新建（一级 rules：required/unique/hash 自动生效）
ddd::of('corp/users')->create(['email' => 'a@b.com', 'password' => 'secret'])->then->persist();

// 5. 关联创建（依赖链自动处理：先 persist user 得 id，再回填 token.user_id）
ddd::of('corps')
    ->id(5)
    ->users()
    ->create(['email' => 'u@b.com', 'password' => 'x'])
    ->tokens()
    ->create(['token' => 'xxx', 'client' => 'web'])
    ->then->persist();   // 返回 token 的持久化结果

// 6. 更新 / 删除 / 计数 / 存在性
ddd::of('corp/users')->id(5)->update(['nick_name' => '新名'])->then->persist();
ddd::of('corp/users')->id(5)->then->delete();
ddd::of('corp/users')->active()->then->count();
ddd::of('corp/users')->findUnique(['email' => 'a@b.com'])->then->exists();

// 7. 配置继承（base）：基于 corp/users 派生 vip 用户集合，复用其全部配置
ddd::define('corp/vip/users', [
    'base'   => 'corp/users',                  // 继承 corp/users 的 source/rules/relations/...
    'scopes' => ['vip' => ['is_vip', 1]],      // 叠加 vip 范围（父项 scopes 保留；单项置 null 可缩减）
]);
ddd::of('corp/vip/users')->vip()->then->get();   // vip() 来自 base 派生后的 scopes

// 8. 显式定义（类形态）：概念类把配置写在常量里，并用 base 复用父概念（等同示例 7）
class VipUsers extends \ff\ddd\node\collection{
    public const array CONFIG = [
        'base'   => 'corp/users',
        'scopes' => ['vip' => ['is_vip', 1]],
    ];
}
ddd::define('corp/vip2/users', VipUsers::class);   // 注册即映射：概念名 → 节点类
ddd::of('corp/vip2/users')->vip()->then->get();    // vip() 来自 base 派生后的 scopes
```
