<?php

namespace Tests\Fixtures;

use base\AbstractUploadFilesForm;
use base\Dto\RequestDtoInterface;

/**
 * 含上传表单的请求对象
 */
final class UploadFormDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param AbstractUploadFilesForm $form 上传表单
     */
    public function __construct(
        public AbstractUploadFilesForm $form
    ) {
    }

}
