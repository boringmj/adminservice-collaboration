<?php

namespace Tests\Fixtures;

use base\AbstractUploadFiles;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoValidationInterface;

/**
 * 含单字段上传文件的请求对象
 */
final class UploadDto implements RequestDtoInterface,RequestDtoValidationInterface {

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

    /**
     * 校验规则
     *
     * @access public
     * @return array<string,string>
     */
    public static function rules(): array {
        return array('files'=>'required');
    }

    /**
     * 自定义消息
     *
     * @access public
     * @return array<string,string>
     */
    public static function messages(): array {
        return array();
    }

}
