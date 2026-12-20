<?php

namespace Tests\Fixtures;

use base\AbstractUploadFiles;
use base\Dto\RequestDtoInterface;

/**
 * 上传类型与其他类型组成联合类型的请求对象
 */
final class UploadUnionDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param AbstractUploadFiles|string $files 上传文件
     */
    public function __construct(
        public AbstractUploadFiles|string $files=''
    ) {
    }

}
