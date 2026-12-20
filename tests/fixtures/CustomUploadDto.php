<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;

/**
 * 使用自定义上传文件集合的请求对象
 */
final class CustomUploadDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param CustomUploadFiles $files 上传文件
     */
    public function __construct(
        public CustomUploadFiles $files
    ) {
    }

}
