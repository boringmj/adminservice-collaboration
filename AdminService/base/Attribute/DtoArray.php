<?php

namespace base\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * 请求 DTO 对象数组声明(构造函数参数级)
 *
 * - 只用于请求 DTO 的构造函数参数, 参数类型必须是 `array`
 * - 元素类必须是具体且可实例化的请求 DTO 类
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class DtoArray {

    /**
     * 元素类名
     * @var string
     */
    private string $class;

    /**
     * 构造方法
     *
     * @access public
     * @param string $class 元素类名
     * @throws InvalidArgumentException 类名为空
     */
    public function __construct(string $class) {
        if($class==='')
            throw new InvalidArgumentException('DtoArray class must not be empty.');
        $this->class=$class;
    }

    /**
     * 获取元素类名
     *
     * @access public
     * @return string
     */
    public function getClass(): string {
        return $this->class;
    }

}
