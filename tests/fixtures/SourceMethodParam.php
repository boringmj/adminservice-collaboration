<?php

namespace Tests\Fixtures;

use base\Attribute\Source;
use base\Request;

/**
 * 非 DTO 方法参数上的 Source
 */
final class SourceMethodParam {

    /**
     * 测试方法
     *
     * @access public
     * @param string $value 值
     * @return string
     */
    public function run(#[Source(Request::GET_PARAM)] string $value=''): string {
        return $value;
    }

}
