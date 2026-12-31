<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Config;
use AdminService\View;
use AdminService\View\Source\FileSource;
use AdminService\exception\ViewException;
use stdClass;

use function chdir;
use function dirname;
use function escapeshellarg;
use function fclose;
use function file_put_contents;
use function getcwd;
use function in_array;
use function is_file;
use function is_resource;
use function mkdir;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function stream_get_contents;
use function stream_get_wrappers;
use function stream_wrapper_register;
use function str_replace;
use function sys_get_temp_dir;
use function tempnam;
use function touch;
use function uniqid;
use function unlink;

/**
 * View 变量输出测试
 *
 * - 默认 {{var}} 必须转义，包括数组/对象 JSON 中的 HTML
 * - {{{var}}} / {{!var}} 保持不转义语义
 */
class ViewTest extends TestCase {

    /**
     * 测试文件来源指纹能探测其他进程的修改
     *
     * - PHP 的 stat 结果在进程内缓存; 不清缓存时常驻进程探测不到其他进程的部署更新
     *
     * @return void
     */
    public function testFileSourceFingerprintDetectsExternalModification(): void {
        $file=tempnam(sys_get_temp_dir(),'view_fp_');
        file_put_contents($file,'A');
        touch($file,1000);
        try {
            $source=new FileSource($file);
            $before=$source->fingerprint();
            // 同进程修改会自动清 stat 缓存, 必须经另一进程修改
            $process=proc_open(
                array(PHP_BINARY,'-d','display_errors=0',__DIR__.'/fixtures/file_modify.php',$file,'2000'),
                array(1=>array('pipe','w'),2=>array('pipe','w')),
                $pipes
            );
            $this->assertTrue(is_resource($process),'无法启动子进程');
            $stderr=(string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0,proc_close($process),$stderr);
            $this->assertNotSame($before,$source->fingerprint(),'其他进程修改文件后指纹应变化');
        } finally {
            if(is_file($file))
                unlink($file);
        }
    }

    /**
     * 默认标签输出数组时必须转义 HTML
     * @return void
     */
    public function testArrayValueIsEscapedByDefault(): void {
        $view=new View();
        $view->initWithContent(
            '{{payload}}',
            array('payload'=>array('html'=>'<script>alert(1)</script>'))
        );
        $output=$view->render();
        $this->assertStringNotContainsString('<script>',$output);
        $this->assertStringContainsString('&lt;script&gt;',$output);
    }

    /**
     * 默认标签输出对象时必须转义 HTML
     * @return void
     */
    public function testObjectValueIsEscapedByDefault(): void {
        $payload=new stdClass();
        $payload->html='<script>alert(1)</script>';
        $view=new View();
        $view->initWithContent('{{payload}}',array('payload'=>$payload));
        $output=$view->render();
        $this->assertStringNotContainsString('<script>',$output);
        $this->assertStringContainsString('&lt;script&gt;',$output);
    }

    /**
     * 原始输出标签仍不转义数组
     * @return void
     */
    public function testRawArrayValueStaysUnescaped(): void {
        $view=new View();
        $view->initWithContent(
            '{{{payload}}}',
            array('payload'=>array('html'=>'<script>alert(1)</script>'))
        );
        $this->assertStringContainsString('<script>',$view->render());
    }

    /**
     * {{!var}} 原始输出标签仍不转义数组
     * @return void
     */
    public function testRawBangArrayValueStaysUnescaped(): void {
        $view=new View();
        $view->initWithContent(
            '{{!payload}}',
            array('payload'=>array('html'=>'<script>alert(1)</script>'))
        );
        $this->assertStringContainsString('<script>',$view->render());
    }

    /**
     * 标量默认转义行为不回退
     * @return void
     */
    public function testScalarValueIsStillEscaped(): void {
        $view=new View();
        $view->initWithContent('{{name}}',array('name'=>'<b>demo</b>'));
        $this->assertSame('&lt;b&gt;demo&lt;/b&gt;',$view->render());
    }

    /**
     * 无法解析为普通文件的模板路径必须拒绝
     *
     * @return void
     */
    public function testInitRejectsUnresolvableTemplatePath(): void {
        UnreadableViewStream::register();
        $view=new View();
        try {
            $view->init('unreadableview://template');
            $this->fail('无法解析的模板路径应抛异常');
        } catch(ViewException $e) {
            $this->assertSame('Template path must be a regular file under allowed roots.',$e->getMessage());
            $this->assertSame(array('template_path'=>'unreadableview://template'),$e->getData());
        }
    }

    /**
     * 包装器路径不能绕过模板根限制
     *
     * @return void
     */
    public function testInitRejectsStreamWrapperOutsideRoots(): void {
        $dir=sys_get_temp_dir().'/as_view_stream_'.uniqid('',true);
        mkdir($dir,0755,true);
        $file=$dir.'/template.html';
        file_put_contents($file,'x');
        try {
            $view=new View();
            $wrapper='file:///'.str_replace('\\','/',$file);
            try {
                $view->init($wrapper);
                $this->fail('包装器路径应被拒绝');
            } catch(ViewException $e) {
                $this->assertSame('Template path must be a regular file under allowed roots.',$e->getMessage());
                $this->assertSame(array('template_path'=>$wrapper),$e->getData());
            }
        } finally {
            @unlink($file);
            @rmdir($dir);
        }
    }

    /**
     * 测试配置的允许根目录可以渲染模板
     *
     * @return void
     */
    public function testInitAcceptsConfiguredAllowedPath(): void {
        $dir=sys_get_temp_dir().'/as_view_allowed_'.uniqid('',true);
        mkdir($dir,0755,true);
        $file=$dir.'/template.html';
        file_put_contents($file,'Hi {{name}}');
        $configs=Config::all();
        $configs['view']['allowed_paths']=array($dir);
        set_config($configs);
        try {
            $view=new View();
            $view->init($file,array('name'=>'demo'));
            $this->assertSame('Hi demo',$view->render());
        } finally {
            load_framework_config();
            @unlink($file);
            @rmdir($dir);
        }
    }

    /**
     * 测试相对允许根目录按项目根解析, 不依赖进程工作目录
     *
     * @return void
     */
    public function testRelativeAllowedPathResolvesFromProjectRoot(): void {
        $relative='AdminService/runtime/view_allowed_'.uniqid('',true);
        $dir=dirname(__DIR__).'/'.$relative;
        mkdir($dir,0755,true);
        $file=$dir.'/template.html';
        file_put_contents($file,'relative');
        $configs=Config::all();
        $configs['view']['allowed_paths']=array($relative);
        set_config($configs);
        $cwd=getcwd();
        try {
            chdir(sys_get_temp_dir());
            $view=new View();
            $view->init($file);
            $this->assertSame('relative',$view->render());
        } finally {
            chdir($cwd);
            load_framework_config();
            @unlink($file);
            @rmdir($dir);
        }
    }

    /**
     * 测试裸文件名错误模板不会把项目根加入允许目录
     *
     * @return void
     */
    public function testBareErrorTemplateDoesNotAllowProjectRoot(): void {
        $config=new \AdminService\Config\Repository(array(
            'app'=>array(
                'path'=>'/nonexistent-app',
                'error_template'=>'error.html'
            ),
            'view'=>array('allowed_paths'=>array())
        ));
        $roots=\AdminService\View\AllowedRoots::fromConfig($config);
        $this->assertNotContains(dirname(__DIR__),$roots);
        $this->assertSame(array(),$roots);

        $config=new \AdminService\Config\Repository(array(
            'app'=>array(
                'path'=>'/nonexistent-app',
                'error_template'=>'../error.html'
            ),
            'view'=>array('allowed_paths'=>array())
        ));
        $this->assertSame(array(),\AdminService\View\AllowedRoots::fromConfig($config));
    }

    /**
     * 测试允许根目录按配置值记忆
     *
     * - 同一配置值只解析一次; 目录删除后仍复用已解析结果
     *
     * @return void
     */
    public function testAllowedRootsMemoizedByConfig(): void {
        $dir=sys_get_temp_dir().'/as_view_roots_'.uniqid('',true);
        mkdir($dir);
        $real=realpath($dir);
        $config=new \AdminService\Config\Repository(array(
            'app'=>array('path'=>$dir),
            'view'=>array('allowed_paths'=>array())
        ));
        try {
            $this->assertSame(array($real),\AdminService\View\AllowedRoots::fromConfig($config));
            rmdir($dir);
            $this->assertSame(array($real),\AdminService\View\AllowedRoots::fromConfig($config));
        } finally {
            @rmdir($dir);
            \AdminService\View\AllowedRoots::reset();
        }
    }

    /**
     * 测试配置值变化后重新解析允许根目录
     *
     * @return void
     */
    public function testAllowedRootsCacheInvalidatedByConfig(): void {
        $first=sys_get_temp_dir().'/as_view_roots_'.uniqid('',true);
        $second=sys_get_temp_dir().'/as_view_roots_'.uniqid('',true);
        mkdir($first);
        mkdir($second);
        try {
            $config=new \AdminService\Config\Repository(array(
                'app'=>array('path'=>$first),
                'view'=>array('allowed_paths'=>array())
            ));
            $this->assertSame(array(realpath($first)),\AdminService\View\AllowedRoots::fromConfig($config));
            $config=new \AdminService\Config\Repository(array(
                'app'=>array('path'=>$second),
                'view'=>array('allowed_paths'=>array())
            ));
            $this->assertSame(array(realpath($second)),\AdminService\View\AllowedRoots::fromConfig($config));
        } finally {
            @rmdir($first);
            @rmdir($second);
            \AdminService\View\AllowedRoots::reset();
        }
    }

    /**
     * 测试解析失败不记忆
     *
     * - 目录在运行期创建后, 下一次调用应能解析
     *
     * @return void
     */
    public function testAllowedRootsDoNotCacheFailedResolution(): void {
        $dir=sys_get_temp_dir().'/as_view_roots_'.uniqid('',true);
        $config=new \AdminService\Config\Repository(array(
            'app'=>array('path'=>$dir),
            'view'=>array('allowed_paths'=>array())
        ));
        $this->assertSame(array(),\AdminService\View\AllowedRoots::fromConfig($config));
        mkdir($dir);
        try {
            $this->assertSame(array(realpath($dir)),\AdminService\View\AllowedRoots::fromConfig($config));
        } finally {
            @rmdir($dir);
            \AdminService\View\AllowedRoots::reset();
        }
    }

    /**
     * 测试所有允许根目录都无法解析时拒绝模板
     *
     * @return void
     */
    public function testUnavailableRootsRejectTemplate(): void {
        $file=tempnam(sys_get_temp_dir(),'as_view_roots_');
        $configs=Config::all();
        $configs['app']['path']='/nonexistent-app';
        $configs['app']['error_template']='/nonexistent-root/error.html';
        $configs['view']['allowed_paths']=array();
        set_config($configs);
        try {
            $view=new View();
            try {
                $view->init($file);
                $this->fail('允许根不可用时应抛异常');
            } catch(ViewException $e) {
                $this->assertSame('Template allowed roots are unavailable.',$e->getMessage());
                $this->assertSame(array('template_path'=>$file),$e->getData());
            }
        } finally {
            load_framework_config();
            @unlink($file);
        }
    }

    /**
     * 文件来源自身在读取失败时抛受控异常
     *
     * @return void
     */
    public function testFileSourceThrowsWhenTemplateCannotBeRead(): void {
        UnreadableViewStream::register();
        try {
            new FileSource('unreadableview://template');
            $this->fail('模板读取失败应抛异常');
        } catch(ViewException $e) {
            $this->assertSame('Template file read failed.',$e->getMessage());
            $this->assertSame(array('template_path'=>'unreadableview://template'),$e->getData());
        }
    }

    /**
     * 允许根存在时, 本地缺失模板报文件不存在
     *
     * @return void
     */
    public function testInitMissingLocalTemplateReportsNotFound(): void {
        $path=dirname(__DIR__).'/AdminService/app/demo/view/Index/missing_'.uniqid('',true).'.html';
        $view=new View();
        try {
            $view->init($path);
            $this->fail('缺失模板应抛异常');
        } catch(ViewException $e) {
            $this->assertSame('Template file not found.',$e->getMessage());
            $this->assertSame(array('template_path'=>$path),$e->getData());
        }
    }

    /**
     * 允许根内的目录仍按非普通文件拒绝
     *
     * @return void
     */
    public function testInitRejectsDirectoryUnderAllowedRoot(): void {
        $dir=sys_get_temp_dir().'/as_view_dir_'.uniqid('',true);
        mkdir($dir.'/template.html',0755,true);
        $configs=Config::all();
        $configs['view']['allowed_paths']=array($dir);
        set_config($configs);
        try {
            $view=new View();
            try {
                $view->init($dir.'/template.html');
                $this->fail('目录应按非普通文件拒绝');
            } catch(ViewException $e) {
                $this->assertSame('Template file not found.',$e->getMessage());
                $this->assertSame(array('template_path'=>$dir.'/template.html'),$e->getData());
            }
        } finally {
            load_framework_config();
            @rmdir($dir.'/template.html');
            @rmdir($dir);
        }
    }

    /**
     * 传入已校验的真实路径时可以正常读取
     *
     * @return void
     */
    public function testFileSourceAcceptsResolvedRealPath(): void {
        $file=tempnam(sys_get_temp_dir(),'view_real_');
        file_put_contents($file,'Hi {{name}}');
        try {
            $real=realpath($file);
            $this->assertIsString($real);
            $source=new FileSource($file,$real);
            $this->assertSame($real,$source->path());
            $this->assertSame('Hi {{name}}',$source->content());
        } finally {
            if(is_file($file))
                unlink($file);
        }
    }

    /**
     * 传入真实路径时仍检查可读性
     *
     * @return void
     */
    public function testFileSourceWithResolvedPathStillRequiresReadable(): void {
        $missing=sys_get_temp_dir().'/view_missing_'.uniqid('',true).'.html';
        try {
            new FileSource($missing,$missing);
            $this->fail('不可读模板应抛异常');
        } catch(ViewException $e) {
            $this->assertSame('Template file read failed.',$e->getMessage());
            $this->assertSame(array('template_path'=>$missing),$e->getData());
        }
    }

    /**
     * 已存在但位于允许根之外的文件仍按路径越界拒绝
     *
     * @return void
     */
    public function testInitExistingFileOutsideRootsIsRejected(): void {
        $file=tempnam(sys_get_temp_dir(),'as_view_outside_');
        file_put_contents($file,'x');
        try {
            $view=new View();
            try {
                $view->init($file);
                $this->fail('允许根外模板应被拒绝');
            } catch(ViewException $e) {
                $this->assertSame('Template path is outside allowed roots.',$e->getMessage());
                $this->assertSame(array('template_path'=>$file),$e->getData());
            }
        } finally {
            @unlink($file);
        }
    }

    /**
     * 未初始化且未设置模板路径时渲染抛 ViewException
     *
     * @return void
     */
    public function testRenderWithoutTemplateThrowsViewException(): void {
        $view=new View();
        try {
            $view->render();
            $this->fail('未初始化视图应抛异常');
        } catch(ViewException $e) {
            $this->assertSame('View not initialized.',$e->getMessage());
            $this->assertSame(array(),$e->getData());
        }
    }

    /**
     * ViewException 继承通用异常基类并保留 data
     *
     * @return void
     */
    public function testViewExceptionExtendsAdminServiceException(): void {
        $exception=new ViewException('view failed',0,array('template_path'=>'demo.html'));
        $this->assertInstanceOf(\AdminService\Exception::class,$exception);
        $this->assertSame('view failed',$exception->getMessage());
        $this->assertSame(array('template_path'=>'demo.html'),$exception->getData());
        $this->assertNull($exception->getPrevious());
    }

}

/**
 * 让 is_file() 认为存在、file_get_contents() 固定失败的测试流
 */
final class UnreadableViewStream {

    /**
     * 文件路径(流协议不关心)
     * @var string
     */
    public $context;

    /**
     * 注册流协议
     *
     * @return void
     */
    public static function register(): void {
        if(!in_array('unreadableview',stream_get_wrappers(),true))
            stream_wrapper_register('unreadableview',self::class);
    }

    /**
     * 返回普通文件 stat, 让 is_file() 为真
     *
     * @param string $path
     * @param int $flags
     * @return array<string,int>
     */
    public function url_stat(string $path,int $flags): array {
        return array(
            'dev'=>0,
            'ino'=>0,
            'mode'=>0100644,
            'nlink'=>1,
            'uid'=>0,
            'gid'=>0,
            'rdev'=>0,
            'size'=>0,
            'atime'=>0,
            'mtime'=>0,
            'ctime'=>0,
            'blksize'=>-1,
            'blocks'=>-1
        );
    }

    /**
     * 固定打开失败, 让 file_get_contents() 返回 false
     *
     * @param string $path
     * @param string $mode
     * @param int $options
     * @param string|null $opened_path
     * @return bool
     */
    public function stream_open(string $path,string $mode,int $options,?string &$opened_path): bool {
        return false;
    }

}
