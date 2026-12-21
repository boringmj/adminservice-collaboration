<?php

namespace AdminService;

use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use Traversable;

use function array_merge;
use function array_unique;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function is_a;
use function is_callable;
use function is_iterable;
use function method_exists;
use function str_contains;
use function strtolower;

/**
 * 类型表达式解析
 *
 * - 联合类型按分支拆分; 交叉分支的成员以 `&` 连接, 例如 `(A&B)|C` 表示为 `array('A&B','C')`
 * - 只描述分支结构; 空类型与可空 `NULL` 由调用方按各自元数据口径补齐
 *
 * @access public
 * @package AdminService
 * @version 1.0.0
 */
final class TypeExpression {

    /**
     * 将反射类型转为联合分支列表
     *
     * @access public
     * @param ReflectionType|null $type 反射类型
     * @return list<string> 分支列表
     */
    public static function parse(?ReflectionType $type): array {
        if($type===null)
            return array();
        if($type instanceof ReflectionNamedType)
            return array($type->getName());
        if($type instanceof ReflectionIntersectionType) {
            $members=array();
            foreach($type->getTypes() as $member) {
                if($member instanceof ReflectionNamedType)
                    $members[]=$member->getName();
            }
            return $members===array()?array():array(implode('&',$members));
        }
        if($type instanceof ReflectionUnionType) {
            $branches=array();
            foreach($type->getTypes() as $member)
                $branches=array_merge($branches,self::parse($member));
            return array_values(array_unique($branches));
        }
        return array();
    }

    /**
     * 是否为交叉类型分支
     *
     * @access public
     * @param string $branch 分支
     * @return bool
     */
    public static function isIntersection(string $branch): bool {
        return str_contains($branch,'&');
    }

    /**
     * 分支列表中是否包含交叉类型分支
     *
     * @access public
     * @param array<string> $branches 分支列表
     * @return bool
     */
    public static function hasIntersection(array $branches): bool {
        foreach($branches as $branch) {
            if(is_string($branch)&&self::isIntersection($branch))
                return true;
        }
        return false;
    }

    /**
     * 拆出分支内的类型名列表
     *
     * @access public
     * @param string $branch 分支
     * @return list<string> 类型名列表
     */
    public static function members(string $branch): array {
        if($branch==='')
            return array('');
        return self::isIntersection($branch)?explode('&',$branch):array($branch);
    }

    /**
     * 分支列表是否含相对类型名
     *
     * @access public
     * @param array<string> $branches 分支列表
     * @return bool
     */
    public static function hasRelative(array $branches): bool {
        foreach($branches as $branch) {
            foreach(self::members($branch) as $member) {
                if(in_array(strtolower($member),array('self','parent','static'),true))
                    return true;
            }
        }
        return false;
    }

    /**
     * 将 self / parent / static 解析为声明类对应的真实类名
     *
     * @access public
     * @param array<string> $branches 分支列表
     * @param ReflectionClass<object> $declaring 声明类
     * @return list<string> 解析后的分支列表
     */
    public static function resolveRelative(array $branches,ReflectionClass $declaring): array {
        if(!self::hasRelative($branches))
            return $branches;
        $resolved=array();
        foreach($branches as $branch) {
            $members=array();
            foreach(self::members($branch) as $member) {
                $lower=strtolower($member);
                if($lower==='self'||$lower==='static') {
                    $members[]=$declaring->getName();
                    continue;
                }
                if($lower==='parent') {
                    $parent=$declaring->getParentClass();
                    if($parent!==false) {
                        $members[]=$parent->getName();
                        continue;
                    }
                }
                $members[]=$member;
            }
            $resolved[]=implode('&',array_values(array_unique($members)));
        }
        return array_values(array_unique($resolved));
    }

    /**
     * 判断对象是否满足任一分支(交叉分支需满足全部成员)
     *
     * @access public
     * @param object $value 对象
     * @param array<string> $branches 分支列表
     * @return bool
     */
    public static function matchesObject(object $value,array $branches): bool {
        foreach($branches as $branch) {
            $ok=true;
            foreach(self::members($branch) as $member) {
                if($member==='mixed'||$member==='object')
                    continue;
                if($member==='') {
                    $ok=false;
                    break;
                }
                if($member==='iterable') {
                    if(!is_iterable($value)) {
                        $ok=false;
                        break;
                    }
                    continue;
                }
                if($member==='callable') {
                    if(!is_callable($value)) {
                        $ok=false;
                        break;
                    }
                    continue;
                }
                if($member==='NULL'||$member==='null'||!$value instanceof $member) {
                    $ok=false;
                    break;
                }
            }
            if($ok)
                return true;
        }
        return false;
    }

    /**
     * 判断类名是否满足任一分支(交叉分支需满足全部成员)
     *
     * @access public
     * @param class-string $class 类名
     * @param array<string> $branches 分支列表
     * @return bool
     */
    public static function matchesClass(string $class,array $branches): bool {
        foreach($branches as $branch) {
            $ok=true;
            foreach(self::members($branch) as $member) {
                if($member==='mixed'||$member==='object')
                    continue;
                if($member==='') {
                    $ok=false;
                    break;
                }
                if($member==='iterable') {
                    if(!is_a($class,Traversable::class,true)) {
                        $ok=false;
                        break;
                    }
                    continue;
                }
                if($member==='callable') {
                    if(!method_exists($class,'__invoke')) {
                        $ok=false;
                        break;
                    }
                    continue;
                }
                if(!is_a($class,$member,true)) {
                    $ok=false;
                    break;
                }
            }
            if($ok)
                return true;
        }
        return false;
    }

}
