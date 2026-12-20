<?php

namespace Tests\Fixtures;

use base\AbstractUploadFiles;
use base\Dto\RequestDtoInterface;

/**
 * 嵌套 DTO 中的上传字段
 */
final class NestedUploadChildDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param AbstractUploadFiles $files 上传文件
     */
    public function __construct(
        public AbstractUploadFiles $files
    ) {
    }

}
