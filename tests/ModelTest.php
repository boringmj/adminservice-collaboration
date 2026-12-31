<?php

namespace Tests;

use PDOException;
use PHPUnit\Framework\TestCase;

use base\Database\Connection\PdoConnectionManager;
use base\Database\Connection\PdoConnectionPool;
use base\Database\Connection\PdoConnectionSession;
use base\Database\Db;
use base\Database\Exception\QueryException;
use base\Database\Sql\Dialect\MysqlDialect;
use base\Orm\Exception\OrmException;
use base\Orm\ModelCollection;
use base\Orm\Paginator;
use Tests\Fixtures\Document;
use Tests\Fixtures\Post;
use Tests\Fixtures\SystemInfo;
use Tests\Fixtures\User;
use Tests\Fixtures\FakePdo;

/**
 * ORM 测试
 *
 * - 验证 Model + ModelQueryBuilder + ModelCollection 的查询/映射/CRUD
 */
class ModelTest extends TestCase {

    private FakePdo $pdo;

    /**
     * 每个测试前注入 FakePdo 数据库入口
     * @return void
     */
    protected function setUp(): void {
        $this->pdo=new FakePdo();
        User::setDb($this->createDb($this->pdo));
        SystemInfo::setDb($this->createDb($this->pdo));
        Post::setDb($this->createDb($this->pdo));
        Document::setDb($this->createDb($this->pdo));
    }

    /**
     * 每个测试后清理, 避免污染
     * @return void
     */
    protected function tearDown(): void {
        User::setDb(null);
        SystemInfo::setDb(null);
        Post::setDb(null);
        Document::setDb(null);
    }

    /**
     * 创建基于 FakePdo 的数据库入口
     *
     * @access private
     * @param FakePdo $pdo 假连接
     * @return Db
     */
    private function createDb(FakePdo $pdo): Db {
        $factory=function() use ($pdo) {
            return new PdoConnectionSession($pdo,new MysqlDialect());
        };
        $manager=new PdoConnectionManager(new PdoConnectionPool($factory),$factory);
        return new Db($manager);
    }

    /**
     * 测试查询返回模型集合
     * @return void
     */
    public function testQueryReturnsCollection(): void {
        $this->pdo->selectRows=[
            ['id'=>1,'name'=>'张三','age'=>20,'status'=>1],
            ['id'=>2,'name'=>'李四','age'=>21,'status'=>2],
        ];
        $users=User::query()->where('age',18,'>=')->get();
        $this->assertInstanceOf(ModelCollection::class,$users);
        $this->assertCount(2,$users);
        $this->assertInstanceOf(User::class,$users->first());
        $this->assertSame('张三',$users->first()->name);
        $this->assertSame(['张三','李四'],$users->pluck('name'));
        $this->assertSame('SELECT * FROM `users` WHERE `age` >= ?',$this->pdo->executed[0]);
    }

    /**
     * 测试静态链式调用
     * @return void
     */
    public function testStaticChaining(): void {
        $this->pdo->selectRows=[];
        User::where('status',1)->orderBy('id','DESC')->get();
        $this->assertSame(
            'SELECT * FROM `users` WHERE `status` = ? ORDER BY `id` DESC',
            $this->pdo->executed[0]
        );
    }

    /**
     * 测试按主键查找
     * @return void
     */
    public function testFind(): void {
        $this->pdo->selectRows=[['id'=>1,'name'=>'张三','age'=>20,'status'=>1]];
        $user=User::find(1);
        $this->assertInstanceOf(User::class,$user);
        $this->assertSame(1,$user->getKey());
        $this->assertSame('SELECT * FROM `users` WHERE `id` = ? LIMIT 1',$this->pdo->executed[0]);
    }

    /**
     * 测试查找不存在返回 null
     * @return void
     */
    public function testFindReturnsNull(): void {
        $this->pdo->selectRows=[];
        $this->assertNull(User::find(999));
    }

    /**
     * 测试统计数量
     * @return void
     */
    public function testCount(): void {
        $this->pdo->selectRows=[['__count'=>3]];
        $this->assertSame(3,User::query()->where('status',1)->count());
    }

    /**
     * 测试分组统计返回分组数(每组一行, 不取首组行数)
     * @return void
     */
    public function testCountWithGroupBy(): void {
        $this->pdo->selectRows=[['__count'=>5,'status'=>1],['__count'=>7,'status'=>2]];
        $this->assertSame(2,User::query()->group('status')->count());
        $this->assertSame(
            'SELECT COUNT(*) AS `__count`, `status` FROM `users` GROUP BY `status`',
            $this->pdo->executed[0]
        );
    }

    /**
     * 测试创建记录
     * @return void
     */
    public function testCreate(): void {
        $this->pdo->affectedRows=1;
        $user=User::create(['name'=>'张三','age'=>20,'status'=>1]);
        $this->assertInstanceOf(User::class,$user);
        $this->assertSame('1',$user->getKey());
        $this->assertTrue($user->exists());
        // 白名单字段 + 自动时间戳 + 自增主键
        $this->assertSame('张三',$user->getAttribute('name'));
        $this->assertNotNull($user->created_at);
        $this->assertNotNull($user->updated_at);
        $this->assertSame(
            'INSERT INTO `users` (`name`, `age`, `status`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?)',
            $this->pdo->executed[0]
        );
    }

    /**
     * 显式主键不能被 lastInsertId 覆盖
     * @return void
     */
    public function testCreateKeepsExplicitPrimaryKey(): void {
        $this->pdo->affectedRows=1;
        $document=Document::create(array('uuid'=>'doc-001','title'=>'hello'));
        $this->assertSame('doc-001',$document->getKey());
        $this->assertTrue($document->exists());
        $this->assertSame(
            'INSERT INTO `documents` (`uuid`, `title`) VALUES (?, ?)',
            $this->pdo->executed[0]
        );
    }

    /**
     * create() 写入失败时必须抛异常，不能返回未落库模型
     * @return void
     */
    public function testCreateThrowsWhenSaveFails(): void {
        $this->pdo->error='insert failed';
        try {
            User::create(array('name'=>'张三','age'=>20,'status'=>1));
            $this->fail('create 保存失败应抛出 OrmException');
        } catch(OrmException $e) {
            $this->assertSame('Model create failed.',$e->getMessage());
            $this->assertSame(User::class,$e->getData()['model']??null);
            $this->assertSame('insert failed',$e->getData()['error']??null);
            $previous=$e->getPrevious();
            $this->assertInstanceOf(PDOException::class,$previous);
            if($previous instanceof PDOException)
                $this->assertSame('insert failed',$previous->getMessage());
        }
    }

    /**
     * 测试创建受 fillable 白名单约束
     * @return void
     */
    public function testCreateRespectsFillable(): void {
        $this->pdo->affectedRows=1;
        $user=User::create(['name'=>'张三','age'=>20,'status'=>1,'secret'=>'x']);
        $this->assertNull($user->secret);
        // 非白名单字段未设置, 白名单字段已设置
        $this->assertArrayNotHasKey('secret',$user->getAttributes());
        $this->assertSame('张三',$user->getAttribute('name'));
        $this->assertSame(20,$user->getAttribute('age'));
        $this->assertSame(1,$user->getAttribute('status'));
    }

    /**
     * 测试实例保存(更新已存在记录, 仅更新变更字段)
     * @return void
     */
    public function testSaveUpdate(): void {
        $this->pdo->selectRows=[['id'=>1,'name'=>'张三','age'=>20,'status'=>1]];
        $user=User::find(1);
        $this->pdo->affectedRows=1;
        $user->name='李四';
        $this->assertTrue($user->save());
        // 脏检查: 仅变更的 name + 刷新的 updated_at 进入 UPDATE
        $this->assertSame(
            'UPDATE `users` SET `name` = ?, `updated_at` = ? WHERE `id` = ?',
            $this->pdo->executed[1]
        );
    }

    /**
     * 测试实例 update() 批量赋值并保存(Eloquent 风格)
     * @return void
     */
    public function testInstanceUpdate(): void {
        $this->pdo->selectRows=[['id'=>1,'name'=>'张三','age'=>20,'status'=>1]];
        $user=User::find(1);
        $this->pdo->affectedRows=1;
        $this->assertTrue($user->update(array('age'=>30,'name'=>'李四')));
        // fill + save: 变更字段 + 刷新的 updated_at 进入 UPDATE
        $this->assertSame(
            'UPDATE `users` SET `name` = ?, `age` = ?, `updated_at` = ? WHERE `id` = ?',
            $this->pdo->executed[1]
        );
        // 属性已原地更新
        $this->assertSame(30,$user->age);
        $this->assertSame('李四',$user->name);
    }

    /**
     * 测试实例保存无变更时不发查询(不刷新 updated_at)
     * @return void
     */
    public function testSaveNoChangesNoUpdate(): void {
        $this->pdo->selectRows=[['id'=>1,'name'=>'张三','age'=>20,'status'=>1,'updated_at'=>'2025-01-01 00:00:00']];
        $user=User::find(1);
        $this->assertTrue($user->save());
        // 只有一次 find 查询, 无 UPDATE
        $this->assertCount(1,$this->pdo->executed);
    }

    /**
     * 测试实例更新 0 行受影响时返回 false 并回滚内存刷新
     * @return void
     */
    public function testSaveUpdateZeroAffectedReturnsFalse(): void {
        $this->pdo->selectRows=[['id'=>1,'name'=>'张三','age'=>20,'status'=>1]];
        $user=User::find(1);
        $this->pdo->affectedRows=0;
        $user->name='李四';
        $this->assertFalse($user->save());
        // updated_at 刷新回滚, 用户脏改保留(可重试)
        $this->assertNull($user->getAttribute('updated_at'));
        $this->assertSame('李四',$user->getAttribute('name'));
        // 脏字段未清, 再次保存仍会发出 UPDATE
        $this->pdo->affectedRows=1;
        $this->assertTrue($user->save());
        $this->assertCount(3,$this->pdo->executed);
    }

    /**
     * 测试属性访问不会误调用非关系方法
     * @return void
     */
    public function testGetDoesNotInvokeNonRelationMethod(): void {
        $model=new class extends \base\Orm\Model {
            public static bool $called=false;
            public function fullName() {
                self::$called=true;
                return 'x';
            }
        };
        // 非关系方法不作为属性触发, 回落 attributes
        $this->assertNull($model->fullName);
        $this->assertFalse($model::$called);
    }

    /**
     * 测试实例删除
     * @return void
     */
    public function testDelete(): void {
        $this->pdo->selectRows=[['id'=>1,'name'=>'张三','age'=>20,'status'=>1]];
        $user=User::find(1);
        $this->pdo->affectedRows=1;
        $this->assertTrue($user->delete());
        $this->assertFalse($user->exists());
        $this->assertSame('DELETE FROM `users` WHERE `id` = ?',$this->pdo->executed[1]);
    }

    /**
     * 测试批量更新无 where 被禁止(全表保护)
     * @return void
     */
    public function testBulkUpdateWithoutWhereThrows(): void {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('must have where condition');
        User::query()->update(array('name'=>'x'));
    }

    /**
     * 测试批量删除无 where 被禁止(全表保护)
     * @return void
     */
    public function testBulkDeleteWithoutWhereThrows(): void {
        $this->expectException(QueryException::class);
        User::query()->delete();
    }

    /**
     * 测试软删除模型的批量删除仍需显式 where
     *
     * - 软删过滤是自动附加的内部条件, 不能替代用户显式 where
     * - 否则软删过滤会成为唯一条件, 批量删除会命中所有未软删记录
     *
     * @return void
     */
    public function testSoftDeleteModelBulkDeleteWithoutWhereThrows(): void {
        $this->expectException(QueryException::class);
        Post::query()->delete();
    }

    /**
     * 测试 onlyTrashed 物理清空仍需显式 where
     * @return void
     */
    public function testOnlyTrashedForceDeleteWithoutWhereThrows(): void {
        $this->expectException(QueryException::class);
        Post::onlyTrashed()->forceDelete();
    }

    /**
     * 测试单字段值与字段列表
     * @return void
     */
    public function testValueAndPluck(): void {
        $this->pdo->selectRows=[['id'=>1,'name'=>'张三','age'=>20,'status'=>1]];
        $this->assertSame('张三',User::query()->where('id',1)->value('name'));
        $this->pdo->selectRows=[['name'=>'a'],['name'=>'b']];
        $this->assertSame(['a','b'],User::query()->pluck('name'));
    }

    /**
     * 测试限定名的 value/pluck 按列段取属性
     * @return void
     */
    public function testValueAndPluckWithQualifiedField(): void {
        $this->pdo->selectRows=[['id'=>1,'name'=>'张三']];
        $this->assertSame('张三',User::query()->where('id',1)->value('users.name'));
        $this->pdo->selectRows=[['name'=>'a'],['name'=>'b']];
        $this->assertSame(['a','b'],User::query()->pluck('users.name'));
    }

    /**
     * 测试集合遍历/映射/过滤
     * @return void
     */
    public function testCollectionEachMapFilter(): void {
        $this->pdo->selectRows=[
            ['id'=>1,'name'=>'张三','age'=>20,'status'=>1],
            ['id'=>2,'name'=>'李四','age'=>21,'status'=>1],
            ['id'=>3,'name'=>'王五','age'=>22,'status'=>1],
        ];
        $users=User::query()->get();
        // each 遍历并返回自身
        $names=[];
        $ret=$users->each(function($m) use (&$names) {
            $names[]=$m->name;
        });
        $this->assertSame($users,$ret);
        $this->assertSame(['张三','李四','王五'],$names);
        // map 变换生成新集合
        $mapped=$users->map(function($m) {
            return $m->name;
        });
        $this->assertSame(['张三','李四','王五'],$mapped->all());
        // filter 过滤生成新集合
        $adults=$users->filter(function($m) {
            return $m->age>=21;
        });
        $this->assertCount(2,$adults);
        $this->assertSame('李四',$adults->first()->name);
    }

    /**
     * 测试集合批量更新(单条 SQL, 自动刷 updated_at)
     * @return void
     */
    public function testCollectionUpdate(): void {
        $this->pdo->selectRows=[
            ['id'=>1,'name'=>'张三','age'=>20,'status'=>1],
            ['id'=>2,'name'=>'李四','age'=>21,'status'=>1],
        ];
        $users=User::query()->get();
        $this->pdo->affectedRows=2;
        $this->assertSame(2,$users->update(array('status'=>2)));
        $this->assertSame(
            'UPDATE `users` SET `status` = ?, `updated_at` = ? WHERE `id` IN (?, ?)',
            $this->pdo->executed[1]
        );
    }

    /**
     * 测试集合批量删除(单条 SQL)
     * @return void
     */
    public function testCollectionDelete(): void {
        $this->pdo->selectRows=[
            ['id'=>1,'name'=>'张三','age'=>20,'status'=>1],
            ['id'=>2,'name'=>'李四','age'=>21,'status'=>1],
        ];
        $users=User::query()->get();
        $this->pdo->affectedRows=2;
        $this->assertSame(2,$users->delete());
        $this->assertSame('DELETE FROM `users` WHERE `id` IN (?, ?)',$this->pdo->executed[1]);
    }

    /**
     * 测试集合物理删除(含已软删行, 绕过软删过滤)
     * @return void
     */
    public function testCollectionForceDelete(): void {
        $this->pdo->selectRows=[
            ['id'=>1,'title'=>'a','deleted_at'=>null],
            ['id'=>2,'title'=>'b','deleted_at'=>'2025-01-01 00:00:00'],
        ];
        $posts=Post::withTrashed()->get();
        $this->pdo->affectedRows=2;
        $this->assertSame(2,$posts->forceDelete());
        // withTrashed 绕过软删过滤, 无 deleted_at IS NULL
        $this->assertSame('DELETE FROM `posts` WHERE `id` IN (?, ?)',$this->pdo->executed[1]);
    }

    /**
     * 测试 onlyTrashed 集合物理清除已软删行
     *
     * - 若不过滤, 会附加 deleted_at IS NULL, 已软删行一行也删不掉
     *
     * @return void
     */
    public function testCollectionForceDeleteTrashedOnly(): void {
        $this->pdo->selectRows=[
            ['id'=>2,'title'=>'b','deleted_at'=>'2025-01-01 00:00:00'],
        ];
        $posts=Post::onlyTrashed()->get();
        $this->pdo->affectedRows=1;
        $this->assertSame(1,$posts->forceDelete());
        $this->assertSame('DELETE FROM `posts` WHERE `id` IN (?)',$this->pdo->executed[1]);
    }

    /**
     * 测试集合 update 对集合中已软删行静默跳过(方案 B 语义)
     * @return void
     */
    public function testCollectionUpdateSkipsTrashed(): void {
        $this->pdo->selectRows=[
            ['id'=>1,'title'=>'a','deleted_at'=>null],
            ['id'=>2,'title'=>'b','deleted_at'=>'2025-01-01 00:00:00'],
        ];
        $posts=Post::withTrashed()->get();
        $this->pdo->affectedRows=1;
        $posts->update(array('status'=>1));
        // 重建的默认查询附加软删过滤, 已软删行被排除
        $this->assertStringContainsString(
            'AND `deleted_at` IS NULL',
            $this->pdo->executed[1]
        );
    }

    /**
     * 测试空集合 update/delete 为 no-op(不发起查询)
     * @return void
     */
    public function testCollectionEmptyNoOp(): void {
        $this->pdo->selectRows=[];
        $users=User::query()->get();
        $this->assertSame(0,$users->update(array('status'=>2)));
        $this->assertSame(0,$users->delete());
        $this->assertCount(1,$this->pdo->executed); // 仅有 get() 的 SELECT
    }

    /**
     * 测试集合批量更新跳过缺失主键的实例
     * @return void
     */
    public function testCollectionUpdateSkipsNullKey(): void {
        $col=new ModelCollection(User::class,array(
            new User(array('id'=>1,'name'=>'a')),
            new User(array('name'=>'b')), // 无主键
        ));
        $this->pdo->affectedRows=1;
        $this->assertSame(1,$col->update(array('status'=>2)));
        $this->assertSame(
            'UPDATE `users` SET `status` = ?, `updated_at` = ? WHERE `id` IN (?)',
            $this->pdo->executed[0]
        );
    }

    /**
     * 测试构建器批量更新自动刷新 updated_at(与实例/集合语义一致)
     * @return void
     */
    public function testBuilderUpdateTouchesUpdatedAt(): void {
        $this->pdo->affectedRows=2;
        User::query()->where('status',0)->update(array('name'=>'x'));
        $this->assertSame(
            'UPDATE `users` SET `name` = ?, `updated_at` = ? WHERE `status` = ?',
            $this->pdo->executed[0]
        );
    }

    /**
     * 测试构建器批量更新显式传入 updated_at 时不覆盖
     * @return void
     */
    public function testBuilderUpdateKeepsExplicitUpdatedAt(): void {
        $this->pdo->affectedRows=1;
        User::query()->where('id',1)->update(array('name'=>'x','updated_at'=>'2020-01-01 00:00:00'));
        $this->assertSame(
            'UPDATE `users` SET `name` = ?, `updated_at` = ? WHERE `id` = ?',
            $this->pdo->executed[0]
        );
    }

    /**
     * 测试表名由类名自动推导
     * @return void
     */
    public function testTableNameResolution(): void {
        $this->assertSame('users',User::tableName());
        $this->assertSame('system_info',SystemInfo::tableName());
    }

    /**
     * 测试创建记录自动填充时间戳
     * @return void
     */
    public function testCreateSetsTimestamps(): void {
        $this->pdo->affectedRows=1;
        $post=Post::create(['title'=>'标题','content'=>'内容','status'=>1]);
        $this->assertNotNull($post->created_at);
        $this->assertNotNull($post->updated_at);
        $this->assertStringContainsString('created_at',$this->pdo->executed[0]);
        $this->assertStringContainsString('updated_at',$this->pdo->executed[0]);
    }

    /**
     * 测试更新已存在记录刷新 updated_at
     * @return void
     */
    public function testSaveRefreshUpdatedAt(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','created_at'=>'2025-01-01 00:00:00','updated_at'=>'2025-01-01 00:00:00']];
        $post=Post::find(1);
        $this->pdo->affectedRows=1;
        $post->title='新标题';
        $post->save();
        $this->assertStringContainsString('updated_at',$this->pdo->executed[1]);
    }

    /**
     * 测试查询默认排除软删除记录
     * @return void
     */
    public function testSoftDeleteExcludesFromQuery(): void {
        $this->pdo->selectRows=[];
        Post::query()->get();
        $this->assertSame('SELECT * FROM `posts` WHERE `deleted_at` IS NULL',$this->pdo->executed[0]);
    }

    /**
     * 测试 withTrashed 包含软删除记录
     * @return void
     */
    public function testWithTrashed(): void {
        $this->pdo->selectRows=[];
        Post::query()->withTrashed()->get();
        $this->assertSame('SELECT * FROM `posts`',$this->pdo->executed[0]);
    }

    /**
     * 测试 onlyTrashed 仅查询软删除记录
     * @return void
     */
    public function testOnlyTrashed(): void {
        $this->pdo->selectRows=[];
        Post::query()->onlyTrashed()->get();
        $this->assertSame('SELECT * FROM `posts` WHERE `deleted_at` IS NOT NULL',$this->pdo->executed[0]);
    }

    /**
     * 测试 find 排除软删除记录
     * @return void
     */
    public function testFindExcludesTrashed(): void {
        $this->pdo->selectRows=[];
        $this->assertNull(Post::find(1));
        $this->assertSame(
            'SELECT * FROM `posts` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1',
            $this->pdo->executed[0]
        );
    }

    /**
     * 测试实例删除为软删除
     * @return void
     */
    public function testInstanceDeleteIsSoft(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>null]];
        $post=Post::find(1);
        $this->pdo->affectedRows=1;
        $this->assertTrue($post->delete());
        $this->assertTrue($post->trashed());
        $this->assertSame(
            'UPDATE `posts` SET `deleted_at` = ? WHERE `id` = ? AND `deleted_at` IS NULL',
            $this->pdo->executed[1]
        );
    }

    /**
     * 测试恢复软删除记录
     * @return void
     */
    public function testRestore(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>'2025-01-01 00:00:00']];
        $post=Post::withTrashed()->find(1);
        $this->assertTrue($post->trashed());
        $this->pdo->affectedRows=1;
        $this->assertTrue($post->restore());
        $this->assertFalse($post->trashed());
        $this->assertSame(
            'UPDATE `posts` SET `deleted_at` = ? WHERE `id` = ? AND `deleted_at` IS NOT NULL',
            $this->pdo->executed[1]
        );
    }

    /**
     * 测试软删成功后无脏字段的 save 不再重写 deleted_at
     * @return void
     */
    public function testSoftDeleteThenCleanSaveIssuesNoQuery(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>null]];
        $post=Post::find(1);
        $this->pdo->affectedRows=1;
        $this->assertTrue($post->delete());
        $this->assertTrue($post->save());
        $this->assertCount(2,$this->pdo->executed,'软删后的干净 save 不应发查询');
    }

    /**
     * 测试已软删记录的 save 受 deleted_at 守卫保护
     * @return void
     */
    public function testSaveOnSoftDeletedRecordFails(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>null]];
        $post=Post::find(1);
        $this->pdo->affectedRows=1;
        $this->assertTrue($post->delete());
        $post->setAttribute('title','新标题');
        $this->pdo->affectedRows=0;
        $this->assertFalse($post->save(),'已软删记录的 save 应失败');
        $this->assertSame(
            'UPDATE `posts` SET `title` = ?, `updated_at` = ? WHERE `id` = ? AND `deleted_at` IS NULL',
            $this->pdo->executed[2],
            '更新已软删记录的 WHERE 应带 deleted_at 守卫'
        );
    }

    /**
     * 测试构建器显式 from() 不被模型默认表覆盖
     * @return void
     */
    public function testBuilderExplicitFromIsPreserved(): void {
        $this->pdo->selectRows=[['__count'=>7]];
        $count=Post::query()->from('legacy_posts')->count();
        $this->assertSame(7,$count);
        $this->assertSame(
            'SELECT COUNT(*) AS `__count` FROM `legacy_posts` WHERE `deleted_at` IS NULL',
            $this->pdo->executed[0]
        );
    }

    /**
     * 测试构建器批量删除为软删除
     * @return void
     */
    public function testBuilderDeleteIsSoft(): void {
        $this->pdo->affectedRows=1;
        Post::query()->where('id',1)->delete();
        $this->assertSame(
            'UPDATE `posts` SET `deleted_at` = ? WHERE `id` = ? AND `deleted_at` IS NULL',
            $this->pdo->executed[0]
        );
    }

    /**
     * 测试强制物理删除
     * @return void
     */
    public function testForceDelete(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>null]];
        $post=Post::find(1);
        $this->pdo->affectedRows=1;
        $this->assertTrue($post->forceDelete());
        $this->assertFalse($post->exists());
        $this->assertSame('DELETE FROM `posts` WHERE `id` = ?',$this->pdo->executed[1]);
    }

    /**
     * 测试物理删除失败时不把模型标成已删除
     * @return void
     */
    public function testForceDeleteFailureKeepsModelPersisted(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>null]];
        $post=Post::find(1);
        $this->pdo->errorOnExecution=2;
        $this->assertFalse($post->forceDelete());
        $this->assertTrue($post->exists());
    }

    /**
     * 测试软删除失败时不留下已删除状态
     * @return void
     */
    public function testSoftDeleteFailureDoesNotMarkTrashed(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>null]];
        $post=Post::find(1);
        $this->pdo->errorOnExecution=2;
        $this->assertFalse($post->delete());
        $this->assertFalse($post->trashed());
        $this->assertNull($post->getAttribute('deleted_at'));
    }

    /**
     * 测试恢复失败时保持软删除状态
     * @return void
     */
    public function testRestoreFailureKeepsTrashedState(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>'2025-01-01 00:00:00']];
        $post=Post::withTrashed()->find(1);
        $this->pdo->errorOnExecution=2;
        $this->assertFalse($post->restore());
        $this->assertTrue($post->trashed());
        $this->assertSame('2025-01-01 00:00:00',$post->getAttribute('deleted_at'));
    }

    /**
     * 软删除写入失败时不能凭空留下 deleted_at 键
     *
     * @return void
     */
    public function testSoftDeleteFailureDoesNotAddMissingDeletedAtKey(): void {
        $post=new Post(array('id'=>1,'title'=>'标题'),true);
        $this->pdo->errorOnExecution=1;
        $this->assertFalse($post->delete());
        $this->assertArrayNotHasKey('deleted_at',$post->getAttributes());
    }

    /**
     * 软删除 0 行时返回 false 并回滚内存状态
     *
     * @return void
     */
    public function testSoftDeleteZeroAffectedRowsRollsBack(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>null]];
        $post=Post::find(1);
        $this->pdo->affectedRows=0;
        $this->assertFalse($post->delete());
        $this->assertFalse($post->trashed());
        $this->assertNull($post->getAttribute('deleted_at'));
        $this->assertStringContainsString('`deleted_at` IS NULL',$this->pdo->executed[1]);
    }

    /**
     * 已软删记录再次删除时, 条件不匹配并保持原状态
     *
     * @return void
     */
    public function testDeleteAlreadyTrashedReturnsFalse(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>'2025-01-01 00:00:00']];
        $post=Post::withTrashed()->find(1);
        $this->pdo->affectedRows=0;
        $this->assertFalse($post->delete());
        $this->assertSame('2025-01-01 00:00:00',$post->getAttribute('deleted_at'));
        $this->assertStringContainsString('`deleted_at` IS NULL',$this->pdo->executed[1]);
    }

    /**
     * 恢复 0 行时返回 false 并保持软删除状态
     *
     * @return void
     */
    public function testRestoreZeroAffectedRowsKeepsTrashedState(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>'2025-01-01 00:00:00']];
        $post=Post::withTrashed()->find(1);
        $this->pdo->affectedRows=0;
        $this->assertFalse($post->restore());
        $this->assertTrue($post->trashed());
        $this->assertSame('2025-01-01 00:00:00',$post->getAttribute('deleted_at'));
        $this->assertStringContainsString('`deleted_at` IS NOT NULL',$this->pdo->executed[1]);
    }

    /**
     * 未软删记录恢复时, 条件不匹配并保持未删除状态
     *
     * @return void
     */
    public function testRestoreAlreadyActiveReturnsFalse(): void {
        $this->pdo->selectRows=[['id'=>1,'title'=>'标题','deleted_at'=>null]];
        $post=Post::find(1);
        $this->pdo->affectedRows=0;
        $this->assertFalse($post->restore());
        $this->assertFalse($post->trashed());
        $this->assertNull($post->getAttribute('deleted_at'));
        $this->assertStringContainsString('`deleted_at` IS NOT NULL',$this->pdo->executed[1]);
    }

    /**
     * 测试分页查询
     * @return void
     */
    public function testPaginate(): void {
        $this->pdo->selectRowsQueue=[
            [['__count'=>5]],   // 统计总数
            [['id'=>1,'name'=>'a'],['id'=>2,'name'=>'b']],  // 当前页
        ];
        $result=User::query()->where('status',1)->paginate(2,1);
        $this->assertInstanceOf(Paginator::class,$result);
        $this->assertSame(5,$result->total());
        $this->assertSame(2,$result->items()->count());
        $this->assertSame(2,$result->perPage());
        $this->assertSame(3,$result->lastPage());
        $this->assertTrue($result->hasMorePages());
        // 统计与分页在独立查询上执行, 互不污染
        $this->assertSame(
            'SELECT COUNT(*) AS `__count` FROM `users` WHERE `status` = ?',
            $this->pdo->executed[0]
        );
        $this->assertSame(
            'SELECT * FROM `users` WHERE `status` = ? LIMIT 2 OFFSET 0',
            $this->pdo->executed[1]
        );
    }

    /**
     * 测试分页统计查询保留主表别名
     * @return void
     */
    public function testPaginateCountKeepsTableAlias(): void {
        $this->pdo->selectRowsQueue=[
            [['__count'=>1]],
            [['id'=>1,'name'=>'a']],
        ];
        $result=User::query()->alias('u')->where('u.status',1)->paginate(2,1);
        $this->assertSame(1,$result->total());
        $this->assertSame(
            'SELECT COUNT(*) AS `__count` FROM `users` `u` WHERE `u`.`status` = ?',
            $this->pdo->executed[0]
        );
        $this->assertSame(
            'SELECT * FROM `users` `u` WHERE `u`.`status` = ? LIMIT 2 OFFSET 0',
            $this->pdo->executed[1]
        );
    }

    /**
     * 测试分组分页的总数按分组数计(每组一行)
     * @return void
     */
    public function testPaginateWithGroupBy(): void {
        $this->pdo->selectRowsQueue=[
            [['__count'=>5,'status'=>1],['__count'=>7,'status'=>2]],  // 分组统计
            [['id'=>1,'name'=>'a','status'=>1],['id'=>2,'name'=>'b','status'=>2]],  // 当前页
        ];
        $result=User::query()->group('status')->paginate(15,1);
        $this->assertSame(2,$result->total());
        $this->assertSame(2,$result->items()->count());
        $this->assertSame(1,$result->lastPage());
    }

    /**
     * 测试空结果分页
     * @return void
     */
    public function testPaginateEmpty(): void {
        $this->pdo->selectRowsQueue=[
            [['__count'=>0]],
            array(),
        ];
        $result=User::query()->paginate(15,1);
        $this->assertSame(0,$result->total());
        $this->assertSame(0,$result->lastPage());
        $this->assertTrue($result->isEmpty());
        $this->assertFalse($result->hasMorePages());
    }

    /**
     * 测试非法每页条数的负例
     * @return void
     */
    public function testPaginateInvalidPerPage(): void {
        $this->expectException(QueryException::class);
        User::query()->paginate(0);
    }

    /**
     * 测试 refresh 原地从数据库重载(同一实例, 覆盖属性)
     * @return void
     */
    public function testRefresh(): void {
        $this->pdo->selectRowsQueue=[
            [['id'=>1,'name'=>'张三','age'=>20,'status'=>1]],
            [['id'=>1,'name'=>'李四','age'=>25,'status'=>1]],
        ];
        $user=User::find(1);
        $this->assertSame('张三',$user->name);
        $result=$user->refresh();
        $this->assertSame($user,$result);       // 原地刷新, 同一实例
        $this->assertSame('李四',$user->name);  // 属性已更新为库中最新的
        $this->assertSame('SELECT * FROM `users` WHERE `id` = ? LIMIT 1',$this->pdo->executed[1]);
    }

    /**
     * 测试 refresh 记录被删返回 null 且实例保持原状
     * @return void
     */
    public function testRefreshReturnsNullWhenDeleted(): void {
        $this->pdo->selectRowsQueue=[
            [['id'=>1,'name'=>'张三','age'=>20,'status'=>1]],
            array(), // refresh 查不到
        ];
        $user=User::find(1);
        $result=$user->refresh();
        $this->assertNull($result);
        $this->assertSame('张三',$user->name); // 实例保持原状
    }

    /**
     * 测试 refresh 后清空已加载关系(再访问触发重载, 不返回旧行)
     * @return void
     */
    public function testRefreshClearsLoadedRelations(): void {
        $this->pdo->selectRowsQueue=[
            [['id'=>1,'title'=>'p1','user_id'=>1,'deleted_at'=>null]],   // posts 惰性加载
            [['id'=>1,'name'=>'新名字','age'=>20,'status'=>1]],          // refresh
            [['id'=>2,'title'=>'p2','user_id'=>1,'deleted_at'=>null]],   // posts 重载
        ];
        $user=User::newFromRow(['id'=>1,'name'=>'旧名字']);
        $this->assertSame('p1',$user->posts->first()->title);
        $this->assertNotNull($user->refresh());
        $this->assertSame('新名字',$user->name);
        $this->assertSame('p2',$user->posts->first()->title);
        $this->assertCount(3,$this->pdo->executed);
    }

    /**
     * 测试 with() 传入非关系方法名时抛出受控异常
     * @return void
     */
    public function testWithRejectsNonRelationMethod(): void {
        $this->pdo->selectRows=[['id'=>1,'name'=>'张三','age'=>20,'status'=>1]];
        $this->expectException(OrmException::class);
        $this->expectExceptionMessage('delete');
        User::query()->with('delete')->get();
    }

    /**
     * 测试 with() 嵌套段传入非关系方法名时抛出受控异常
     * @return void
     */
    public function testWithRejectsNonRelationNestedSegment(): void {
        $this->pdo->selectRowsQueue=[
            [['id'=>1,'name'=>'张三','age'=>20,'status'=>1]],
            [['id'=>2,'user_id'=>1,'title'=>'a']],
        ];
        $this->expectException(OrmException::class);
        $this->expectExceptionMessage('delete');
        User::query()->with('posts.delete')->get();
    }

    /**
     * 测试读路径执行失败抛出受控异常而非静默空结果
     * @return void
     */
    public function testReadFailureThrowsInsteadOfEmptyResult(): void {
        $reads=array(
            'get'=>static fn(): mixed => User::query()->get(),
            'first'=>static fn(): mixed => User::query()->first(),
            'count'=>static fn(): mixed => User::query()->count(),
            'value'=>static fn(): mixed => User::query()->value('name'),
        );
        $thrown=array();
        foreach($reads as $name=>$call) {
            $this->pdo->error='Simulated failure.';
            try {
                $call();
            } catch(QueryException $e) {
                $this->assertSame('Simulated failure.',$e->getData()['error']??null,$name);
                $previous=$e->getPrevious();
                $this->assertInstanceOf(PDOException::class,$previous,$name);
                if($previous instanceof PDOException)
                    $this->assertSame('Simulated failure.',$previous->getMessage(),$name);
                $thrown[]=$name;
            }
        }
        $this->assertSame(array('get','first','count','value'),$thrown);
    }

    /**
     * 测试预加载查询失败抛出受控异常而非静默空关系
     * @return void
     */
    public function testEagerLoadFailureThrows(): void {
        $this->pdo->selectRows=[['id'=>1,'name'=>'张三','age'=>20,'status'=>1]];
        $this->pdo->errorOnExecution=2;
        $this->expectException(QueryException::class);
        User::query()->with('posts')->get();
    }

    /**
     * 测试 refresh 查询失败抛出受控异常且实例保持原状
     * @return void
     */
    public function testRefreshFailureThrows(): void {
        $this->pdo->selectRowsQueue=[
            [['id'=>1,'name'=>'张三','age'=>20,'status'=>1]],
        ];
        $user=User::find(1);
        $this->pdo->error='Simulated failure.';
        try {
            $user->refresh();
            $this->fail('refresh 执行失败应抛出受控异常');
        } catch(QueryException $e) {
            $this->assertSame('Simulated failure.',$e->getData()['error']??null);
            $previous=$e->getPrevious();
            $this->assertInstanceOf(PDOException::class,$previous);
            if($previous instanceof PDOException)
                $this->assertSame('Simulated failure.',$previous->getMessage());
        }
        $this->assertSame('张三',$user->name);
    }

    /**
     * 测试 fresh 返回新的当前库状态实例(不修改本实例)
     * @return void
     */
    public function testFresh(): void {
        $this->pdo->selectRowsQueue=[
            [['id'=>1,'name'=>'张三','age'=>20,'status'=>1]],
            [['id'=>1,'name'=>'李四','age'=>25,'status'=>1]],
        ];
        $user=User::find(1);
        $fresh=$user->fresh();
        $this->assertNotSame($user,$fresh);     // 新实例
        $this->assertSame('李四',$fresh->name); // 新实例是最新的
        $this->assertSame('张三',$user->name);  // 原实例不变
    }

}
