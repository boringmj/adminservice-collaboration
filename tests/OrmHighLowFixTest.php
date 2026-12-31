<?php

namespace Tests;

use PDOException;
use PHPUnit\Framework\TestCase;

use AdminService\common\HttpHelper;
use base\Database\Connection\PdoConnectionManager;
use base\Database\Connection\PdoConnectionPool;
use base\Database\Connection\PdoConnectionSession;
use base\Database\Db;
use base\Database\Exception\QueryException;
use base\Database\Sql\Dialect\MysqlDialect;
use base\Orm\Exception\OrmException;
use Tests\Fixtures\FakePdo;
use Tests\Fixtures\Post;
use Tests\Fixtures\Role;
use Tests\Fixtures\User;

/**
 * ORM 关系与 HttpHelper 缺陷回归测试
 */
class OrmHighLowFixTest extends TestCase {

    private FakePdo $pdo;

    /**
     * 每个测试前注入 FakePdo 数据库入口
     * @return void
     */
    protected function setUp(): void {
        $this->pdo=new FakePdo();
        User::setDb($this->createDb($this->pdo));
        Post::setDb($this->createDb($this->pdo));
        Role::setDb($this->createDb($this->pdo));
    }

    /**
     * 每个测试后清理
     * @return void
     */
    protected function tearDown(): void {
        User::setDb(null);
        Post::setDb(null);
        Role::setDb(null);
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
     * 首次中间表为空后再次查询仍应用中间表约束
     * @return void
     */
    public function testBelongsToManyReappliesPivotAfterEmptyResult(): void {
        $this->pdo->selectRowsQueue=array(
            array(),
        );
        $user=User::newFromRow(array('id'=>1,'name'=>'张三'));
        $relation=$user->roles();
        $this->assertCount(0,$relation->get());
        $this->pdo->selectRowsQueue=array(
            array(array('role_id'=>1)),
            array(array('id'=>1,'name'=>'admin')),
        );
        $roles=$relation->get();
        $this->assertCount(1,$roles);
        $this->assertSame('admin',$roles->first()->name);
        $this->assertCount(3,$this->pdo->executed);
        $this->assertSame('SELECT `role_id` FROM `role_user` WHERE `user_id` = ?',$this->pdo->executed[0]);
        $this->assertSame('SELECT `role_id` FROM `role_user` WHERE `user_id` = ?',$this->pdo->executed[1]);
        $this->assertSame('SELECT * FROM `roles` WHERE `id` IN (?)',$this->pdo->executed[2]);
    }

    /**
     * 父模型未持久化时重复查询不发出相关表查询
     * @return void
     */
    public function testBelongsToManyReappliesPivotForUnpersistedParent(): void {
        $user=new User();
        $relation=$user->roles();
        $this->assertCount(0,$relation->get());
        $this->assertCount(0,$relation->get());
        $this->assertCount(0,$this->pdo->executed);
    }

    /**
     * 首次读取中间表异常后再次查询仍应用中间表约束
     * @return void
     */
    public function testBelongsToManyReappliesPivotAfterFirstQueryThrows(): void {
        $user=User::newFromRow(array('id'=>1,'name'=>'张三'));
        $relation=$user->roles();
        $this->pdo->errorOnExecution=1;
        try {
            $relation->get();
            $this->fail('中间表读取失败应抛异常');
        } catch(OrmException $e) {
            $previous=$e->getPrevious();
            $this->assertInstanceOf(PDOException::class,$previous);
            if($previous instanceof PDOException)
                $this->assertSame('Simulated execution failure.',$previous->getMessage());
            $this->assertSame('Related pivot read failed.',$e->getMessage());
            $this->assertSame('role_user',$e->getData()['pivot_table']??null);
            $this->assertSame('Simulated execution failure.',$e->getData()['error']??null);
        }
        $this->pdo->errorOnExecution=null;
        $this->pdo->selectRowsQueue=array(
            array(array('role_id'=>1)),
            array(array('id'=>1,'name'=>'admin')),
        );
        $roles=$relation->get();
        $this->assertCount(1,$roles);
        $this->assertSame('admin',$roles->first()->name);
        $this->assertCount(2,$this->pdo->executed);
        $this->assertSame('SELECT * FROM `roles` WHERE `id` IN (?)',$this->pdo->executed[1]);
    }

    /**
     * 中间表约束应用后重复查询不再读取中间表
     * @return void
     */
    public function testBelongsToManyDoesNotRequeryPivotAfterApplied(): void {
        $this->pdo->selectRowsQueue=array(
            array(array('role_id'=>1),array('role_id'=>2)),
            array(array('id'=>1,'name'=>'admin'),array('id'=>2,'name'=>'editor')),
            array(array('id'=>1,'name'=>'admin'),array('id'=>2,'name'=>'editor')),
        );
        $user=User::newFromRow(array('id'=>1,'name'=>'张三'));
        $relation=$user->roles();
        $this->assertCount(2,$relation->get());
        $this->assertCount(2,$relation->get());
        $this->assertCount(3,$this->pdo->executed);
        $this->assertSame('SELECT `role_id` FROM `role_user` WHERE `user_id` = ?',$this->pdo->executed[0]);
        $this->assertSame('SELECT * FROM `roles` WHERE `id` IN (?, ?)',$this->pdo->executed[1]);
        $this->assertSame('SELECT * FROM `roles` WHERE `id` IN (?, ?)',$this->pdo->executed[2]);
    }

    /**
     * belongsTo 外键为 null 时 isset 返回 false 且不查询
     * @return void
     */
    public function testIssetBelongsToNullForeignKeyReturnsFalseWithoutQuery(): void {
        $post=Post::newFromRow(array('id'=>10,'user_id'=>null,'title'=>'t','deleted_at'=>null));
        $this->assertFalse(isset($post->user));
        $this->assertCount(0,$this->pdo->executed);
    }

    /**
     * 直接读取 belongsTo 且外键为 null 仍抛既有异常
     * @return void
     */
    public function testBelongsToNullForeignKeyDirectGetStillThrows(): void {
        $post=Post::newFromRow(array('id'=>10,'user_id'=>null,'title'=>'t','deleted_at'=>null));
        try {
            $post->user;
            $this->fail('外键为 null 的 belongsTo 直接访问应抛异常');
        } catch(OrmException $e) {
            $this->assertSame('Cannot query belongsTo relation: foreign key is null.',$e->getMessage());
            $this->assertSame('user_id',$e->getData()['foreign_key']??null);
            $this->assertSame(Post::class,$e->getData()['model']??null);
        }
        $this->assertCount(0,$this->pdo->executed);
    }

    /**
     * 模型 refresh 失败时 QueryException 保留原始 PDOException 与错误文本
     * @return void
     */
    public function testRefreshFailurePreservesPdoException(): void {
        $post=Post::newFromRow(array('id'=>10,'title'=>'t'));
        $this->pdo->error='refresh failed';
        try {
            $post->refresh();
            $this->fail('refresh 失败应抛出 QueryException');
        } catch(QueryException $e) {
            $previous=$e->getPrevious();
            $this->assertInstanceOf(PDOException::class,$previous);
            if($previous instanceof PDOException)
                $this->assertSame('refresh failed',$previous->getMessage());
            $this->assertSame('refresh failed',$e->getMessage());
            $this->assertSame('refresh failed',$e->getData()['error']??null);
        }
    }

    /**
     * 预加载为 null 的 belongsTo 关系 isset 返回 false
     * @return void
     */
    public function testIssetBelongsToEagerLoadedNullReturnsFalse(): void {
        $this->pdo->selectRowsQueue=array(
            array(array('id'=>10,'user_id'=>null,'title'=>'t','deleted_at'=>null)),
        );
        $posts=Post::with('user')->get();
        $post=$posts->first();
        $this->assertFalse(isset($post->user));
        $this->assertCount(1,$this->pdo->executed);
    }

    /**
     * detach 空数组返回 0 且不执行查询
     * @return void
     */
    public function testBelongsToManyDetachEmptyArrayIsNoOp(): void {
        $user=User::newFromRow(array('id'=>1,'name'=>'张三'));
        $this->assertSame(0,$user->roles()->detach(array()));
        $this->assertCount(0,$this->pdo->executed);
    }

    /**
     * 流式回调只执行一次, 响应体保持空串, 后续执行恢复普通响应
     * @return void
     */
    public function testHttpHelperStreamRunsOnceAndKeepsBodyEmpty(): void {
        $path=realpath(__DIR__.'/../composer.json');
        $this->assertIsString($path);
        $expected=file_get_contents($path);
        $chunks=array();
        $helper=new HttpHelper($this->fileUrl($path));
        $helper->setStream(function(string $data) use (&$chunks): void {
            $chunks[]=$data;
        });
        $helper->execute();
        $this->assertSame($expected,implode('',$chunks));
        $this->assertSame('',$helper->getBody());
        // 流式标记只生效一次: 第二次执行不再回调
        $chunks=array();
        $helper->execute();
        $this->assertSame(array(),$chunks);
        $this->assertSame($expected,$helper->getBody());
    }

    /**
     * 两次执行之间清除上一次的错误
     * @return void
     */
    public function testHttpHelperClearsPreviousError(): void {
        $path=realpath(__DIR__.'/../composer.json');
        $this->assertIsString($path);
        $helper=new HttpHelper($this->fileUrl($path.'-missing'));
        $helper->execute();
        $this->assertNotNull($helper->getError());
        $helper->setUrl($this->fileUrl($path));
        $helper->execute();
        $this->assertNull($helper->getError());
        $this->assertSame(file_get_contents($path),$helper->getBody());
    }

    /**
     * 流式回调抛异常后仍关闭流式状态并清理回调
     * @return void
     */
    public function testHttpHelperResetsStreamStateAfterCallbackException(): void {
        $path=realpath(__DIR__.'/../composer.json');
        $this->assertIsString($path);
        $helper=new HttpHelper($this->fileUrl($path));
        $helper->setStream(function(string $data): void {
            throw new \RuntimeException('stream aborted');
        });
        try {
            $helper->execute();
            $this->fail('流式回调异常应向外抛出');
        } catch(\RuntimeException $e) {
            $this->assertSame('stream aborted',$e->getMessage());
        }
        $helper->execute();
        $this->assertSame(file_get_contents($path),$helper->getBody());
    }

    /**
     * 执行抛异常后不能残留上一次成功响应状态
     *
     * @access public
     * @return void
     */
    public function testHttpHelperExceptionClearsPreviousResponseState(): void {
        $path=realpath(__DIR__.'/../composer.json');
        $this->assertIsString($path);
        $helper=new HttpHelper($this->fileUrl($path));
        $helper->execute();
        $this->assertSame(file_get_contents($path),$helper->getBody());
        $helper->setStream(function(string $data): void {
            throw new \RuntimeException('stream failed');
        });
        try {
            $helper->execute();
            $this->fail('流式回调异常应向外抛出');
        } catch(\RuntimeException $e) {
            $this->assertSame('stream failed',$e->getMessage());
        }
        $this->assertSame(0,$helper->getStatusCode());
        $this->assertSame(array(),$helper->getHeaders());
        $this->assertSame('',$helper->getBody());
        $this->assertSame(array(),$helper->getInfo());
        $this->assertSame('stream failed',$helper->getError());
    }

    /**
     * 将本地文件路径转为 cURL 可用的 file URL
     *
     * @access private
     * @param string $path 文件路径
     * @return string
     */
    private function fileUrl(string $path): string {
        $normalized=str_replace('\\','/',$path);
        if(preg_match('/^[A-Za-z]:/',$normalized)===1) {
            $drive=substr($normalized,0,2);
            $rest=implode('/',array_map('rawurlencode',explode('/',substr($normalized,2))));
            return 'file:///'.$drive.$rest;
        }
        return 'file://'.implode('/',array_map('rawurlencode',explode('/',$normalized)));
    }

}
