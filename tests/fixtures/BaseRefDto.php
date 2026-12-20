<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 构造函数带 self 参数的基类 DTO
 */
class BaseRefDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param self|null $ref 同类引用
     */
    public function __construct(
        public ?self $ref=null
    ) {
    }

}
