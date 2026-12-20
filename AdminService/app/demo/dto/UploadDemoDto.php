<?php

namespace app\demo\dto;

use base\AbstractUploadFiles;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoValidationInterface;

/**
 * 上传文件请求 DTO
 *
 * - 演示单字段上传装配与按文件数量校验
 */
final class UploadDemoDto implements RequestDtoInterface,RequestDtoValidationInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param AbstractUploadFiles $file 上传文件
     */
    public function __construct(
        public AbstractUploadFiles $file
    ) {
    }

    /**
     * 校验规则
     *
     * @access public
     * @return array<string,string>
     */
    public static function rules(): array {
        return array('file'=>'required');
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
