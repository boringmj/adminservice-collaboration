<?php

namespace base\Attribute;

use Attribute;

/**
 * 每注入点独立实例
 *
 * - 标记的参数或属性每次解析都创建一个新实例, 不复用容器已登记实例
 * - 新实例不写回容器; 它自己的依赖仍按正常规则解析
 * - 不能与 `#[RequestCacheScope]`、`#[Config]`、代理 / 延迟模式同时使用
 *
 * @access public
 * @package base\Attribute
 * @version 1.0.0
 */
#[Attribute(Attribute::TARGET_PARAMETER|Attribute::TARGET_PROPERTY)]
final class NonShared { }
