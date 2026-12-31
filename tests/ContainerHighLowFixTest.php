<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Container;
use AdminService\exception\AutowireException;
use base\Attribute\AutowireProperty;
use base\Attribute\AutowireSetter;

/**
 * 容器闭包工厂隔离与 Autowire 内置类型校验回归测试
 *
 * - 子容器不得复用祖先容器的闭包工厂缓存对象
 * - Autowire 显式类注入到仅含内置类型的声明时抛出 AutowireException
 */
class ContainerHighLowFixTest extends TestCase {

    /**
     * 初始化前执行
     * @return void
     */
    public static function setUpBeforeClass(): void {
        load_test_config();
    }

    /**
     * 每个用例使用独立容器
     * @return void
     */
    protected function setUp(): void {
        App::setInstance(new Container());
    }

    /**
     * 子容器按单例闭包的实际实现类名取用时不复用父容器对象
     *
     * @return void
     */
    public function testChildActualClassDoesNotReuseParentSingletonClosure(): void {
        $parent=new Container();
        $count=0;
        $parent->singleton(HighFactoryContract::class,function() use(&$count): object {
            $count++;
            return new HighFactoryImplement();
        });
        $parent_by_contract=$parent->get(HighFactoryContract::class);
        $this->assertSame(1,$count);
        $child=$parent->fork();
        $child_by_class=$child->get(HighFactoryImplement::class);
        $this->assertInstanceOf(HighFactoryImplement::class,$child_by_class);
        $this->assertNotSame($parent_by_contract,$child_by_class);
        $this->assertSame($parent_by_contract,$parent->get(HighFactoryImplement::class));
        $child_by_contract=$child->get(HighFactoryContract::class);
        $this->assertNotSame($parent_by_contract,$child_by_contract);
        $this->assertSame(2,$count);
    }

    /**
     * 子容器按无关接口扫描时不复用父容器 bind 闭包缓存对象
     *
     * @return void
     */
    public function testChildTypeScanDoesNotReuseParentBindClosure(): void {
        $parent=new Container();
        $parent->bind(HighScanContract::class,function(): object {
            return new HighScanImplement();
        });
        $parent_service=$parent->get(HighScanContract::class);
        $child=$parent->fork();
        $consumer=$child->make(HighScanConsumer::class);
        $this->assertInstanceOf(HighScanImplement::class,$consumer->dependency);
        $this->assertNotSame($parent_service,$consumer->dependency);
    }

    /**
     * 多层子容器不回溯任意祖先的闭包缓存对象
     *
     * @return void
     */
    public function testGrandchildDoesNotReuseAncestorClosureCache(): void {
        $root=new Container();
        $count=0;
        $root->singleton(HighNestedContract::class,function() use(&$count): object {
            $count++;
            return new HighNestedImplement();
        });
        $root_service=$root->get(HighNestedContract::class);
        $child=$root->fork();
        $grandchild=$child->fork();
        $by_class=$grandchild->get(HighNestedImplement::class);
        $this->assertInstanceOf(HighNestedImplement::class,$by_class);
        $this->assertNotSame($root_service,$by_class);
        $by_contract=$grandchild->get(HighNestedContract::class);
        $this->assertInstanceOf(HighNestedImplement::class,$by_contract);
        $this->assertNotSame($root_service,$by_contract);
        $this->assertSame(2,$count);
    }

    /**
     * 别名链不绕过闭包缓存隔离
     *
     * @return void
     */
    public function testAliasChainDoesNotReuseParentFactoryCache(): void {
        $parent=new Container();
        $count=0;
        $parent->singleton(HighAliasContract::class,function() use(&$count): object {
            $count++;
            return new HighAliasImplement();
        });
        $parent_service=$parent->get(HighAliasContract::class);
        $child=$parent->fork();
        $child->alias('high.alias.class',HighAliasImplement::class);
        $by_class_alias=$child->get('high.alias.class');
        $this->assertInstanceOf(HighAliasImplement::class,$by_class_alias);
        $this->assertNotSame($parent_service,$by_class_alias);
        $child->alias('high.alias.mid',HighAliasContract::class);
        $child->alias('high.alias.start','high.alias.mid');
        $by_contract_alias=$child->get('high.alias.start');
        $this->assertInstanceOf(HighAliasImplement::class,$by_contract_alias);
        $this->assertNotSame($parent_service,$by_contract_alias);
        $this->assertSame(2,$count);
    }

    /**
     * 交叉类型注入不通过类型扫描复用父容器闭包缓存对象
     *
     * @return void
     */
    public function testIntersectionDoesNotReuseParentClosureCache(): void {
        $parent=new Container();
        $count=0;
        $parent->singleton(HighCrossSeed::class,function() use(&$count): object {
            $count++;
            return new HighCrossImplement();
        });
        $parent_service=$parent->get(HighCrossSeed::class);
        $child=$parent->fork();
        $service=$child->make(HighCrossConsumer::class)->service;
        $this->assertInstanceOf(HighCrossImplement::class,$service);
        $this->assertNotSame($parent_service,$service);
        $this->assertSame($service,$child->get(HighCrossImplement::class));
        $this->assertGreaterThanOrEqual(1,$count);
    }

    /**
     * 祖先显式登记实例与普通类绑定仍按共享语义可见
     *
     * @return void
     */
    public function testAncestorExplicitInstanceAndClassBindingRemainShared(): void {
        $parent=new Container();
        $explicit_class=new HighExplicitImplement();
        $parent->instance(HighExplicitImplement::class,$explicit_class);
        $parent->instance(HighExplicitContract::class,$explicit_class);
        $parent->bind(HighBoundContract::class,HighBoundImplement::class);
        $parent_bound=$parent->get(HighBoundContract::class);
        $child=$parent->fork();
        $this->assertSame($explicit_class,$child->get(HighExplicitImplement::class));
        $this->assertSame($explicit_class,$child->get(HighExplicitContract::class));
        $this->assertSame($parent_bound,$child->get(HighBoundContract::class));
    }

    /**
     * 父容器闭包解析后显式登记的实现类实例仍向子容器共享
     *
     * @return void
     */
    public function testAncestorExplicitInstanceAfterFactoryResolutionIsShared(): void {
        $parent=new Container();
        $parent->singleton(HighOverrideContract::class,function(): object {
            return new HighOverrideImplement();
        });
        $factory_object=$parent->get(HighOverrideContract::class);
        $explicit=new HighOverrideImplement();
        $parent->instance(HighOverrideImplement::class,$explicit);
        $child=$parent->fork();
        $this->assertSame($explicit,$child->get(HighOverrideImplement::class));
        $this->assertNotSame($factory_object,$child->get(HighOverrideContract::class));
    }

    /**
     * 显式类注入到 int 属性时抛 AutowireException 且带参数与类
     *
     * @return void
     */
    public function testExplicitClassToIntPropertyThrowsAutowireException(): void {
        $container=new Container();
        try {
            $container->make(LowIntPropertyTarget::class);
            $this->fail('显式类注入到 int 属性时应抛 AutowireException');
        } catch(AutowireException $e) {
            $this->assertStringContainsString('value',$e->getMessage());
            $this->assertStringContainsString(LowIntPropertyTarget::class,$e->getMessage());
        }
    }

    /**
     * 显式类注入到 int Setter 形参时抛 AutowireException
     *
     * @return void
     */
    public function testExplicitClassToIntSetterThrowsAutowireException(): void {
        $container=new Container();
        try {
            $container->make(LowIntSetterTarget::class);
            $this->fail('显式类注入到 int 形参时应抛 AutowireException');
        } catch(AutowireException $e) {
            $this->assertStringContainsString('value',$e->getMessage());
            $this->assertStringContainsString(LowIntSetterTarget::class,$e->getMessage());
        }
    }

    /**
     * 显式类注入到可空内置类型、内置联合类型与非 Traversable 的 iterable 时均抛异常
     *
     * @return void
     */
    public function testExplicitClassToBuiltinDeclarationsThrowsAutowireException(): void {
        $container=new Container();
        foreach(array(
            LowNullableIntTarget::class,
            LowUnionBuiltinTarget::class,
            LowIterableIncompatibleTarget::class,
        ) as $target) {
            try {
                $container->make($target);
                $this->fail($target.' 应抛 AutowireException');
            } catch(AutowireException $e) {
                $this->assertStringContainsString($target,$e->getMessage());
            }
        }
    }

    /**
     * mixed、object、未声明类型、兼容联合与 Traversable 的 iterable 仍可注入
     *
     * @return void
     */
    public function testExplicitClassCompatibleDeclarationsRemainInjectable(): void {
        $container=new Container();
        $mixed=$container->make(LowMixedTarget::class);
        $this->assertInstanceOf(LowExplicitClass::class,$mixed->value);
        $object=$container->make(LowObjectTarget::class);
        $this->assertInstanceOf(LowExplicitClass::class,$object->value);
        $untyped=$container->make(LowUntypedTarget::class);
        $this->assertInstanceOf(LowExplicitClass::class,$untyped->value);
        $union=$container->make(LowCompatibleUnionTarget::class);
        $this->assertInstanceOf(LowExplicitClass::class,$union->value);
        $iterable=$container->make(LowIterableCompatibleTarget::class);
        $this->assertInstanceOf(LowIterableClass::class,$iterable->value);
    }

}

interface HighFactoryContract {
}

interface HighUnrelatedContract {
}

class HighFactoryImplement implements HighFactoryContract,HighUnrelatedContract {
}

interface HighScanContract {
}

interface HighScanUnrelatedContract {
}

class HighScanImplement implements HighScanContract,HighScanUnrelatedContract {
}

final class HighScanConsumer {
    public function __construct(public HighScanUnrelatedContract $dependency) {
    }
}

interface HighNestedContract {
}

class HighNestedImplement implements HighNestedContract {
}

interface HighAliasContract {
}

class HighAliasImplement implements HighAliasContract {
}

interface HighCrossFirst {
}

interface HighCrossSecond {
}

interface HighCrossSeed {
}

class HighCrossImplement implements HighCrossFirst,HighCrossSecond,HighCrossSeed {
}

final class HighCrossConsumer {
    public function __construct(public HighCrossFirst&HighCrossSecond $service) {
    }
}

interface HighExplicitContract {
}

class HighExplicitImplement implements HighExplicitContract {
}

interface HighBoundContract {
}

class HighBoundImplement implements HighBoundContract {
}

interface HighOverrideContract {
}

class HighOverrideImplement implements HighOverrideContract {
}

class LowExplicitClass {
}

class LowIterableClass implements \IteratorAggregate {
    public function getIterator(): \Traversable {
        return new \ArrayIterator(array());
    }
}

final class LowIntPropertyTarget {
    #[AutowireProperty(LowExplicitClass::class)]
    public int $value;
}

final class LowIntSetterTarget {
    public int $value=0;

    #[AutowireSetter(LowExplicitClass::class)]
    public function setValue(int $value): void {
        $this->value=$value;
    }
}

final class LowNullableIntTarget {
    #[AutowireProperty(LowExplicitClass::class)]
    public ?int $value=null;
}

final class LowUnionBuiltinTarget {
    #[AutowireProperty(LowExplicitClass::class)]
    public int|string $value=0;
}

final class LowIterableIncompatibleTarget {
    #[AutowireProperty(LowExplicitClass::class)]
    public iterable $value=array();
}

final class LowMixedTarget {
    #[AutowireProperty(LowExplicitClass::class)]
    public mixed $value=null;
}

final class LowObjectTarget {
    #[AutowireProperty(LowExplicitClass::class)]
    public ?object $value=null;
}

final class LowUntypedTarget {
    #[AutowireProperty(LowExplicitClass::class)]
    public $value=null;
}

final class LowCompatibleUnionTarget {
    #[AutowireProperty(LowExplicitClass::class)]
    public LowExplicitClass|int $value=0;
}

final class LowIterableCompatibleTarget {
    #[AutowireProperty(LowIterableClass::class)]
    public iterable $value=array();
}
