<?php

namespace base\Attribute;

use Attribute;

/**
 * 构造后初始化方法
 *
 * - 标记的方法在对象完成全部注入(属性 / Setter, 含 Deferred)后自动调用
 * - 方法参数按类型自动注入(与构造函数注入一致), 形参上的 `#[Config]` 同样生效
 * - 不接受模式参数; 需要 Proxy / Deferred 的单依赖注入使用 `#[AutowireSetter]`
 *
 * 装配由框架在容器构建期登记, 根构建收尾时统一执行。
 */
#[Attribute(Attribute::TARGET_METHOD)]
final class PostConstruct {

    /**
     * 构造方法
     *
     * 无参数, 避免与带模式的依赖注入注解混淆。
     */
    public function __construct() { }

}
