<?php

namespace Tests\Fixtures;

/**
 * 返回响应模型 DTO 的控制器 fixture
 */
final class ModelBindingWarmController {

    /**
     * 返回非法响应模型 DTO 声明
     *
     * @access public
     * @return ModelBindingDuplicateMapFromResponseDto
     */
    public function invalid(): ModelBindingDuplicateMapFromResponseDto {
        return new ModelBindingDuplicateMapFromResponseDto();
    }

}
