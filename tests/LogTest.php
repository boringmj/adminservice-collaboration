<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Config\Repository;
use AdminService\Log;
use AdminService\Log\LogException;
use AdminService\Log\Manager;

use function array_merge;
use function file_get_contents;
use function is_dir;
use function is_file;
use function is_link;
use function mkdir;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

/**
 * 日志缓冲、级别、渠道与轮转测试
 *
 * - 写入只进缓冲, 刷盘时按渠道合并追加
 * - 级别阈值、渠道文件、轮转与失败出口
 */
class LogTest extends TestCase {

    /**
     * 临时目录
     * @var string
     */
    private string $dir;

    /**
     * 每个用例前创建隔离目录
     *
     * @return void
     */
    protected function setUp(): void {
        $this->dir=sys_get_temp_dir().'/adminservice_log_'.uniqid('',true);
        mkdir($this->dir,0755,true);
    }

    /**
     * 每个用例后清理临时目录与门面状态
     *
     * @return void
     */
    protected function tearDown(): void {
        Log::reset();
        $this->removePath($this->dir);
    }

    /**
     * 构造日志配置
     *
     * @param array<string,mixed> $log 覆盖项
     * @return Repository
     */
    private function config(array $log=array()): Repository {
        return new Repository(array('log'=>array_merge(array(
            'path'=>$this->dir,
            'ext_name'=>'.log',
            'dir_mode'=>0755,
            'max_size'=>104857600,
            'level'=>'debug',
            'flush_lines'=>0,
            'flush_bytes'=>0,
            'rule'=>array('file'=>'/^[a-zA-Z0-9_\-]+$/'),
            'row'=>'[{date}-{time}] [{level}] {msg}',
            'default_file'=>'default'
        ),$log)));
    }

    /**
     * 测试: 写入只进缓冲, 刷盘后才落文件
     *
     * @return void
     */
    public function testWriteIsBufferedUntilFlush(): void {
        $manager=new Manager($this->config());
        $manager->write('app','info','hello');
        $this->assertTrue($manager->pending());
        $this->assertFileDoesNotExist($this->dir.'/app.log');

        $manager->flush();
        $content=(string)file_get_contents($this->dir.'/app.log');
        $this->assertStringContainsString('[info] hello',$content);
        $this->assertFalse($manager->pending());
    }

    /**
     * 测试: 低于阈值的级别被丢弃
     *
     * @return void
     */
    public function testLevelThresholdFilters(): void {
        $manager=new Manager($this->config(array('level'=>'warning')));
        $manager->write('app','debug','debug line');
        $manager->write('app','info','info line');
        $manager->write('app','warning','warning line');
        $manager->write('app','error','error line');
        $manager->flush();

        $content=(string)file_get_contents($this->dir.'/app.log');
        $this->assertStringNotContainsString('debug line',$content);
        $this->assertStringNotContainsString('info line',$content);
        $this->assertStringContainsString('warning line',$content);
        $this->assertStringContainsString('error line',$content);
    }

    /**
     * 测试: 渠道名对应独立文件
     *
     * @return void
     */
    public function testChannelUsesOwnFile(): void {
        $manager=new Manager($this->config());
        $manager->write('app','info','app line');
        $manager->write('debug','info','debug line');
        $manager->flush();

        $this->assertStringContainsString('app line',(string)file_get_contents($this->dir.'/app.log'));
        $this->assertStringContainsString('debug line',(string)file_get_contents($this->dir.'/debug.log'));
    }

    /**
     * 测试: 行格式支持级别、渠道与变量绑定
     *
     * @return void
     */
    public function testRowFormatBindsLevelAndVars(): void {
        $manager=new Manager($this->config(array('row'=>'{level}|{channel}|{msg}')));
        $manager->write('app','error','user {name}',array('name'=>'demo'));
        $manager->flush();

        $this->assertSame('error|app|user demo'.PHP_EOL,(string)file_get_contents($this->dir.'/app.log'));
    }

    /**
     * 测试: 达到条数阈值时提前落盘
     *
     * @return void
     */
    public function testFlushAtLineThreshold(): void {
        $manager=new Manager($this->config(array('flush_lines'=>2)));
        $manager->write('app','info','one');
        $this->assertFileDoesNotExist($this->dir.'/app.log');
        $manager->write('app','info','two');
        $this->assertFileExists($this->dir.'/app.log');
        $this->assertStringContainsString('two',(string)file_get_contents($this->dir.'/app.log'));
    }

    /**
     * 测试: 超过最大尺寸后轮转到 `(1)` 后缀
     *
     * @return void
     */
    public function testRotationWhenFileExceedsMaxSize(): void {
        $manager=new Manager($this->config(array('max_size'=>1)));
        $manager->write('app','info','first');
        $manager->flush();
        $manager->write('app','info','second');
        $manager->flush();
        $manager->write('app','info','third');
        $manager->flush();

        $this->assertStringContainsString('first',(string)file_get_contents($this->dir.'/app.log'));
        $this->assertStringContainsString('second',(string)file_get_contents($this->dir.'/app(1).log'));
        $this->assertStringContainsString('third',(string)file_get_contents($this->dir.'/app(2).log'));
    }

    /**
     * 测试: 日志目录创建失败在刷盘时抛 LogException
     *
     * - 不能抛 `AdminService\Exception`: 调试模式下它会再写日志, 日志后端失败会递归
     *
     * @return void
     */
    public function testDirectoryFailureThrowsOnFlush(): void {
        $blocker=tempnam(sys_get_temp_dir(),'log_blocker_');
        try {
            $manager=new Manager($this->config(array('path'=>$blocker)));
            $manager->write('app','info','content');
            $this->expectException(LogException::class);
            $this->expectExceptionMessage('日志目录创建失败');
            $manager->flush();
        } finally {
            unlink($blocker);
        }
    }

    /**
     * 测试: 达到字节阈值时提前落盘
     *
     * @return void
     */
    public function testFlushAtByteThreshold(): void {
        $manager=new Manager($this->config(array('flush_bytes'=>16)));
        $manager->write('app','info','0123456789abcdef');
        $this->assertFileExists($this->dir.'/app.log');
    }

    /**
     * 测试: 单个渠道失败不影响其余渠道落盘
     *
     * @return void
     */
    public function testChannelFailureDoesNotBlockOthers(): void {
        $manager=new Manager($this->config());
        $manager->write('app','info','app line');
        $manager->write('worker','info','worker line');
        mkdir($this->dir.'/app.log');
        try {
            $manager->flush();
            $this->fail('写入失败应抛异常');
        } catch(LogException) {
        }
        $this->assertStringContainsString('worker line',(string)file_get_contents($this->dir.'/worker.log'));
    }

    /**
     * 测试: 重新绑定配置前先落盘旧缓冲
     *
     * @return void
     */
    public function testConfigureFlushesPendingBuffer(): void {
        Log::configure($this->config());
        Log::info('before reconfigure');
        Log::configure($this->config());
        $this->assertStringContainsString('before reconfigure',(string)file_get_contents($this->dir.'/default.log'));
    }

    /**
     * 测试: 写入失败保留缓冲, 恢复后可再次刷盘
     *
     * @return void
     */
    public function testFlushFailureKeepsBuffer(): void {
        $manager=new Manager($this->config());
        $manager->write('app','info','kept');
        // 目标文件位置被目录占住, 追加必然失败
        mkdir($this->dir.'/app.log');
        try {
            $manager->flush();
            $this->fail('写入失败应抛异常');
        } catch(\Exception $e) {
            $this->assertStringContainsString('日志写入失败',$e->getMessage());
        }
        rmdir($this->dir.'/app.log');

        $this->assertTrue($manager->pending());
        $manager->flush();
        $this->assertStringContainsString('kept',(string)file_get_contents($this->dir.'/app.log'));
    }

    /**
     * 测试: 门面按默认渠道写入并可统一刷盘
     *
     * @return void
     */
    public function testFacadeWritesDefaultChannel(): void {
        Log::configure($this->config());
        Log::info('facade {value}',array('value'=>'ok'));
        Log::channel('debug')->warning('channel line');
        $this->assertTrue(Log::pending());
        Log::flush();

        $this->assertStringContainsString('[info] facade ok',(string)file_get_contents($this->dir.'/default.log'));
        $this->assertStringContainsString('[warning] channel line',(string)file_get_contents($this->dir.'/debug.log'));
    }

    /**
     * 递归删除临时目录
     *
     * @param string $path 路径
     * @return void
     */
    private function removePath(string $path): void {
        if(is_link($path)||is_file($path)) {
            @unlink($path);
            return;
        }
        if(!is_dir($path))
            return;
        $entries=scandir($path);
        if($entries!==false) {
            foreach($entries as $entry) {
                if($entry==='.'||$entry==='..')
                    continue;
                $this->removePath($path.'/'.$entry);
            }
        }
        @rmdir($path);
    }

}
