<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\ArgumentResolver;
use AdminService\Autowire;
use AdminService\ClassFinder;
use AdminService\Container;
use AdminService\ContainerMetadata;
use AdminService\Exception;
use AdminService\HttpRequest;
use AdminService\ReflectionCache;
use AdminService\TypeExpression;
use AdminService\exception\AutowireException;
use base\Attribute\AutowireProperty;
use base\Attribute\AutowireSetter;
use base\Attribute\NonShared;
use base\Attribute\PostConstruct;
use base\Attribute\Scene;
use base\Dto\RequestDtoInterface;
use base\Dto\RequestDtoSceneValidationInterface;
use base\Request;
use ReflectionMethod;

/**
 * 交叉类型与 DNF 类型解析测试
 */
class TypeExpressionTest extends TestCase {

    /**
     * 每个用例前复位配置
     *
     * @access protected
     * @return void
     */
    protected function setUp(): void {
        load_test_config();
    }

    /**
     * 测试: ClassFinder 按 AND 语义查找同时满足接口与父类约束的实现
     *
     * @access public
     * @return void
     */
    public function testClassFinderMatchesAllIntersectionMembers(): void {
        $finder=new ClassFinder();
        $this->assertSame(
            TypeExprBoth::class,
            $finder->getFirstInstantiableClass(array(
                TypeExprA::class.'&'.TypeExprB::class
            ))
        );
        $this->assertSame(
            TypeExprChild::class,
            $finder->getFirstInstantiableClass(array(
                TypeExprParent::class.'&'.TypeExprA::class
            ))
        );
    }

    /**
     * 测试: ClassFinder 不接受只满足部分交叉成员的实现
     *
     * @access public
     * @return void
     */
    public function testClassFinderRejectsPartialIntersectionImplementation(): void {
        $finder=new ClassFinder();
        $this->assertNull($finder->getFirstInstantiableClass(array(
            TypeExprNoImplA::class.'&'.TypeExprNoImplB::class
        )));
    }

    /**
     * 测试: DNF 分支按声明顺序选择, 交叉分支无实现时回退到后续分支
     *
     * @access public
     * @return void
     */
    public function testClassFinderUsesDnfBranchOrderAndFallback(): void {
        $finder=new ClassFinder();
        $this->assertSame(
            TypeExprFallback::class,
            $finder->getFirstInstantiableClass(array(
                TypeExprNoImplA::class.'&'.TypeExprNoImplB::class,
                TypeExprFallback::class
            ))
        );
        $this->assertSame(
            TypeExprFallback::class,
            $finder->getFirstInstantiableClass(array(
                TypeExprFallback::class,
                TypeExprA::class.'&'.TypeExprB::class
            ))
        );
        $this->assertSame(
            TypeExprBoth::class,
            $finder->getFirstInstantiableClass(array(
                TypeExprA::class.'&'.TypeExprB::class,
                TypeExprFallback::class
            ))
        );
    }

    /**
     * 测试: 交叉类型查找结果命中反射缓存后不再全量扫描
     *
     * @access public
     * @return void
     */
    public function testIntersectionLookupCachesPositiveResult(): void {
        $finder=new ClassFinder();
        $arm=TypeExprCacheA::class.'&'.TypeExprCacheB::class;
        $this->assertSame(TypeExprCacheImpl::class,$finder->getFirstInstantiableClass(array($arm)));
        $scans=$finder->scanCount();
        $this->assertGreaterThan(0,$scans);
        $this->assertSame(TypeExprCacheImpl::class,$finder->getFirstInstantiableClass(array($arm)));
        $this->assertSame($scans,$finder->scanCount());
    }

    /**
     * 测试: 交叉类型否定结果不缓存, 后续声明的实现可立即找到
     *
     * @access public
     * @return void
     */
    public function testIntersectionNegativeResultIsNotCached(): void {
        $finder=new ClassFinder();
        $arm=TypeExprLazyA::class.'&'.TypeExprLazyB::class;
        $this->assertNull($finder->getFirstInstantiableClass(array($arm)));
        eval('namespace Tests; class TypeExprLazyImpl implements TypeExprLazyA,TypeExprLazyB {}');
        $this->assertSame(TypeExprLazyImpl::class,$finder->getFirstInstantiableClass(array($arm)));
    }

    /**
     * 测试: 构造、属性、Setter 与构造后初始化均支持交叉类型注入
     *
     * @access public
     * @return void
     */
    public function testContainerInjectsIntersectionMembers(): void {
        $container=new Container();
        $constructed=$container->make(TypeExprConstructorConsumer::class);
        $this->assertInstanceOf(TypeExprBoth::class,$constructed->dep);

        $properties=$container->make(TypeExprPropertyConsumer::class);
        $this->assertInstanceOf(TypeExprBoth::class,$properties->dep);

        $setter=$container->make(TypeExprSetterConsumer::class);
        $this->assertInstanceOf(TypeExprBoth::class,$setter->dep);

        $initialized=$container->make(TypeExprInitConsumer::class);
        $this->assertInstanceOf(TypeExprBoth::class,$initialized->dep);

        $standalone=new TypeExprStandaloneConsumer();
        (new Autowire(new ReflectionCache()))->autowire($standalone);
        $this->assertInstanceOf(TypeExprStandaloneBoth::class,$standalone->dep);
    }

    /**
     * 测试: 类型表达式按类名匹配 iterable 与 callable
     *
     * @access public
     * @return void
     */
    public function testTypeExpressionMatchesBuiltinBranchesByClass(): void {
        $this->assertTrue(TypeExpression::matchesClass(TypeExprIterableClass::class,array('iterable')));
        $this->assertTrue(TypeExpression::matchesClass(TypeExprInvokableClass::class,array('callable')));
        $this->assertFalse(TypeExpression::matchesClass(TypeExprBoth::class,array('iterable')));
        $this->assertFalse(TypeExpression::matchesClass(TypeExprBoth::class,array('callable')));
    }

    /**
     * 测试: 交叉类型缺少可实例化实现时错误信息保留声明类型
     *
     * @access public
     * @return void
     */
    public function testMissingIntersectionImplementationReportsType(): void {
        $container=new Container();
        try {
            $container->make(TypeExprMissingConsumer::class);
            $this->fail('缺少交叉类型实现时应抛出异常');
        } catch(Exception $e) {
            $this->assertStringContainsString('Tests\TypeExprNoImplA&Tests\TypeExprNoImplB',$e->getMessage());
        }
    }

    /**
     * 测试: 显式类名必须同时满足交叉类型全部成员
     *
     * @access public
     * @return void
     */
    public function testExplicitClassMustSatisfyIntersection(): void {
        $container=new Container();
        $matched=$container->make(TypeExprExplicitMatchedConsumer::class);
        $this->assertInstanceOf(TypeExprBoth::class,$matched->dep);

        $this->expectException(AutowireException::class);
        $this->expectExceptionMessage('is not compatible');
        $container->make(TypeExprExplicitMismatchedConsumer::class);
    }

    /**
     * 测试: 显式类名满足 DNF 的普通分支时允许注入
     *
     * @access public
     * @return void
     */
    public function testExplicitClassMatchesDnfBranch(): void {
        $container=new Container();
        $matched=$container->make(TypeExprExplicitDnfMatchedConsumer::class);
        $this->assertInstanceOf(TypeExprFallback::class,$matched->dep);

        $this->expectException(AutowireException::class);
        $this->expectExceptionMessage('is not compatible');
        $container->make(TypeExprExplicitDnfMismatchedConsumer::class);
    }

    /**
     * 测试: NonShared 交叉类型每次注入独立实例并拒绝成员闭包绑定
     *
     * @access public
     * @return void
     */
    public function testNonSharedIntersectionInjection(): void {
        $container=new Container();
        $first=$container->fresh(TypeExprNonSharedConsumer::class);
        $second=$container->fresh(TypeExprNonSharedConsumer::class);
        $this->assertInstanceOf(TypeExprBoth::class,$first->dep);
        $this->assertInstanceOf(TypeExprBoth::class,$second->dep);
        $this->assertNotSame($first->dep,$second->dep);

        $factory=new Container();
        $factory->factory(TypeExprA::class,function(): object {
            return new TypeExprBoth();
        });
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('NonShared cannot be used with closure binding');
        $factory->make(TypeExprNonSharedConsumer::class);
    }

    /**
     * 测试: 已登记实例满足交叉类型时优先复用
     *
     * @access public
     * @return void
     */
    public function testRegisteredInstanceSatisfyingIntersectionIsReused(): void {
        $both=new TypeExprBoth();
        $by_interface=new Container();
        $by_interface->instance(TypeExprA::class,$both);
        $this->assertSame($both,$by_interface->make(TypeExprConstructorConsumer::class)->dep);

        $by_class=new Container();
        $by_class->instance(TypeExprBoth::class,$both);
        $this->assertSame($both,$by_class->make(TypeExprConstructorConsumer::class)->dep);

        $overridden=new Container();
        $overridden->bind(TypeExprA::class,TypeExprOnlyA::class);
        $overridden->instance(TypeExprA::class,$both);
        $this->assertSame($both,$overridden->make(TypeExprConstructorConsumer::class)->dep);
    }

    /**
     * 测试: 类绑定与闭包工厂绑定可为交叉类型提供同时满足全部成员的实例
     *
     * @access public
     * @return void
     */
    public function testBindingsSatisfyIntersection(): void {
        $bound=new Container();
        $bound->bind(TypeExprA::class,TypeExprBoth::class);
        $this->assertInstanceOf(TypeExprBoth::class,$bound->make(TypeExprConstructorConsumer::class)->dep);

        $factory=new Container();
        $factory->factory(TypeExprA::class,function(): object {
            return new TypeExprBoth();
        });
        $this->assertInstanceOf(TypeExprBoth::class,$factory->make(TypeExprConstructorConsumer::class)->dep);
    }

    /**
     * 测试: DNF 交叉分支无实现或构造失败时回退到后续分支
     *
     * @access public
     * @return void
     */
    public function testDnfFallsBackWhenIntersectionBranchFails(): void {
        $container=new Container();
        $consumer=$container->make(TypeExprDnfFallbackConsumer::class);
        $this->assertInstanceOf(TypeExprFallback::class,$consumer->dep);

        $broken=$container->make(TypeExprDnfBrokenConsumer::class);
        $this->assertInstanceOf(TypeExprFallback::class,$broken->dep);
    }

    /**
     * 测试: DNF 交叉分支的真实异常不会被当作可回退失败吞掉
     *
     * @access public
     * @return void
     */
    public function testDnfIntersectionRuntimeExceptionPropagates(): void {
        $container=new Container();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('boom');
        $container->make(TypeExprDnfRuntimeExceptionConsumer::class);
    }

    /**
     * 测试: 可空 DNF 无可用分支时使用默认值或 null
     *
     * @access public
     * @return void
     */
    public function testNullableDnfFallsBackToNull(): void {
        $container=new Container();
        $consumer=$container->make(TypeExprNullableDnfConsumer::class);
        $this->assertNull($consumer->dep);
    }

    /**
     * 测试: 控制器方法形参支持交叉类型注入与 DNF 显式参数校验转换
     *
     * @access public
     * @return void
     */
    public function testControllerMethodParameterValidationAndCasting(): void {
        $container=new Container();
        $controller=new TypeExprController();

        $both=new TypeExprBoth();
        $this->assertSame($both,$container->exec_class_function($controller,'acceptDnf',array('value'=>$both)));
        $this->assertSame(5,$container->exec_class_function($controller,'acceptDnf',array('value'=>'5')));
        $this->assertInstanceOf(TypeExprBoth::class,$container->exec_class_function($controller,'inject'));
        $this->assertInstanceOf(TypeExprFallback::class,$container->exec_class_function($controller,'injectDnf'));

        $stringable=new TypeExprStringableBoth();
        $this->assertSame(
            $stringable,
            $container->exec_class_function($controller,'acceptDnfString',array('value'=>$stringable))
        );

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('is not valid');
        $container->exec_class_function($controller,'acceptDnf',array('value'=>new TypeExprOnlyA()));
    }

    /**
     * 测试: 未启用元数据的参数解析器同样按分支解析 DNF 类型
     *
     * @access public
     * @return void
     */
    public function testArgumentResolverWithoutMetadataParsesDnf(): void {
        $resolver=new ArgumentResolver();
        $controller=new TypeExprController();
        $this->assertSame(5,$resolver->call($controller,'acceptDnf',array('value'=>'5')));
        $both=new TypeExprBoth();
        $this->assertSame($both,$resolver->call($controller,'acceptDnf',array('value'=>$both)));
    }

    /**
     * 测试: 元数据保留交叉类型分支与 DNF 分支结构
     *
     * @access public
     * @return void
     */
    public function testMetadataStoresIntersectionAndDnfBranches(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $params=$metadata->constructorParams(TypeExprMetadataTarget::class);
        $this->assertSame(
            array(TypeExprA::class.'&'.TypeExprB::class,TypeExprFallback::class,'NULL'),
            $params[0]['types']
        );
        $method_params=$metadata->methodParams(new ReflectionMethod(TypeExprMetadataTarget::class,'pure'));
        $this->assertSame(
            array(TypeExprA::class.'&'.TypeExprB::class),
            $method_params[0]['types']
        );
    }

    /**
     * 测试: 请求 DTO 构造参数拒绝交叉类型与包含交叉分支的 DNF 声明
     *
     * @access public
     * @return void
     */
    public function testRequestDtoRejectsIntersectionConstructorParameter(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('must not use intersection types');
        $metadata->constructorParams(TypeExprIntersectionRequestDto::class);
    }

    /**
     * 测试: 控制器形参的 DNF 请求 DTO 分支按顺序匹配并装配
     *
     * @access public
     * @return void
     */
    public function testDnfRequestDtoParameterHydratesMatchingBranch(): void {
        $container=new Container();
        $container->instance(Request::class,new HttpRequest(array(
            'query'=>array('name'=>'alice'),
            'server'=>array()
        )));
        $controller=new TypeExprController();

        $dto=$container->exec_class_function($controller,'acceptDtoDnf');
        $this->assertInstanceOf(TypeExprDnfRequestDto::class,$dto);
        $this->assertSame('alice',$dto->name);

        $dto=$container->exec_class_function($controller,'acceptDtoDnfFallback');
        $this->assertInstanceOf(TypeExprOtherRequestDto::class,$dto);
        $this->assertSame('alice',$dto->name);

        $dto=$container->exec_class_function($controller,'acceptDtoDnfInterfaceFallback');
        $this->assertInstanceOf(TypeExprDnfRequestDto::class,$dto);
        $this->assertSame('alice',$dto->name);
    }

    /**
     * 测试: 交叉分支内请求 DTO 接口仍按具体类要求拒绝
     *
     * @access public
     * @return void
     */
    public function testDnfRequestDtoInterfaceBranchIsRejected(): void {
        $container=new Container();
        $container->instance(Request::class,new HttpRequest(array('server'=>array())));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('must be a concrete class');
        $container->exec_class_function(new TypeExprController(),'acceptDtoInterfaceDnf');
    }

    /**
     * 测试: 场景元数据可从 DNF 分支中识别请求 DTO
     *
     * @access public
     * @return void
     */
    public function testSceneMetadataFindsRequestDtoInDnfBranch(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $params=$metadata->methodParams(new ReflectionMethod(TypeExprController::class,'scenedDnf'));
        $this->assertSame('default',$params[0]['scene']);
    }

    /**
     * 测试: 控制器预热递归校验 DNF 分支中的请求 DTO 构造函数
     *
     * @access public
     * @return void
     */
    public function testWarmRecursesIntoDnfRequestDto(): void {
        $metadata=new ContainerMetadata(new ReflectionCache());
        $result=$metadata->warm(array(TypeExprWarmController::class),array(
            TypeExprWarmController::class=>array('run'=>true)
        ));
        $this->assertContains(TypeExprWarmController::class,$result['failed']);

        $skipped=$metadata->warm(array(TypeExprWarmSkippedController::class),array(
            TypeExprWarmSkippedController::class=>array('run'=>true)
        ));
        $this->assertNotContains(TypeExprWarmSkippedController::class,$skipped['failed']);
    }

}

interface TypeExprA {
}

interface TypeExprB {
}

interface TypeExprNoImplA {
}

interface TypeExprNoImplB {
}

interface TypeExprCacheA {
}

interface TypeExprCacheB {
}

interface TypeExprLazyA {
}

interface TypeExprLazyB {
}

interface TypeExprMarker {
}

class TypeExprParent {
}

class TypeExprBoth implements TypeExprA,TypeExprB {
}

class TypeExprOnlyA implements TypeExprA {
}

class TypeExprChild extends TypeExprParent implements TypeExprA {
}

class TypeExprFallback {
}

class TypeExprCacheImpl implements TypeExprCacheA,TypeExprCacheB {
}

interface TypeExprBrokenA {
}

interface TypeExprBrokenB {
}

final class TypeExprRequiredDependency {

    public function __construct(
        public string $required
    ) {
    }

}

final class TypeExprBrokenImpl implements TypeExprBrokenA,TypeExprBrokenB {

    public function __construct(
        public TypeExprRequiredDependency $dep
    ) {
    }

}

final class TypeExprDnfBrokenConsumer {

    public function __construct(
        public (TypeExprBrokenA&TypeExprBrokenB)|TypeExprFallback $dep
    ) {
    }

}

interface TypeExprRuntimeA {
}

interface TypeExprRuntimeB {
}

final class TypeExprRuntimeImpl implements TypeExprRuntimeA,TypeExprRuntimeB {

    public function __construct() {
        throw new \RuntimeException('boom');
    }

}

final class TypeExprDnfRuntimeExceptionConsumer {

    public function __construct(
        public (TypeExprRuntimeA&TypeExprRuntimeB)|TypeExprFallback $dep
    ) {
    }

}

final class TypeExprExplicitDnfMatchedConsumer {

    #[AutowireProperty(TypeExprFallback::class)]
    public (TypeExprA&TypeExprB)|TypeExprFallback $dep;

}

final class TypeExprExplicitDnfMismatchedConsumer {

    #[AutowireProperty(TypeExprOnlyA::class)]
    public (TypeExprA&TypeExprB)|TypeExprFallback $dep;

}

final class TypeExprNonSharedConsumer {

    public function __construct(
        #[NonShared]
        public TypeExprA&TypeExprB $dep
    ) {
    }

}

final class TypeExprDnfFallbackConsumer {

    public function __construct(
        public (TypeExprNoImplA&TypeExprNoImplB)|TypeExprFallback $dep
    ) {
    }

}

final class TypeExprNullableDnfConsumer {

    public function __construct(
        public (TypeExprNoImplA&TypeExprNoImplB)|null $dep
    ) {
    }

}

final class TypeExprStringableBoth implements TypeExprA,TypeExprB,\Stringable {

    public function __toString(): string {
        return 'stringable';
    }

}

final class TypeExprConstructorConsumer {

    public function __construct(
        public TypeExprA&TypeExprB $dep
    ) {
    }

}

interface TypeExprStandaloneA {
}

final class TypeExprStandaloneBoth implements TypeExprStandaloneA {
}

final class TypeExprStandaloneConsumer {

    #[AutowireProperty]
    public TypeExprStandaloneBoth&TypeExprStandaloneA $dep;

}

final class TypeExprIterableClass implements \IteratorAggregate {

    public function getIterator(): \Traversable {
        return new \ArrayIterator(array());
    }

}

final class TypeExprInvokableClass {

    public function __invoke(): void {
    }

}

final class TypeExprMissingConsumer {

    public function __construct(
        public TypeExprNoImplA&TypeExprNoImplB $dep
    ) {
    }

}

final class TypeExprPropertyConsumer {

    #[AutowireProperty]
    public TypeExprA&TypeExprB $dep;

}

final class TypeExprSetterConsumer {

    public TypeExprA&TypeExprB $dep;

    #[AutowireSetter]
    public function setDep(TypeExprA&TypeExprB $dep): void {
        $this->dep=$dep;
    }

}

final class TypeExprInitConsumer {

    public mixed $dep=null;

    #[PostConstruct]
    public function init(TypeExprA&TypeExprB $dep): void {
        $this->dep=$dep;
    }

}

final class TypeExprExplicitMatchedConsumer {

    #[AutowireProperty(TypeExprBoth::class)]
    public TypeExprA&TypeExprB $dep;

}

final class TypeExprExplicitMismatchedConsumer {

    #[AutowireProperty(TypeExprOnlyA::class)]
    public TypeExprA&TypeExprB $dep;

}

final class TypeExprController {

    public function acceptDnf((TypeExprA&TypeExprB)|int $value): mixed {
        return $value;
    }

    public function acceptDnfString((TypeExprA&TypeExprB)|string $value): mixed {
        return $value;
    }

    public function inject(TypeExprA&TypeExprB $value): mixed {
        return $value;
    }

    public function injectDnf((TypeExprNoImplA&TypeExprNoImplB)|TypeExprFallback $value): mixed {
        return $value;
    }

    public function acceptDtoDnf((TypeExprDnfRequestDto&TypeExprMarker)|string $value): mixed {
        return $value;
    }

    public function acceptDtoDnfFallback((TypeExprUnmatchedRequestDto&TypeExprMarker)|TypeExprOtherRequestDto $value): mixed {
        return $value;
    }

    public function acceptDtoInterfaceDnf((RequestDtoInterface&TypeExprMarker)|string $value): mixed {
        return $value;
    }

    public function acceptDtoDnfInterfaceFallback((RequestDtoInterface&TypeExprMarker)|TypeExprDnfRequestDto $value): mixed {
        return $value;
    }

    public function scenedDnf(
        #[Scene('default')]
        (TypeExprSceneDto&TypeExprMarker)|string $value
    ): mixed {
        return $value;
    }

}

final class TypeExprMetadataTarget {

    public function __construct(
        public (TypeExprA&TypeExprB)|TypeExprFallback|null $value=null
    ) {
    }

    public function pure(TypeExprA&TypeExprB $value): void {
    }

}

final class TypeExprIntersectionRequestDto implements RequestDtoInterface {

    public function __construct(
        public (TypeExprA&TypeExprB)|string $value=''
    ) {
    }

}

final class TypeExprDnfRequestDto implements RequestDtoInterface,TypeExprMarker {

    public function __construct(
        public string $name='World'
    ) {
    }

}

final class TypeExprUnmatchedRequestDto implements RequestDtoInterface {

    public function __construct(
        public string $name='World'
    ) {
    }

}

final class TypeExprOtherRequestDto implements RequestDtoInterface {

    public function __construct(
        public string $name='World'
    ) {
    }

}

final class TypeExprSceneDto implements RequestDtoInterface,RequestDtoSceneValidationInterface,TypeExprMarker {

    public function __construct(
        public string $name='World'
    ) {
    }

    public static function rules(): array {
        return array('name'=>'required');
    }

    public static function messages(): array {
        return array();
    }

    public static function scenes(): array {
        return array('default'=>array('name'));
    }

}

final class TypeExprInvalidNestedDto implements RequestDtoInterface,TypeExprMarker {

    public function __construct(
        public (TypeExprA&TypeExprB)|string $value=''
    ) {
    }

}

final class TypeExprWarmController {

    public function run((TypeExprInvalidNestedDto&TypeExprMarker)|string $value): void {
    }

}

final class TypeExprUnsatisfiedInvalidDto implements RequestDtoInterface {

    public function __construct(
        public (TypeExprA&TypeExprB)|string $value=''
    ) {
    }

}

final class TypeExprWarmSkippedController {

    public function run((TypeExprUnsatisfiedInvalidDto&TypeExprMarker)|string $value): void {
    }

}
