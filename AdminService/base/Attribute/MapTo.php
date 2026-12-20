<?php

namespace base\Attribute;

use Attribute;
use InvalidArgumentException;

use function trim;

/**
 * 请求 DTO 模型属性名映射(构造函数参数级)
 *
 * - 只用于实现 `base\Dto\RequestDtoModelInterface` 的请求 DTO 构造函数参数
 * - DTO 构造参数名仍是字段名; 写入模型时使用注解值作为模型属性名
 * - 空名与首尾空白直接拒绝, 不静默回落到参数名
 */
#[Attribute(Attribute::TARGET_PARAMETER)]
final class MapTo {

    /**
     * 字段名首尾空白集合
     *
     * - 包含 NUL 与换页符, 拒绝所有 PHP 空白字符填充
     * @var string
     */
    private const WHITESPACE=" \t\n\r\v\f\0";

    /**
     * 模型属性名
     * @var string
     */
    private string $field;

    /**
     * 构造方法
     *
     * @access public
     * @param string $field 模型属性名
     * @throws InvalidArgumentException 属性名为空或含首尾空白
     */
    public function __construct(string $field) {
        $trimmed=trim($field,self::WHITESPACE);
        if($trimmed==='')
            throw new InvalidArgumentException('MapTo field must not be empty.');
        if($field!==$trimmed)
            throw new InvalidArgumentException('MapTo field must not have leading or trailing whitespace.');
        $this->field=$field;
    }

    /**
     * 获取模型属性名
     *
     * @access public
     * @return string
     */
    public function getField(): string {
        return $this->field;
    }

}
