<?php

namespace base;

/**
 * 响应 DTO 契约
 *
 * - 控制器返回实现本接口的实例时, 响应处理器先调用 `toArray()` 再编码
 * - 输出字段由 `toArray()` 决定, 框架不反射导出属性, 避免泄露内部字段
 * - 只识别顶层返回值, 数组或对象内部不递归转换
 */
interface ResponseDtoInterface {

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string|int,mixed>
     */
    public function toArray(): array;

}
