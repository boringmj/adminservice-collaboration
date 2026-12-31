<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

use AdminService\Config\Repository;
use AdminService\Exception;
use AdminService\File;
use AdminService\exception\FileException;

use function chmod;
use function clearstatcache;
use function feof;
use function fclose;
use function fflush;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function ftell;
use function fwrite;
use function glob;
use function in_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_resource;
use function lstat;
use function mkdir;
use function rename;
use function rmdir;
use function scandir;
use function stat;
use function strlen;
use function stream_get_wrappers;
use function stream_wrapper_register;
use function stream_wrapper_unregister;
use function symlink;
use function sys_get_temp_dir;
use function time;
use function uniqid;
use function unlink;
/**
 * File 存储测试
 *
 * - 写入前先完成编码；编码失败不能覆盖已有文件
 */
class FileTest extends TestCase {

    /**
     * 临时目录
     * @var string
     */
    private string $dir;

    /**
     * 文件配置
     * @var Repository
     */
    private Repository $config;

    /**
     * 每个测试前创建隔离目录
     * @return void
     */
    protected function setUp(): void {
        $this->dir=sys_get_temp_dir().'/adminservice_file_'.uniqid('',true);
        mkdir($this->dir,0755,true);
        $this->config=new Repository(array(
            'data'=>array(
                'path'=>$this->dir,
                'ext_name'=>'.data.json',
                'dir_mode'=>0755
            )
        ));
    }

    /**
     * 每个测试后清理临时目录
     * @return void
     */
    protected function tearDown(): void {
        $this->removePath($this->dir);
    }

    /**
     * 递归删除临时目录(缓存测试会创建子目录)
     *
     * @access private
     * @param string $path 文件或目录
     * @return void
     */
    private function removePath(string $path): void {
        if(is_dir($path)) {
            foreach(scandir($path)?:array() as $child) {
                if($child==='.'||$child==='..')
                    continue;
                $this->removePath($path.'/'.$child);
            }
            rmdir($path);
            return;
        }
        if(is_file($path)||is_link($path))
            unlink($path);
    }

    /**
     * 正常写入后重新读取
     * @return void
     */
    public function testNormalWriteStillWorks(): void {
        $file=new File('normal',$this->config);
        $file->set('name','demo',true);
        $file->set('count',2,true);

        $reloaded=new File('normal',$this->config);
        $this->assertSame('demo',$reloaded->get('name'));
        $this->assertSame(2,$reloaded->get('count'));
    }

    /**
     * 编码失败必须抛异常
     * @return void
     */
    public function testWriteFailureThrowsException(): void {
        $file=new File('encode_failure',$this->config);
        try {
            $file->set('bad',"\xB1\x31",true);
            $this->fail('Encoding failure should throw FileException.');
        } catch(FileException $e) {
            $this->assertStringContainsString('File encode failed',$e->getMessage());
            $this->assertSame($this->dir.'/encode_failure.data.json',$e->getData()['file_path']);
            $this->assertArrayHasKey('json_error',$e->getData());
        }
    }

    /**
     * 编码失败不能截断已有文件
     * @return void
     */
    public function testWriteFailureDoesNotTruncateExistingFile(): void {
        $file=new File('keep_previous',$this->config);
        $file->set('ok',array('a'=>1),true);
        $path=$this->dir.'/keep_previous.data.json';
        $before=file_get_contents($path);

        try {
            $file->set('bad',"\xB1\x31",true);
            $this->fail('Encoding failure should throw an exception.');
        } catch(FileException) {
        }

        $this->assertSame($before,file_get_contents($path));
    }

    /**
     * 显式 null 是有效值, 不能回落默认值
     * @return void
     */
    public function testGetKeepsExplicitNull(): void {
        $file=new File('explicit_null',$this->config);
        $file->set('nullable',null,true);

        $this->assertNull($file->get('nullable','fallback'));
        $this->assertSame('fallback',$file->get('missing','fallback'));
    }

    /**
     * 删除显式 null 值必须真正移除键并持久化
     * @return void
     */
    public function testDeleteRemovesExplicitNull(): void {
        $file=new File('delete_null',$this->config);
        $file->set('nullable',null,true);
        $file->delete('nullable',true);

        $this->assertSame('fallback',$file->get('nullable','fallback'));
        $this->assertSame(array(),$file->all(true));
        $reloaded=new File('delete_null',$this->config);
        $this->assertSame('fallback',$reloaded->get('nullable','fallback'));
        $this->assertSame(array(),$reloaded->all(true));
    }

    /**
     * 删除失败不能假装成功
     *
     * - 用测试流包装器固定 unlink 失败, 不依赖 Windows/Linux 的只读属性差异
     *
     * @return void
     */
    public function testDestroyFailureThrowsException(): void {
        $scheme='adminserviceunlinkfail';
        if(in_array($scheme,stream_get_wrappers(),true))
            stream_wrapper_unregister($scheme);
        $registered=stream_wrapper_register($scheme,UnlinkFailureStream::class);
        $this->assertTrue($registered,'无法注册删除失败测试流包装器');

        try {
            $file=new File('destroy_failure',$this->config);
            $file->set('x',1,true);
            $property=new ReflectionProperty(File::class,'file_path');
            $property->setAccessible(true);
            $property->setValue($file,$scheme.'://file');

            try {
                $file->destroy();
                $this->fail('Destroy failure should throw FileException.');
            } catch(FileException $e) {
                $this->assertSame('File destroy failed: '.$scheme.'://file, please check the file permission.',$e->getMessage());
                $this->assertSame($scheme.'://file',$e->getData()['file_path']);
                $this->assertNull($e->getPrevious());
            }
        } finally {
            if(in_array($scheme,stream_get_wrappers(),true))
                stream_wrapper_unregister($scheme);
        }
    }

    /**
     * 删除抛出非框架异常时包装为文件销毁失败并保留 previous 与错误文本
     * @return void
     */
    public function testDestroyThrowableIsWrappedAsDestroyFailure(): void {
        $scheme='adminserviceunlinkfail';
        if(in_array($scheme,stream_get_wrappers(),true))
            stream_wrapper_unregister($scheme);
        UnlinkFailureStream::$throwUnlink=true;
        $registered=stream_wrapper_register($scheme,UnlinkFailureStream::class);
        $this->assertTrue($registered,'无法注册删除异常测试流包装器');

        try {
            $file=new File('destroy_throw',$this->config);
            $file->set('x',1,true);
            $property=new ReflectionProperty(File::class,'file_path');
            $property->setAccessible(true);
            $property->setValue($file,$scheme.'://file');

            try {
                $file->destroy();
                $this->fail('Destroy throwable should be wrapped as a file destroy failure.');
            } catch(FileException $e) {
                $this->assertSame('File destroy failed: '.$scheme.'://file, please check the file permission.',$e->getMessage());
                $this->assertSame($scheme.'://file',$e->getData()['file_path']);
                $this->assertSame('unlink failed',$e->getData()['exception']);
                $previous=$e->getPrevious();
                $this->assertInstanceOf(RuntimeException::class,$previous);
                $this->assertSame('unlink failed',$previous->getMessage());
            }
        } finally {
            UnlinkFailureStream::$throwUnlink=false;
            if(in_array($scheme,stream_get_wrappers(),true))
                stream_wrapper_unregister($scheme);
        }
    }

    /**
     * 目录创建失败必须抛受控异常并保留目录上下文
     * @return void
     */
    public function testDirectoryCreateFailureThrowsException(): void {
        $blocked=$this->dir.'/blocked';
        file_put_contents($blocked,'x');
        $config=new Repository(array(
            'data'=>array(
                'path'=>$blocked,
                'ext_name'=>'.data.json',
                'dir_mode'=>0755
            )
        ));
        try {
            new File('nested',$config);
            $this->fail('Directory create failure should throw FileException.');
        } catch(FileException $e) {
            $this->assertStringContainsString('File directory create failed: '.$blocked,$e->getMessage());
            $this->assertSame($blocked,$e->getData()['dir']);
        }
    }

    /**
     * 写入目标不可写时抛受控异常
     * @return void
     */
    public function testWriteTargetFailureThrowsException(): void {
        $target=$this->dir.'/write_target';
        mkdir($target);
        $config=new Repository(array(
            'data'=>array(
                'path'=>$this->dir,
                'ext_name'=>'',
                'dir_mode'=>0755
            )
        ));
        try {
            $file=new File('write_target',$config);
            try {
                $file->set('x',1,true);
                $this->fail('Write target failure should throw FileException.');
            } catch(FileException $e) {
                $this->assertStringContainsString('File write failed: '.$this->dir.'/write_target',$e->getMessage());
                $this->assertSame($this->dir.'/write_target',$e->getData()['file_path']);
            }
        } finally {
            if(is_dir($target))
                rmdir($target);
        }
    }

    /**
     * save() 未初始化抛 FileException
     * @return void
     */
    public function testSaveUninitializedThrowsFileException(): void {
        $file=new File('save_uninitialized',$this->config);
        $file->set('x',1,true);
        $file->destroy();
        $this->expectException(FileException::class);
        $this->expectExceptionMessage('File not saved, please use init() to initialize.');
        $file->save();
    }

    /**
     * 测试: 显式文件名只写入 data.path
     *
     * @return void
     */
    public function testExplicitFileUsesDataPath(): void {
        $file=new File('explicit',$this->config);
        $property=new ReflectionProperty(File::class,'file_path');
        $property->setAccessible(true);

        $this->assertSame($this->dir.'/explicit.data.json',$property->getValue($file));
    }

    /**
     * 原子替换写入后重新读取一致, 且不残留临时文件
     *
     * @return void
     */
    public function testAtomicWriteReplacesFileWithoutTemporaryLeftover(): void {
        $file=new File('atomic_replace',$this->config);
        $file->set('name','first',true);
        $file->set('name','second',true);

        $reloaded=new File('atomic_replace',$this->config);
        $this->assertSame('second',$reloaded->get('name'));
        $this->assertSame(array(),glob($this->dir.'/.filetmp_*')?:array());
    }

    /**
     * 替换失败时保留旧文件并清理临时文件
     *
     * - 用测试流包装器固定 rename 失败, 不依赖 Windows/Linux 的文件占用差异
     *
     * @return void
     */
    public function testReplaceFailureKeepsExistingFileAndCleansTemporaryFile(): void {
        $scheme='adminservicefiletest';
        if(in_array($scheme,stream_get_wrappers(),true))
            stream_wrapper_unregister($scheme);
        ReplaceFailureStream::$root=$this->dir;
        ReplaceFailureStream::$failRename=false;
        ReplaceFailureStream::$failOpen=false;
        ReplaceFailureStream::$shortWrite=false;
        ReplaceFailureStream::$throwRename=false;
        $registered=stream_wrapper_register($scheme,ReplaceFailureStream::class);
        $this->assertTrue($registered,'无法注册替换失败测试流包装器');

        try {
            $config=new Repository(array(
                'data'=>array(
                    'path'=>$scheme.'://root',
                    'ext_name'=>'.data.json',
                    'dir_mode'=>0755
                )
            ));
            $file=new File('replace_failure',$config);
            $file->set('name','old',true);
            $real_path=$this->dir.'/replace_failure.data.json';
            $before=file_get_contents($real_path);

            ReplaceFailureStream::$failRename=true;
            try {
                $file->set('name','new',true);
                $this->fail('Replace failure should throw an exception.');
            } catch(FileException $e) {
                $this->assertStringContainsString('File write failed: '.$scheme.'://root/replace_failure.data.json',$e->getMessage());
                $this->assertStringContainsString('target is locked',$e->getMessage());
                $this->assertSame($scheme.'://root/replace_failure.data.json',$e->getData()['file_path']);
                $this->assertArrayHasKey('temp_path',$e->getData());
            }

            $this->assertSame($before,file_get_contents($real_path));
            $this->assertSame(array(),glob($this->dir.'/.filetmp_*')?:array());
        } finally {
            ReplaceFailureStream::$failRename=false;
            if(in_array($scheme,stream_get_wrappers(),true))
                stream_wrapper_unregister($scheme);
        }
    }

    /**
     * 临时文件部分写入时保留旧文件并清理临时文件
     *
     * @return void
     */
    public function testPartialTemporaryWriteKeepsExistingFileAndCleansTemporaryFile(): void {
        $scheme='adminservicefiletest';
        if(in_array($scheme,stream_get_wrappers(),true))
            stream_wrapper_unregister($scheme);
        ReplaceFailureStream::$root=$this->dir;
        ReplaceFailureStream::$failRename=false;
        ReplaceFailureStream::$failOpen=false;
        ReplaceFailureStream::$shortWrite=false;
        ReplaceFailureStream::$throwRename=false;
        $registered=stream_wrapper_register($scheme,ReplaceFailureStream::class);
        $this->assertTrue($registered,'无法注册部分写入测试流包装器');

        try {
            $config=new Repository(array(
                'data'=>array(
                    'path'=>$scheme.'://root',
                    'ext_name'=>'.data.json',
                    'dir_mode'=>0755
                )
            ));
            $file=new File('partial_write',$config);
            $file->set('name','old',true);
            $real_path=$this->dir.'/partial_write.data.json';
            $before=file_get_contents($real_path);

            ReplaceFailureStream::$shortWrite=true;
            try {
                $file->set('name','new value that is long enough',true);
                $this->fail('Partial temporary write should throw an exception.');
            } catch(FileException $e) {
                $this->assertSame('File write incomplete: '.$scheme.'://root/partial_write.data.json.',$e->getMessage());
                $this->assertSame($scheme.'://root/partial_write.data.json',$e->getData()['file_path']);
                $this->assertArrayHasKey('expected',$e->getData());
                $this->assertArrayHasKey('written',$e->getData());
            }

            $this->assertSame($before,file_get_contents($real_path));
            $this->assertSame(array(),glob($this->dir.'/.filetmp_*')?:array());
        } finally {
            ReplaceFailureStream::$shortWrite=false;
            if(in_array($scheme,stream_get_wrappers(),true))
                stream_wrapper_unregister($scheme);
        }
    }

    /**
     * 临时文件创建失败时保留旧文件并清理临时文件
     *
     * @return void
     */
    public function testTemporaryFileOpenFailureKeepsExistingFileAndCleansTemporaryFile(): void {
        $scheme='adminservicefiletest';
        if(in_array($scheme,stream_get_wrappers(),true))
            stream_wrapper_unregister($scheme);
        ReplaceFailureStream::$root=$this->dir;
        ReplaceFailureStream::$failRename=false;
        ReplaceFailureStream::$failOpen=false;
        ReplaceFailureStream::$shortWrite=false;
        ReplaceFailureStream::$throwRename=false;
        $registered=stream_wrapper_register($scheme,ReplaceFailureStream::class);
        $this->assertTrue($registered,'无法注册写入失败测试流包装器');

        try {
            $config=new Repository(array(
                'data'=>array(
                    'path'=>$scheme.'://root',
                    'ext_name'=>'.data.json',
                    'dir_mode'=>0755
                )
            ));
            $file=new File('open_failure',$config);
            $file->set('name','old',true);
            $real_path=$this->dir.'/open_failure.data.json';
            $before=file_get_contents($real_path);

            ReplaceFailureStream::$failOpen=true;
            try {
                $file->set('name','new',true);
                $this->fail('Temporary file open failure should throw an exception.');
            } catch(FileException $e) {
                $this->assertSame('File write failed: '.$scheme.'://root/open_failure.data.json, please check the file or directory permission.',$e->getMessage());
                $this->assertSame($scheme.'://root/open_failure.data.json',$e->getData()['file_path']);
            }

            $this->assertSame($before,file_get_contents($real_path));
            $this->assertSame(array(),glob($this->dir.'/.filetmp_*')?:array());
        } finally {
            ReplaceFailureStream::$failOpen=false;
            if(in_array($scheme,stream_get_wrappers(),true))
                stream_wrapper_unregister($scheme);
        }
    }

    /**
     * 替换时抛出的非框架异常包装为文件写入失败
     *
     * @return void
     */
    public function testRenameThrowableIsWrappedAsWriteFailure(): void {
        $scheme='adminservicefiletest';
        if(in_array($scheme,stream_get_wrappers(),true))
            stream_wrapper_unregister($scheme);
        ReplaceFailureStream::$root=$this->dir;
        ReplaceFailureStream::$failRename=false;
        ReplaceFailureStream::$failOpen=false;
        ReplaceFailureStream::$throwRename=false;
        ReplaceFailureStream::$shortWrite=false;
        $registered=stream_wrapper_register($scheme,ReplaceFailureStream::class);
        $this->assertTrue($registered,'无法注册替换异常测试流包装器');

        try {
            $config=new Repository(array(
                'data'=>array(
                    'path'=>$scheme.'://root',
                    'ext_name'=>'.data.json',
                    'dir_mode'=>0755
                )
            ));
            $file=new File('rename_throw',$config);
            $file->set('name','old',true);
            $real_path=$this->dir.'/rename_throw.data.json';
            $before=file_get_contents($real_path);

            ReplaceFailureStream::$throwRename=true;
            try {
                $file->set('name','new',true);
                $this->fail('Rename throwable should be wrapped as a file write failure.');
            } catch(FileException $e) {
                $this->assertSame('File write failed: '.$scheme.'://root/rename_throw.data.json, please check the file permission.',$e->getMessage());
                $this->assertSame($scheme.'://root/rename_throw.data.json',$e->getData()['file_path']);
                $this->assertSame('rename failed',$e->getData()['exception']);
                $previous=$e->getPrevious();
                $this->assertInstanceOf(RuntimeException::class,$previous);
                $this->assertSame('rename failed',$previous->getMessage());
            }

            $this->assertSame($before,file_get_contents($real_path));
            $this->assertSame(array(),glob($this->dir.'/.filetmp_*')?:array());
        } finally {
            ReplaceFailureStream::$throwRename=false;
            if(in_array($scheme,stream_get_wrappers(),true))
                stream_wrapper_unregister($scheme);
        }
    }

    /**
     * 已有文件权限位在原子替换后保持
     *
     * @return void
     */
    public function testExistingFilePermissionsArePreserved(): void {
        if(DIRECTORY_SEPARATOR!=='/')
            $this->markTestSkipped('Windows 不支持完整的 POSIX 权限位');
        $file=new File('permissions',$this->config);
        $file->set('x',1,true);
        $path=$this->dir.'/permissions.data.json';
        chmod($path,0600);
        clearstatcache(true,$path);

        $file->set('x',2,true);

        clearstatcache(true,$path);
        $this->assertSame(0600,fileperms($path)&0777);
    }

    /**
     * 只读目标文件拒绝覆盖
     *
     * @return void
     */
    public function testReadOnlyTargetIsRejected(): void {
        if(function_exists('posix_geteuid')&&posix_geteuid()===0)
            $this->markTestSkipped('root 可写只读文件, 不验证权限位');
        $file=new File('readonly',$this->config);
        $file->set('x',1,true);
        $path=$this->dir.'/readonly.data.json';
        chmod($path,0444);
        try {
            try {
                $file->set('x',2,true);
                $this->fail('Read-only target should reject replacement.');
            } catch(FileException $e) {
                $this->assertSame('File write failed: '.$path.', please check the file permission.',$e->getMessage());
                $this->assertSame($path,$e->getData()['file_path']);
            }
            $this->assertSame('{"x":1}',file_get_contents($path));
        } finally {
            chmod($path,0644);
        }
    }

    /**
     * 符号链接目标保持链接本身并更新实际文件
     *
     * @return void
     */
    public function testSymlinkTargetIsPreserved(): void {
        $target=$this->dir.'/symlink_target.data.json';
        file_put_contents($target,'{"name":"old"}');
        $link=$this->dir.'/symlink.data.json';
        if(!@symlink($target,$link))
            $this->markTestSkipped('当前环境不支持创建符号链接');
        try {
            $file=new File('symlink',$this->config);
            $file->set('name','new',true);
            $this->assertTrue(is_link($link));
            $this->assertSame('{"name":"new"}',file_get_contents($target));
        } finally {
            if(is_link($link))
                unlink($link);
        }
    }

    /**
     * 无法解析的符号链接拒绝写入并保留链接
     *
     * @return void
     */
    public function testUnresolvableSymlinkTargetIsRejected(): void {
        $target=$this->dir.'/missing_symlink_target.data.json';
        $link=$this->dir.'/dangling.data.json';
        if(!@symlink($target,$link))
            $this->markTestSkipped('当前环境不支持创建符号链接');
        try {
            $file=new File('dangling',$this->config);
            try {
                $file->set('name','new',true);
                $this->fail('Unresolvable symlink target should reject writing.');
            } catch(FileException $e) {
                $this->assertSame('File write failed: '.$this->dir.'/dangling.data.json, cannot resolve symbolic link target.',$e->getMessage());
                $this->assertSame($this->dir.'/dangling.data.json',$e->getData()['file_path']);
            }
            $this->assertTrue(is_link($link));
            $this->assertFalse(is_file($target));
        } finally {
            if(is_link($link))
                unlink($link);
        }
    }

    /**
     * destroy() 后再保存走未初始化异常
     *
     * @return void
     */
    public function testSetSaveAfterDestroyThrowsNotInitialized(): void {
        $file=new File('destroyed_set',$this->config);
        $file->set('x',1,true);
        $file->destroy();
        $this->expectException(FileException::class);
        $this->expectExceptionMessage('File not saved, please use init() to initialize.');
        $file->set('y',2,true);
    }

    /**
     * FileException 继承通用异常基类并保留 data
     *
     * @return void
     */
    public function testFileExceptionExtendsBaseException(): void {
        $exception=new FileException('文件失败',0,array('file_path'=>'target'));
        $this->assertInstanceOf(Exception::class,$exception);
        $this->assertSame(array('file_path'=>'target'),$exception->getData());
        $this->assertNull($exception->getPrevious());
    }

}

/**
 * 只用于 FileTest 的流包装器: is_file() 返回 true, unlink() 固定失败
 */
final class UnlinkFailureStream {

    /**
     * PHP 流包装器上下文
     * @var mixed
     */
    public $context;

    /**
     * 是否让 unlink() 抛出异常
     * @var bool
     */
    public static bool $throwUnlink=false;

    /**
     * 提供文件 stat, 让 is_file() 认定目标存在
     *
     * @param string $path
     * @param int $flags
     * @return array|false
     */
    public function url_stat(string $path,int $flags): array|false {
        $now=time();
        return array(
            0=>0,
            1=>0,
            2=>0100644,
            3=>1,
            4=>0,
            5=>0,
            6=>0,
            7=>2,
            8=>$now,
            9=>$now,
            10=>$now,
            11=>-1,
            12=>-1,
            'dev'=>0,
            'ino'=>0,
            'mode'=>0100644,
            'nlink'=>1,
            'uid'=>0,
            'gid'=>0,
            'rdev'=>0,
            'size'=>2,
            'atime'=>$now,
            'mtime'=>$now,
            'ctime'=>$now,
            'blksize'=>-1,
            'blocks'=>-1
        );
    }

    /**
     * 固定返回删除失败, 按开关抛异常
     *
     * @param string $path
     * @return bool
     */
    public function unlink(string $path): bool {
        if(self::$throwUnlink)
            throw new RuntimeException('unlink failed');
        return false;
    }

}

/**
 * 只用于 FileTest 的流包装器: 映射本地目录, 可切换 rename() 失败
 */
final class ReplaceFailureStream {

    /**
     * PHP 流包装器上下文
     * @var mixed
     */
    public $context;

    /**
     * 映射的本地目录
     * @var string
     */
    public static string $root='';

    /**
     * 是否让 rename() 返回失败
     * @var bool
     */
    public static bool $failRename=false;

    /**
     * 是否让 stream_open() 失败
     * @var bool
     */
    public static bool $failOpen=false;

    /**
     * 是否让 stream_write() 只写入部分内容
     * @var bool
     */
    public static bool $shortWrite=false;

    /**
     * 是否让 rename() 抛出异常
     * @var bool
     */
    public static bool $throwRename=false;

    /**
     * 打开的文件句柄
     * @var resource|null
     */
    private $handle=null;

    /**
     * 把包装器路径映射为本地路径
     *
     * @param string $path
     * @return string
     */
    private function real(string $path): string {
        $prefix='adminservicefiletest://root';
        return self::$root.substr($path,strlen($prefix));
    }

    /**
     * 提供本地路径的 stat
     *
     * @param string $path
     * @param int $flags
     * @return array|false
     */
    public function url_stat(string $path,int $flags): array|false {
        $real=$this->real($path);
        if(($flags&STREAM_URL_STAT_LINK)!==0)
            return @lstat($real);
        if(!is_file($real)&&!is_dir($real))
            return false;
        return @stat($real);
    }

    /**
     * 创建本地目录
     *
     * @param string $path
     * @param int $mode
     * @param int $options
     * @return bool
     */
    public function mkdir(string $path,int $mode,int $options): bool {
        return @mkdir($this->real($path),$mode,($options&STREAM_MKDIR_RECURSIVE)!==0);
    }

    /**
     * 删除本地文件
     *
     * @param string $path
     * @return bool
     */
    public function unlink(string $path): bool {
        return @unlink($this->real($path));
    }

    /**
     * 替换本地文件; 测试可固定返回失败
     *
     * @param string $from
     * @param string $to
     * @return bool
     */
    public function rename(string $from,string $to): bool {
        if(self::$failRename)
            return false;
        if(self::$throwRename)
            throw new RuntimeException('rename failed');
        return @rename($this->real($from),$this->real($to));
    }

    /**
     * 打开本地文件
     *
     * @param string $path
     * @param string $mode
     * @param int $options
     * @param string|null $opened_path
     * @return bool
     */
    public function stream_open(string $path,string $mode,int $options,?string &$opened_path): bool {
        if(self::$failOpen)
            return false;
        $this->handle=@fopen($this->real($path),$mode);
        return $this->handle!==false;
    }

    /**
     * 写入句柄
     *
     * @param string $data
     * @return int
     */
    public function stream_write(string $data): int {
        if(self::$shortWrite)
            return intdiv(strlen($data),2);
        $written=@fwrite($this->handle,$data);
        return $written===false?0:$written;
    }

    /**
     * 读取句柄
     *
     * @param int $count
     * @return string
     */
    public function stream_read(int $count): string {
        $read=@fread($this->handle,$count);
        return $read===false?'':$read;
    }

    /**
     * 是否到达文件尾
     *
     * @return bool
     */
    public function stream_eof(): bool {
        return feof($this->handle);
    }

    /**
     * 刷新句柄缓冲
     *
     * @return bool
     */
    public function stream_flush(): bool {
        return fflush($this->handle);
    }

    /**
     * 关闭句柄
     *
     * @return void
     */
    public function stream_close(): void {
        if(is_resource($this->handle))
            fclose($this->handle);
        $this->handle=null;
    }

    /**
     * 提供句柄 stat
     *
     * @return array|false
     */
    public function stream_stat(): array|false {
        return @fstat($this->handle);
    }

    /**
     * 当前偏移
     *
     * @return int
     */
    public function stream_tell(): int {
        return (int)ftell($this->handle);
    }

    /**
     * 跳转偏移
     *
     * @param int $offset
     * @param int $whence
     * @return bool
     */
    public function stream_seek(int $offset,int $whence=SEEK_SET): bool {
        return fseek($this->handle,$offset,$whence)===0;
    }

    /**
     * 同步本地文件权限
     *
     * @param string $path
     * @param int $option
     * @param mixed $value
     * @return bool
     */
    public function stream_metadata(string $path,int $option,mixed $value): bool {
        if($option===STREAM_META_ACCESS)
            return @chmod($this->real($path),(int)$value);
        return false;
    }

    /**
     * 不提供额外流选项
     *
     * @param int $option
     * @param int $arg1
     * @param int $arg2
     * @return bool
     */
    public function stream_set_option(int $option,int $arg1,int $arg2): bool {
        return false;
    }

}
