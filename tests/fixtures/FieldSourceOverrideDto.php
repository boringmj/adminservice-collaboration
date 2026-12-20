<?php

namespace Tests\Fixtures;

use base\Attribute\Source;
use base\Request;
use base\Dto\RequestDtoInterface;

/**
 * 字段级 ALL_PARAM 覆盖类级限制的请求对象
 */
#[Source(Request::GET_PARAM)]
final class FieldSourceOverrideDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $queryOnly 只读查询串
     * @param string $anywhere 沿用 ALL_PARAM
     */
    public function __construct(
        public string $queryOnly='',
        #[Source(Request::ALL_PARAM)]
        public string $anywhere=''
    ) {
    }

}
