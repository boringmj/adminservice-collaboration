<?php

namespace Tests\Fixtures;

use base\Attribute\Scene;
use base\Dto\RequestDtoInterface;

/**
 * 构造函数参数上的 Scene
 */
final class SceneConstructorParamDto implements RequestDtoInterface {

    /**
     * 构造方法
     *
     * @access public
     * @param NestedUserDto $user 用户
     */
    public function __construct(
        #[Scene('create')]
        public NestedUserDto $user=new NestedUserDto()
    ) {
    }

}
