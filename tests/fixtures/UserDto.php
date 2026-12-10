<?php

namespace Tests\Fixtures;

/**
 * 请求 DTO 接口的实现
 */
final class UserDto implements UserDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param int $page 页码
     */
    public function __construct(
        public int $page=0
    ) {
    }

}
