<?php

namespace Tests\Fixtures;

use base\Attribute\Scene;

/**
 * 非 DTO 方法参数上的 Scene
 */
final class SceneMethodParam {

    /**
     * 测试方法
     *
     * @access public
     * @param string $value 值
     * @return string
     */
    public function run(#[Scene('create')] string $value=''): string {
        return $value;
    }

}
