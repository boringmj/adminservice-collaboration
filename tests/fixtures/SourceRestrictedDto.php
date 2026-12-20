<?php

namespace Tests\Fixtures;

use base\Attribute\Source;
use base\Request;
use base\Dto\RequestDtoInterface;

/**
 * 只从查询串读取的 DTO
 */
#[Source(Request::GET_PARAM)]
final class SourceRestrictedDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param int $page 页码
     */
    public function __construct(
        public int $page=1
    ) {
    }

}
