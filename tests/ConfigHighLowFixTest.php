<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Cache\EnvCache;
use AdminService\Config\Env;
use AdminService\Config\Repository;
use AdminService\Exception;
use AdminService\File;
use AdminService\exception\FileException;
use AdminService\Runtime;
use AdminService\View\Parser\Lexer;

use function array_column;
use function array_filter;
use function array_values;
use function dirname;
use function file_put_contents;
use function getenv;
use function is_dir;
use function is_file;
use function mkdir;
use function putenv;
use function rmdir;
use function str_replace;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

/**
 * 配置、文件、视图与运行时低风险缺陷回归测试
 */
class ConfigHighLowFixTest extends TestCase {

    /**
     * 合法 JSON 标量不能绕过解码失败检查抛 TypeError
     *
     * @return void
     */
    public function testFileRejectsNonArrayJsonWithDecodeError(): void {
        $dir=sys_get_temp_dir().'/as_file_scalar_'.uniqid('',true);
        mkdir($dir,0755,true);
        $config=new Repository(array(
            'data'=>array(
                'path'=>$dir,
                'ext_name'=>'.data.json',
                'dir_mode'=>0755
            )
        ));
        $path=$dir.'/scalar.data.json';
        try {
            foreach(array('123','"x"','false','true','null') as $content) {
                file_put_contents($path,$content);
                try {
                    new File('scalar',$config);
                    $this->fail('JSON 标量应抛解码失败异常: '.$content);
                } catch(FileException $e) {
                    $this->assertStringContainsString('File decode failed',$e->getMessage(),'JSON 标量异常消息: '.$content);
                    $this->assertStringContainsString($path,$e->getMessage(),'错误信息应包含文件路径');
                    $this->assertSame($path,$e->getData()['file_path']);
                }
            }
        } finally {
            if(is_file($path))
                unlink($path);
            if(is_dir($dir))
                rmdir($dir);
        }
    }

    /**
     * 未闭合定界符必须抛带模板标识与行号的语法异常
     *
     * @return void
     */
    public function testLexerRejectsUnclosedDelimiters(): void {
        $lexer=new Lexer();
        $cases=array(
            array("A\n{{ name",'demo.html','line 2'),
            array("A\nB\n{{{ raw",'triple.html','line 3'),
            array("{{if \$ok}}\nC\n{{ \$name",'after.html','line 3')
        );
        foreach($cases as [$source,$label,$line]) {
            try {
                $lexer->tokenize($source,$label);
                $this->fail('未闭合定界符应抛异常: '.$label);
            } catch(Exception $e) {
                $this->assertStringContainsString($label,$e->getMessage());
                $this->assertStringContainsString($line,$e->getMessage());
            }
        }
    }

    /**
     * 单花括号与已有转义、原始输出语法保持原语义
     *
     * @return void
     */
    public function testLexerKeepsSingleBracesAndExistingSyntax(): void {
        $lexer=new Lexer();
        $tokens=$lexer->tokenize('a { b } {{name}} {{!raw}} {{{raw}}}');
        $this->assertSame('a { b } ',$tokens[0]['value']);
        $tags=array_values(array_filter($tokens,static fn(array $token): bool => $token['type']==='tag'));
        $this->assertSame(array('name','raw','raw'),array_column($tags,'value'));
        $this->assertSame(array(false,true,true),array_column($tags,'raw'));
    }

    /**
     * Runtime 路径折叠到根后回落默认目录, 合法相对路径保持
     *
     * @return void
     */
    public function testRuntimeNormalizesDotSegmentsBeforeRootFallback(): void {
        $default=str_replace('\\','/',dirname(__DIR__).'/AdminService/runtime');
        foreach(array('/tmp/..','/tmp/../..','C:/foo/../..','C:\\foo\\..\\..','/a/./../..','C:/..') as $value) {
            $this->assertSame($default,Runtime::path(new Env('RUNTIME_PATH='.$value)),'RUNTIME_PATH='.$value);
        }
        $this->assertSame('../shared/runtime/cache',Runtime::path(new Env('RUNTIME_PATH=../shared/runtime/cache')));
        $this->assertSame('/var/runtime/cache',Runtime::path(new Env('RUNTIME_PATH=/var/tmp/../runtime/./cache/')));
        $this->assertSame('C:/runtime',Runtime::path(new Env('RUNTIME_PATH=C:/foo/../runtime/.')));
        $this->assertSame('runtime/cache',Runtime::path(new Env('RUNTIME_PATH=./runtime/cache')));
    }

    /**
     * 解析后来源文件变化时不能写入旧值快照
     *
     * @return void
     */
    public function testEnvCacheRejectsStaleSnapshotOnSourceRace(): void {
        $env_file=tempnam(sys_get_temp_dir(),'as_env_race_');
        $cache_file=sys_get_temp_dir().'/as_env_race_'.uniqid('',true).'.php';
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        try {
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$cache_file);
            file_put_contents($env_file,"KEY=old\n");
            $env_old=Env::fromFile($env_file);
            // 模拟解析完成到写入前来源文件被替换
            file_put_contents($env_file,"KEY=new\n");
            $this->assertFalse(EnvCache::write($env_file,$env_old),'来源已变化时不应写入旧值快照');
            $this->assertFalse(is_file($cache_file),'不一致时不应落盘快照');
            $this->assertSame('missing',EnvCache::status($env_file)['status']);

            $env_new=Env::fromFile($env_file);
            $this->assertTrue(EnvCache::write($env_file,$env_new));
            $this->assertSame('valid',EnvCache::status($env_file)['status']);

            file_put_contents($env_file,"KEY=newer\n");
            $this->assertFalse(EnvCache::write($env_file,$env_new),'来源再次变化时不应覆盖旧快照');
            $this->assertSame('stale',EnvCache::status($env_file)['status'],'旧快照不能因不一致写入被误判有效');
        } finally {
            if($previous_cache===false)
                putenv('ADMINSERVICE_TEST_ENV_CACHE');
            else
                putenv('ADMINSERVICE_TEST_ENV_CACHE='.$previous_cache);
            if(is_file($cache_file))
                unlink($cache_file);
            if(is_file($env_file))
                unlink($env_file);
        }
    }

    /**
     * 来源文件在写入前变成非法内容时返回失败而不是抛解析异常
     *
     * @access public
     * @return void
     */
    public function testEnvCacheWriteReturnsFalseWhenSourceBecomesMalformed(): void {
        $env_file=tempnam(sys_get_temp_dir(),'as_env_bad_');
        $cache_file=sys_get_temp_dir().'/as_env_bad_'.uniqid('',true).'.php';
        $previous_cache=getenv('ADMINSERVICE_TEST_ENV_CACHE');
        try {
            putenv('ADMINSERVICE_TEST_ENV_CACHE='.$cache_file);
            file_put_contents($env_file,"KEY=old\n");
            $env_old=Env::fromFile($env_file);
            file_put_contents($env_file,"BROKEN_LINE_WITHOUT_EQUALS\n");
            $this->assertFalse(EnvCache::write($env_file,$env_old));
            $this->assertFalse(is_file($cache_file),'解析失败时不应写入快照');
        } finally {
            if($previous_cache===false)
                putenv('ADMINSERVICE_TEST_ENV_CACHE');
            else
                putenv('ADMINSERVICE_TEST_ENV_CACHE='.$previous_cache);
            if(is_file($cache_file))
                unlink($cache_file);
            if(is_file($env_file))
                unlink($env_file);
        }
    }

    /**
     * UNC 共享根之上的 .. 不得越过 server/share 边界
     *
     * @access public
     * @return void
     */
    public function testRuntimeKeepsUncShareRootBoundary(): void {
        $this->assertSame(
            '//server/share/other',
            Runtime::path(new Env('RUNTIME_PATH=//server/share/../other'))
        );
        $this->assertSame(
            '//server/share',
            Runtime::path(new Env('RUNTIME_PATH=//server/share/../../..'))
        );
    }

}
