<?php

namespace base\Dto;

use JsonSerializable;

/**
 * 响应 DTO 契约
 *
 * - 实现本接口后由 `json_encode` 按 `jsonSerialize()` 输出, 默认实现见 `ResponseDtoTrait`
 * - 嵌套 DTO 与数组中的 DTO 由 `JsonSerializable` 递归转换
 * - 输出字段由 `toArray()` 决定, 框架不反射导出属性, 避免泄露内部字段
 */
interface ResponseDtoInterface extends JsonSerializable {

    /**
     * 转为可编码的数组
     *
     * @access public
     * @return array<string|int,mixed>
     */
    public function toArray(): array;

    /**
     * 序列化为 `json_encode` 可编码的值
     *
     * @access public
     * @return array<string|int,mixed>
     */
    public function jsonSerialize(): array;

}
