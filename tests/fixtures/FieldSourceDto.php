<?php

namespace Tests\Fixtures;

use base\Attribute\Source;
use base\Request;
use base\Dto\RequestDtoInterface;

/**
 * 字段级数据区覆盖的请求对象
 */
#[Source(Request::GET_PARAM)]
final class FieldSourceDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $fromGet 只读查询串
     * @param string $fromPost 只读表单体
     */
    public function __construct(
        public string $fromGet='',
        #[Source(Request::POST_PARAM)]
        public string $fromPost=''
    ) {
    }

}
