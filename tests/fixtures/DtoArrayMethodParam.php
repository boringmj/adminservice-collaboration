<?php

namespace Tests\Fixtures;

use base\Attribute\DtoArray;

/**
 * 非 DTO 方法参数上的 DtoArray
 */
final class DtoArrayMethodParam {

    /**
     * 测试方法
     *
     * @access public
     * @param array $items 元素列表
     * @return array
     */
    public function run(#[DtoArray(DtoArrayItemDto::class)] array $items=array()): array {
        return $items;
    }

}
