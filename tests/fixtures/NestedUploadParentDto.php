<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 含上传字段子对象的请求对象
 */
final class NestedUploadParentDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param NestedUploadChildDto $child 子对象
     */
    public function __construct(
        public NestedUploadChildDto $child
    ) {
    }

}
