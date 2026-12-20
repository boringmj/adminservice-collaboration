<?php

namespace base\Dto;

/**
 * 请求 DTO 契约
 *
 * - 形参类型实现本接口时, 由框架从当前请求数据装配, 不再走容器自动装配
 * - 装配目标为构造函数参数, 参数名即请求键名
 * - 数据区默认按 `param()` 的 `ALL_PARAM` 语义检索, 可用类级 `Source` 注解限定
 * - 构造函数参数不应声明为可变参数
 */
interface RequestDtoInterface {

}
