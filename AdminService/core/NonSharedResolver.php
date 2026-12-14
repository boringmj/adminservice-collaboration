<?php

namespace AdminService;

use base\Attribute\NonShared;
use InvalidArgumentException;
use ReflectionParameter;
use ReflectionProperty;

use function count;

/**
 * 非共享注入解析
 *
 * - 读取注入点上的 `#[NonShared]`
 * - 重复标注直接报错; 没有标注时返回 false
 *
 * @access public
 * @package AdminService
 * @version 1.0.0
 */
final class NonSharedResolver {

    /**
     * 参数是否要求独立实例
     *
     * @access public
     * @param ReflectionParameter $parameter 参数
     * @return bool
     * @throws InvalidArgumentException 标注重复
     */
    public static function forParameter(ReflectionParameter $parameter): bool {
        $attributes=$parameter->getAttributes(NonShared::class);
        if($attributes===array())
            return false;
        if(count($attributes)>1)
            throw new InvalidArgumentException(
                'NonShared can only be declared once on parameter "'.$parameter->getName().'".'
            );
        return true;
    }

    /**
     * 属性是否要求独立实例
     *
     * @access public
     * @param ReflectionProperty $property 属性
     * @return bool
     * @throws InvalidArgumentException 标注重复
     */
    public static function forProperty(ReflectionProperty $property): bool {
        $attributes=$property->getAttributes(NonShared::class);
        if($attributes===array())
            return false;
        if(count($attributes)>1)
            throw new InvalidArgumentException(
                'NonShared can only be declared once on property "'.$property->getName().'".'
            );
        return true;
    }

}
