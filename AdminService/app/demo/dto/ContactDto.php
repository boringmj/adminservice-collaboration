<?php

namespace app\demo\dto;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoValidationInterface;

/**
 * 联系人请求 DTO
 *
 * - 作为嵌套 DTO 的子对象, 演示嵌套规则与错误键
 */
final class ContactDto implements RequestDtoInterface,RequestDtoValidationInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 姓名
     * @param string $phone 电话
     */
    public function __construct(
        public string $name='',
        public string $phone=''
    ) {
    }

    /**
     * 校验规则
     *
     * @access public
     * @return array<string,string>
     */
    public static function rules(): array {
        return array(
            'name'=>'required|max_length:20',
            'phone'=>'required|phone'
        );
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
