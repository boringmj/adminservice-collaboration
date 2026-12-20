<?php

namespace Tests\Fixtures;

use base\AbstractUploadFiles;
use base\Attribute\Source;
use base\Request;
use base\Dto\RequestDtoInterface;

/**
 * 上传字段带参数级数据区的请求对象
 */
final class UploadSourceDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param AbstractUploadFiles $files 上传文件
     */
    public function __construct(
        #[Source(Request::GET_PARAM)]
        public AbstractUploadFiles $files
    ) {
    }

}
