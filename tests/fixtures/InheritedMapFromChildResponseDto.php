<?php

namespace Tests\Fixtures;

use base\Dto\ResponseDtoModelInterface;
use base\Dto\ResponseDtoModelTrait;

/**
 * 继承带 MapFrom 构造函数的模型绑定响应 DTO
 */
final class InheritedMapFromChildResponseDto extends InheritedMapFromBaseResponseDto implements ResponseDtoModelInterface {

    use ResponseDtoModelTrait;

}
