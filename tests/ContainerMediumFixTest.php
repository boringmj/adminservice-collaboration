<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\App;
use AdminService\Config\Repository;
use AdminService\Container;
use AdminService\ContainerMetadata;
use base\Attribute\AutowireMode;
use base\Attribute\AutowireProperty;
use base\Attribute\Config as ConfigAttribute;
use base\ConfigInterface;
use ReflectionProperty;

use function count;
use function uniqid;

/**
 * 容器构建栈残留与共享元数据隔离回归测试
 *
 * - 顶层 exec 调用参数解析创建的空构建栈不得残留, 后续顶层调用仍刷新延迟注入任务
 * - 子容器公开 `instance()` 登记配置不得改写父子共享的容器元数据
 */
class ContainerMediumFixTest extends TestCase {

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
     * 连续两次顶层 exec_class_function 第二次仍刷新延迟注入任务
     *
     * @return void
     */
    public function testTopLevelExecClassFunctionFlushesDeferredAfterWarmup(): void {
        $container=new Container();
        $container->exec_class_function(MediumExecWarmupHost::class,'act');
        $consumer=$container->exec_class_function(MediumExecDeferredHost::class,'act');
        $this->assertTrue(isset($consumer->dependency),'前一次顶层调用不应残留空构建栈, 延迟注入应在本次调用后刷新');
    }

    /**
     * 连续两次顶层 exec_function 第二次仍刷新延迟注入任务
     *
     * @return void
     */
    public function testTopLevelExecFunctionFlushesDeferredAfterWarmup(): void {
        $container=new Container();
        $container->exec_function(array(MediumExecWarmupHost::class,'act'));
        $consumer=$container->exec_function(array(MediumExecDeferredHost::class,'act'));
        $this->assertTrue(isset($consumer->dependency),'前一次顶层调用不应残留空构建栈, 延迟注入应在本次调用后刷新');
    }

    /**
     * 子容器公开 instance() 登记配置不改写共享元数据
     *
     * @return void
     */
    public function testChildConfigInstanceDoesNotMutateSharedMetadata(): void {
        $root_dir=test_temp_root().'/medium_container_metadata_'.uniqid('',true);
        $root_config=new Repository(array(
            'app'=>array('debug'=>false),
            'k'=>'root',
            'cache'=>array(
                'path'=>$root_dir.'/root',
                'compile'=>array('enabled'=>true,'mode'=>'always','container'=>true)
            )
        ));
        $child_config=new Repository(array(
            'app'=>array('debug'=>true),
            'k'=>'child',
            'cache'=>array(
                'path'=>$root_dir.'/child',
                'compile'=>array('enabled'=>true,'mode'=>'always','container'=>true)
            )
        ));

        $root=new Container();
        $root->instance(ConfigInterface::class,$root_config);
        $metadata_property=new ReflectionProperty(Container::class,'metadata');
        $metadata_property->setAccessible(true);
        $metadata=$metadata_property->getValue($root);
        $metadata->getClass(MediumMetadataTarget::class);
        $classes_property=new ReflectionProperty(ContainerMetadata::class,'classes');
        $classes_property->setAccessible(true);
        $classes=$classes_property->getValue($metadata);
        $this->assertGreaterThan(0,count($classes),'前置条件: 元数据已加载');

        $child=$root->fork();
        $child->instance(ConfigInterface::class,$child_config);

        $this->assertSame($classes,$classes_property->getValue($metadata),'子容器登记配置不应清空共享类元数据');
        $config_property=new ReflectionProperty(ContainerMetadata::class,'config');
        $config_property->setAccessible(true);
        $this->assertSame($root_config,$config_property->getValue($metadata),'共享元数据必须继续使用根容器配置');

        $probe=fn(#[ConfigAttribute('k')] string $value): string => $value;
        $this->assertSame('root',$root->exec_function($probe));
        $this->assertSame('child',$child->exec_function($probe));
    }

    /**
     * 父容器显式实例覆盖同名闭包绑定时子容器沿用该实例
     *
     * @return void
     */
    public function testChildUsesAncestorExplicitOverrideOfFactoryBinding(): void {
        $parent=new Container();
        $parent->factory(\DateTimeInterface::class,function(): object {
            return new \DateTimeImmutable('2024-01-01');
        });
        $manual=new \DateTimeImmutable('2020-01-01');
        $parent->instance(\DateTimeInterface::class,$manual);
        $this->assertSame($manual,$parent->get(\DateTimeInterface::class),'父容器显式实例应覆盖闭包绑定');

        $child=$parent->fork();
        $this->assertSame($manual,$child->get(\DateTimeInterface::class),'子容器应沿用父容器显式覆盖实例');
    }

}

final class MediumExecWarmupDependency {
}

final class MediumExecWarmupHost {

    public function act(MediumExecWarmupDependency $dependency): void {
    }

}

final class MediumExecDeferredDependency {
}

final class MediumExecDeferredConsumer {

    #[AutowireProperty(MediumExecDeferredDependency::class,mode:AutowireMode::Deferred)]
    public MediumExecDeferredDependency $dependency;

}

final class MediumExecDeferredHost {

    public function act(MediumExecDeferredConsumer $consumer): MediumExecDeferredConsumer {
        return $consumer;
    }

}

final class MediumMetadataTarget {
}
