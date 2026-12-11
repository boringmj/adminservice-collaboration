<?php

namespace base\Attribute;

use Attribute;
use InvalidArgumentException;

use function trim;

/**
 * 请求 DTO 校验场景(形参级)
 *
 * - 只用于请求 DTO 形参, 场景名由 DTO 的 `scenes()` 声明
 * - 空名称与首尾空白直接拒绝
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class Scene {

    /**
     * 场景名
     * @var string
     */
    private string $name;

    /**
     * 构造方法
     *
     * @access public
     * @param string $name 场景名
     * @throws InvalidArgumentException 场景名为空或含首尾空白
     */
    public function __construct(string $name) {
        if(trim($name)==='')
            throw new InvalidArgumentException('Scene name must not be empty.');
        if($name!==trim($name))
            throw new InvalidArgumentException('Scene name must not have leading or trailing whitespace.');
        $this->name=$name;
    }

    /**
     * 获取场景名
     *
     * @access public
     * @return string
     */
    public function getName(): string {
        return $this->name;
    }

}
