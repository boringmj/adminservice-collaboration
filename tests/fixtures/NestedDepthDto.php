<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 自引用的嵌套 DTO
 */
final class NestedDepthDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param NestedDepthDto|null $child 子节点
     */
    public function __construct(
        public ?NestedDepthDto $child=null
    ) {
    }

}
