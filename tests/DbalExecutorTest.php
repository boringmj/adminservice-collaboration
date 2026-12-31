<?php

namespace Tests;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

use base\Database\Execution\PdoSqlExecutor;
use base\Database\Query\Query;
use base\Database\Sql\Builder\QueryStatementBuilder;
use base\Database\Sql\Compiler\CompiledStatement;
use base\Database\Sql\Compiler\CompilerContext;
use base\Database\Sql\Compiler\MysqlCompiler;
use base\Database\Sql\Dialect\MysqlDialect;
use Tests\Fixtures\FakePdo;

/**
 * SQL 执行器测试
 *
 * - 验证编译后语句的 PDO 执行与结果产出
 */
class DbalExecutorTest extends TestCase {

    /**
     * 编译查询对象
     *
     * @access private
     * @param Query $query 查询对象
     * @return CompiledStatement
     */
    private function compile(Query $query): CompiledStatement {
        $context=new CompilerContext(new MysqlDialect());
        $builder=new QueryStatementBuilder();
        $compiler=new MysqlCompiler();
        return $compiler->compile($builder->build($query),$context);
    }

    /**
     * 测试查询语句返回行集合
     * @return void
     */
    public function testExecuteSelect(): void {
        $pdo=new FakePdo();
        $pdo->selectRows=[['id'=>1,'name'=>'a'],['id'=>2,'name'=>'b']];
        $executor=new PdoSqlExecutor($pdo);
        $result=$executor->execute($this->compile(Query::select()->from('users')));
        $this->assertTrue($result->isSuccess());
        $this->assertSame(2,$result->getResults()->count());
        $this->assertSame('SELECT * FROM `users`',$result->getSql());
        $this->assertSame([],$result->getParams());
        $this->assertSame([['id'=>1,'name'=>'a'],['id'=>2,'name'=>'b']],$result->getResults()->toArray());
        $this->assertNull($result->getErrorException());
    }

    /**
     * 测试写语句返回受影响行数
     * @return void
     */
    public function testExecuteWrite(): void {
        $pdo=new FakePdo();
        $pdo->affectedRows=1;
        $executor=new PdoSqlExecutor($pdo);
        $result=$executor->execute($this->compile(
            Query::update(['name'=>'b'])->from('users')->where('id',1)
        ));
        $this->assertTrue($result->isSuccess());
        $this->assertSame(1,$result->getAffectedRows());
        $this->assertSame('UPDATE `users` SET `name` = ? WHERE `id` = ?',$pdo->executed[0]);
        $this->assertSame([1=>'b',2=>1],$pdo->bound);
    }

    /**
     * 测试执行错误返回失败结果
     * @return void
     */
    public function testExecuteError(): void {
        $pdo=new FakePdo();
        $pdo->error='syntax error';
        $executor=new PdoSqlExecutor($pdo);
        $result=$executor->execute($this->compile(Query::select()->from('users')));
        $this->assertFalse($result->isSuccess());
        $this->assertSame('syntax error',$result->getError());
        $this->assertSame(0,$result->getAffectedRows());
        $error=$result->getErrorException();
        $this->assertInstanceOf(PDOException::class,$error);
        if($error instanceof PDOException)
            $this->assertSame('syntax error',$error->getMessage());
    }

    /**
     * 测试 INSERT 返回自增主键
     * @return void
     */
    public function testExecuteInsertReturnsLastInsertId(): void {
        $pdo=new FakePdo();
        $pdo->affectedRows=1;
        $executor=new PdoSqlExecutor($pdo);
        $result=$executor->execute($this->compile(Query::insert(['name'=>'a'])->from('users')));
        $this->assertTrue($result->isSuccess());
        $this->assertSame('1',$result->getLastInsertId());
    }

    /**
     * 测试布尔值按 PARAM_BOOL 类型绑定
     */
    public function testBoolParamBoundAsBoolType(): void {
        foreach(array(
            array('SELECT ? AS v',array(true),1),
            array('SELECT :v AS v',array(':v'=>false),':v'),
        ) as $case) {
            $pdo=new FakePdo();
            $executor=new PdoSqlExecutor($pdo);
            $result=$executor->execute(new CompiledStatement($case[0],$case[1]));
            $this->assertTrue($result->isSuccess());
            $this->assertSame(PDO::PARAM_BOOL,$pdo->boundTypes[$case[2]]);
        }
    }

    /**
     * 测试 null 值以 PARAM_NULL 类型绑定
     * @return void
     */
    public function testNullParamBoundAsNullType(): void {
        $pdo=new FakePdo();
        $pdo->affectedRows=1;
        $executor=new PdoSqlExecutor($pdo);
        $executor->execute($this->compile(
            Query::update(['deleted_at'=>null])->from('users')->where('id',1)
        ));
        $this->assertSame(PDO::PARAM_NULL,$pdo->boundTypes[1]);
        $this->assertSame(PDO::PARAM_STR,$pdo->boundTypes[2]);
    }

    /**
     * 测试命名占位符按名称绑定(兼容带/不带冒号的键)
     * @return void
     */
    public function testNamedParamsAreBoundByName(): void {
        foreach(array(
            array(':name'=>'b',':id'=>1),
            array('name'=>'b','id'=>1),
        ) as $params) {
            $pdo=new FakePdo();
            $pdo->affectedRows=1;
            $executor=new PdoSqlExecutor($pdo);
            $result=$executor->execute(new CompiledStatement(
                'UPDATE users SET name = :name WHERE id = :id',
                $params
            ));
            $this->assertTrue($result->isSuccess());
            $this->assertSame('b',$pdo->bound[':name']);
            $this->assertSame(1,$pdo->bound[':id']);
        }
    }

    /**
     * 测试命名占位符的 null 参数仍按 PARAM_NULL 绑定
     * @return void
     */
    public function testNamedNullParamBoundAsNullType(): void {
        $pdo=new FakePdo();
        $pdo->affectedRows=1;
        $executor=new PdoSqlExecutor($pdo);
        $result=$executor->execute(new CompiledStatement(
            'UPDATE users SET name = :name WHERE id = :id',
            array(':name'=>null,':id'=>1)
        ));
        $this->assertTrue($result->isSuccess());
        $this->assertSame(PDO::PARAM_NULL,$pdo->boundTypes[':name']);
    }

    /**
     * 测试命名与位置参数混用直接返回失败结果
     * @return void
     */
    public function testMixedNamedAndPositionalParamsFail(): void {
        $pdo=new FakePdo();
        $executor=new PdoSqlExecutor($pdo);
        $result=$executor->execute(new CompiledStatement(
            'UPDATE users SET name = :name WHERE id = ?',
            array(':name'=>'b',0=>1)
        ));
        $this->assertFalse($result->isSuccess());
        $this->assertStringContainsString('mix',$result->getError());
        $this->assertInstanceOf(PDOException::class,$result->getErrorException());
    }

    /**
     * 测试带前导注释的 INSERT 仍能捕获自增主键
     * @return void
     */
    public function testInsertWithCommentCapturesLastInsertId(): void {
        $pdo=new FakePdo();
        $pdo->affectedRows=1;
        $executor=new PdoSqlExecutor($pdo);
        $result=$executor->execute(new CompiledStatement(
            "/* demo comment */ INSERT INTO users (name) VALUES ('x')"
        ));
        $this->assertTrue($result->isSuccess());
        $this->assertSame('1',$result->getLastInsertId());
    }

}
