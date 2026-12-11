<?php

namespace app\demo\dto;

use base\RequestDtoInterface;

/**
 * 联系人请求 DTO
 *
 * - 作为嵌套 DTO 的子对象
 */
final class ContactDto implements RequestDtoInterface {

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

}
