<?php

namespace Tests\Fixtures;

use base\AbstractUploadFiles;
use base\Dto\RequestDtoInterface;

/**
 * 可空上传文件的请求对象
 */
final class NullableUploadDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param AbstractUploadFiles|null $files 上传文件
     */
    public function __construct(
        public ?AbstractUploadFiles $files=null
    ) {
    }

}
