<?php

namespace app\demo\dto;

use base\Attribute\DtoArray;
use base\Dto\RequestDtoInterface;

/**
 * 联系人数组请求 DTO
 *
 * - 演示 DTO 数组装配
 */
final class ContactsDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param list<ContactDto> $contacts 联系人列表
     */
    public function __construct(
        #[DtoArray(ContactDto::class)]
        public array $contacts=array()
    ) {
    }

}
