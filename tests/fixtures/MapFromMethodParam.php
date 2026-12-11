<?php

namespace Tests\Fixtures;

use base\Attribute\MapFrom;

/**
 * 非 DTO 方法参数上的 MapFrom
 */
final class MapFromMethodParam {

    /**
     * 测试方法
     *
     * @access public
     * @param int $id 标识
     * @return int
     */
    public function run(#[MapFrom('id')] int $id=0): int {
        return $id;
    }

}
