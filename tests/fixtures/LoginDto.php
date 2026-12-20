<?php

namespace Tests\Fixtures;

use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoValidationInterface;

/**
 * 带规则校验的登录 DTO
 */
final class LoginDto implements RequestDtoInterface,RequestDtoValidationInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $username 用户名
     * @param string $password 密码
     */
    public function __construct(
        public string $username='',
        public string $password=''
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
            'username'=>'required|min_length:3',
            'password'=>'required|min_length:6'
        );
    }

    /**
     * 自定义消息
     *
     * @access public
     * @return array<string,string>
     */
    public static function messages(): array {
        return array(
            'username.required'=>'用户名不能为空'
        );
    }

}
