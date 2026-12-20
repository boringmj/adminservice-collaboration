<?php

namespace base\Dto;

/**
 * 响应 DTO 序列化默认实现
 *
 * - `jsonSerialize()` 转发到 `toArray()`
 * - 实现类 `use` 本 trait 即可同时满足 `JsonSerializable` 契约
 */
trait ResponseDtoTrait {

    /**
     * 按 `toArray()` 输出
     *
     * @access public
     * @return array<string|int,mixed>
     */
    public function jsonSerialize(): array {
        return $this->toArray();
    }

}
