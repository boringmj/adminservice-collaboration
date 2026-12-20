<?php

namespace Tests\Fixtures;

use base\Attribute\Source;
use base\Request;
use base\Dto\RequestDtoInterface;

/**
 * 带字段级数据区的嵌套 DTO
 */
final class NestedSourceChildDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $value 值
     */
    public function __construct(
        #[Source(Request::POST_PARAM)]
        public string $value=''
    ) {
    }

}
