<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\common\HttpHelper;
use base\Database\Connection\PdoConnectionManager;
use base\Database\Connection\PdoConnectionPool;
use base\Database\Connection\PdoConnectionSession;
use base\Database\Db;
use base\Database\Exception\QueryException;
use base\Database\Sql\Dialect\MysqlDialect;
use base\Orm\ModelCollection;
use base\Orm\Paginator;
use Tests\Fixtures\FakePdo;
use Tests\Fixtures\MediumOrmSoftEntry;
use Tests\Fixtures\Post;
use Tests\Fixtures\Role;
use Tests\Fixtures\User;

use function array_keys;
use function fclose;
use function fgets;
use function is_resource;
use function json_decode;
use function proc_close;
use function proc_open;
use function stream_get_contents;
use function trim;

/**
 * ORM 与公共辅助类中风险缺陷回归测试
 */
class OrmMediumFixTest extends TestCase {

    private FakePdo $pdo;

    /**
     * 加载同文件外的测试模型
     *
     * @access public
     * @return void
     */
    public static function setUpBeforeClass(): void {
        require_once __DIR__.'/fixtures/medium_orm_soft_entry.php';
    }

    /**
     * 每个测试前注入 FakePdo 数据库入口
     * @return void
     */
    protected function setUp(): void {
        $this->pdo=new FakePdo();
        User::setDb($this->createDb($this->pdo));
        Post::setDb($this->createDb($this->pdo));
        Role::setDb($this->createDb($this->pdo));
        MediumOrmSoftEntry::setDb($this->createDb($this->pdo));
    }

    /**
     * 每个测试后清理
     * @return void
     */
    protected function tearDown(): void {
        User::setDb(null);
        Post::setDb(null);
        Role::setDb(null);
        MediumOrmSoftEntry::setDb(null);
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
     * 多对多分页的 count 查询同样应用中间表过滤
     * @return void
     */
    public function testBelongsToManyPaginateCountIncludesPivotFilter(): void {
        $this->pdo->selectRowsQueue=array(
            array(array('role_id'=>1),array('role_id'=>2)),
            array(array('__count'=>3)),
            array(array('id'=>1,'name'=>'admin','status'=>1),array('id'=>2,'name'=>'editor','status'=>1)),
        );
        $user=User::newFromRow(array('id'=>1,'name'=>'张三'));
        $page=$user->roles()->paginate(2,1);
        $this->assertInstanceOf(Paginator::class,$page);
        $this->assertSame(3,$page->total());
        $this->assertSame(2,$page->items()->count());
        $this->assertSame(2,$page->lastPage());
        $this->assertTrue($page->hasMorePages());
        $this->assertCount(3,$this->pdo->executed);
        $this->assertSame('SELECT `role_id` FROM `role_user` WHERE `user_id` = ?',$this->pdo->executed[0]);
        $this->assertSame('SELECT COUNT(*) AS `__count` FROM `roles` WHERE `id` IN (?, ?)',$this->pdo->executed[1]);
        $this->assertSame('SELECT * FROM `roles` WHERE `id` IN (?, ?) LIMIT 2 OFFSET 0',$this->pdo->executed[2]);
    }

    /**
     * 中间表无关联时分页返回空结果且不查询相关表
     * @return void
     */
    public function testBelongsToManyPaginateEmptyPivotReturnsEmptyPage(): void {
        $this->pdo->selectRowsQueue=array(array());
        $user=User::newFromRow(array('id'=>1,'name'=>'张三'));
        $page=$user->roles()->paginate(2,1);
        $this->assertSame(0,$page->total());
        $this->assertTrue($page->isEmpty());
        $this->assertSame(0,$page->lastPage());
        $this->assertCount(1,$this->pdo->executed);
        $this->assertSame('SELECT `role_id` FROM `role_user` WHERE `user_id` = ?',$this->pdo->executed[0]);
    }

    /**
     * 父模型未持久化时分页返回空结果且不发出查询
     * @return void
     */
    public function testBelongsToManyPaginateUnpersistedParentReturnsEmptyPage(): void {
        $user=new User();
        $page=$user->roles()->paginate(5,1);
        $this->assertSame(0,$page->total());
        $this->assertTrue($page->isEmpty());
        $this->assertSame(1,$page->currentPage());
        $this->assertCount(0,$this->pdo->executed);
    }

    /**
     * 多对多分页的非法每页条数仍抛异常且不发出查询
     * @return void
     */
    public function testBelongsToManyPaginateInvalidPerPageThrows(): void {
        $user=User::newFromRow(array('id'=>1,'name'=>'张三'));
        try {
            $user->roles()->paginate(0);
            $this->fail('perPage 小于 1 应抛 QueryException');
        } catch(QueryException $e) {
            $this->assertSame('Invalid per page.',$e->getMessage());
            $this->assertSame(0,$e->getData()['per_page']??null);
        }
        $this->assertCount(0,$this->pdo->executed);
    }

    /**
     * restore 成功后同步原始快照, 无脏字段 save 不再发查询
     * @return void
     */
    public function testRestoreSyncsOriginalSnapshotForCleanSave(): void {
        $this->pdo->selectRows=array(array('id'=>1,'title'=>'标题','deleted_at'=>'2025-01-01 00:00:00'));
        $post=Post::withTrashed()->find(1);
        $this->pdo->affectedRows=1;
        $this->assertTrue($post->restore());
        $this->assertCount(2,$this->pdo->executed);
        $this->pdo->affectedRows=0;
        $this->assertTrue($post->save());
        $this->assertCount(2,$this->pdo->executed,'恢复后的干净 save 不应发查询');
    }

    /**
     * 无时间戳模型 restore 后的干净 save 不因 0 行受影响返回 false
     * @return void
     */
    public function testRestoreSyncsOriginalForNoTimestampModel(): void {
        $this->pdo->selectRows=array(array('id'=>1,'title'=>'legacy','deleted_at'=>'2025-01-01 00:00:00'));
        $entry=MediumOrmSoftEntry::withTrashed()->find(1);
        $this->pdo->affectedRows=1;
        $this->assertTrue($entry->restore());
        $this->pdo->affectedRows=0;
        $this->assertTrue($entry->save(),'恢复后的干净 save 不应返回 false');
        $this->assertCount(2,$this->pdo->executed);
    }

    /**
     * restore 只同步删除时间字段, 保留其他未保存字段的脏状态
     * @return void
     */
    public function testRestoreKeepsOtherDirtyAttributes(): void {
        $this->pdo->selectRows=array(array('id'=>1,'title'=>'旧标题','deleted_at'=>'2025-01-01 00:00:00'));
        $post=Post::withTrashed()->find(1);
        $post->title='新标题';
        $this->pdo->affectedRows=1;
        $this->assertTrue($post->restore());
        $this->assertCount(2,$this->pdo->executed);
        $this->assertTrue($post->save(),'恢复后其他脏字段仍应被 save() 写入');
        $this->assertCount(3,$this->pdo->executed,'恢复后 save() 应更新未保存的 title');
        $this->assertStringContainsString('`title` = ?',$this->pdo->executed[2]);
    }

    /**
     * 过滤后的集合 get() 按位置取值而非按数组键
     * @return void
     */
    public function testCollectionGetUsesPositionAfterFilter(): void {
        $collection=new ModelCollection(User::class,array(
            new User(array('id'=>1,'name'=>'a')),
            new User(array('id'=>2,'name'=>'b')),
            new User(array('id'=>3,'name'=>'c')),
        ));
        $filtered=$collection->filter(function(User $user): bool {
            return $user->id>=2;
        });
        $this->assertSame(array(1,2),array_keys($filtered->all()));
        $this->assertSame('b',$filtered->get(0)?->name);
        $this->assertSame('c',$filtered->get(1)?->name);
        $this->assertNull($filtered->get(2));
        $this->assertSame('a',$collection->get(0)?->name);
        $this->assertNull($collection->get(-1));
        $this->assertNull($collection->get(3));
    }

    /**
     * PUT / PATCH / DELETE 请求发送 setBody() 设置的请求体
     * @return void
     */
    public function testHttpHelperSendsBodyForPutPatchDelete(): void {
        foreach(array('PUT','PATCH','DELETE') as $method) {
            $response=$this->localRequest($method,'payload-'.$method);
            $this->assertSame($method,$response['method']);
            $this->assertSame('payload-'.$method,$response['body']);
        }
    }

    /**
     * POST 请求继续发送请求体
     * @return void
     */
    public function testHttpHelperStillSendsBodyForPost(): void {
        $response=$this->localRequest('POST','payload-post');
        $this->assertSame('POST',$response['method']);
        $this->assertSame('payload-post',$response['body']);
    }

    /**
     * 向本地 HTTP 测试桩发起一次请求
     *
     * @access private
     * @param string $method 请求方法
     * @param string $body 请求体
     * @return array{method:string,body:string}
     */
    private function localRequest(string $method,string $body): array {
        $script=__DIR__.'/fixtures/medium_orm_http_stub.php';
        $process=proc_open(array(PHP_BINARY,'-d','display_errors=0',$script),array(
            0=>array('pipe','r'),
            1=>array('pipe','w'),
            2=>array('pipe','w')
        ),$pipes);
        $this->assertTrue(is_resource($process),'无法启动本地 HTTP 测试桩');
        $portLine=fgets($pipes[1]);
        $this->assertIsString($portLine,'本地 HTTP 测试桩未输出端口');
        $port=(int)trim($portLine);
        $this->assertGreaterThan(0,$port,'本地 HTTP 测试桩端口无效');
        $helper=new HttpHelper('http://127.0.0.1:'.$port,$method);
        $helper->setBody($body);
        $helper->execute();
        fclose($pipes[0]);
        fclose($pipes[1]);
        $stderr=(string)stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $status=proc_close($process);
        $this->assertSame(0,$status,'本地 HTTP 测试桩异常退出: '.$stderr);
        $this->assertNull($helper->getError());
        $this->assertSame(200,$helper->getStatusCode());
        $decoded=json_decode($helper->getBody(),true);
        $this->assertIsArray($decoded);
        return $decoded;
    }

}
