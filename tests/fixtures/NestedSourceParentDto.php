<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 含带字段级数据区子对象的请求对象
 */
final class NestedSourceParentDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param NestedSourceChildDto $child 子对象
     */
    public function __construct(
        public NestedSourceChildDto $child=new NestedSourceChildDto()
    ) {
    }

}
