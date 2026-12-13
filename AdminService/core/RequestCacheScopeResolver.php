<?php

namespace AdminService;

use base\Attribute\RequestCacheScope;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionParameter;
use ReflectionProperty;

use function count;
use function ltrim;
use function preg_match;

/**
 * 请求级缓存作用域解析
 *
 * - 读取注入点上的 `#[RequestCacheScope]`
 * - 未填写作用域时使用声明类完整类名
 * - 匿名类与无声明类的自动解析直接报错
 *
 * @access public
 * @package AdminService
 * @version 1.0.0
 */
final class RequestCacheScopeResolver {

    /**
     * 解析参数上的作用域
     *
     * @access public
     * @param ReflectionParameter $parameter 参数
     * @return string|null 作用域(null = 未标注)
     * @throws InvalidArgumentException 标注重复、作用域非法或无法自动解析
     */
    public static function forParameter(ReflectionParameter $parameter): ?string {
        $attributes=$parameter->getAttributes(RequestCacheScope::class);
        if($attributes===array())
            return null;
        if(count($attributes)>1)
            throw new InvalidArgumentException(
                'RequestCacheScope can only be declared once on parameter "'.$parameter->getName().'".'
            );
        $declaring=$parameter->getDeclaringClass();
        return self::resolve(
            $attributes[0]->newInstance(),
            $declaring,
            'parameter "'.$parameter->getName().'" of class "'.($declaring?->getName()??'unknown').'"'
        );
    }

    /**
     * 解析属性上的作用域
     *
     * @access public
     * @param ReflectionProperty $property 属性
     * @return string|null 作用域(null = 未标注)
     * @throws InvalidArgumentException 标注重复、作用域非法或无法自动解析
     */
    public static function forProperty(ReflectionProperty $property): ?string {
        $attributes=$property->getAttributes(RequestCacheScope::class);
        if($attributes===array())
            return null;
        if(count($attributes)>1)
            throw new InvalidArgumentException(
                'RequestCacheScope can only be declared once on property "'.$property->getName().'".'
            );
        $declaring=$property->getDeclaringClass();
        return self::resolve(
            $attributes[0]->newInstance(),
            $declaring,
            'property "'.$property->getName().'" of class "'.$declaring->getName().'"'
        );
    }

    /**
     * 解析作用域主体
     *
     * @access private
     * @param RequestCacheScope $attribute 注解
     * @param ReflectionClass<object>|null $declaring 声明类
     * @param string $target 注入点描述
     * @return string 已规范化的作用域
     * @throws InvalidArgumentException 无法自动解析或作用域非法
     */
    private static function resolve(RequestCacheScope $attribute,?ReflectionClass $declaring,string $target): string {
        $scope=$attribute->getScope();
        if($scope===null) {
            if($declaring===null)
                throw new InvalidArgumentException(
                    'RequestCacheScope on '.$target.' requires a declaring class; specify the scope explicitly.'
                );
            if($declaring->isAnonymous())
                throw new InvalidArgumentException(
                    'RequestCacheScope on '.$target.' cannot derive a scope from an anonymous class; specify the scope explicitly.'
                );
            $scope=$declaring->getName();
        }
        $scope=ltrim($scope,'\\');
        if($scope===''||preg_match('/[\x00-\x20\x7F:]/',$scope)===1)
            throw new InvalidArgumentException('RequestCacheScope on '.$target.' has an invalid scope.');
        return $scope;
    }

}
