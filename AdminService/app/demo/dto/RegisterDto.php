<?php

namespace app\demo\dto;

use base\RequestDtoInterface;

/**
 * 注册请求 DTO
 *
 * - 演示嵌套 DTO 装配
 */
final class RegisterDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param string $username 用户名
     * @param ContactDto $contact 联系人
     */
    public function __construct(
        public string $username='',
        public ContactDto $contact=new ContactDto()
    ) {
    }

}
