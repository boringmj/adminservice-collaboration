<?php

namespace Tests\Fixtures;

use base\Attribute\Scene;

/**
 * 场景遗漏必填构造参数的控制器方法
 */
final class SceneRequiredMethod {

    /**
     * 测试方法
     *
     * @access public
     * @param SceneRequiredDto $dto 参数
     * @return void
     */
    public function run(#[Scene('update')] SceneRequiredDto $dto): void {
    }

}
