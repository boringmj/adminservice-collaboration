<?php

namespace Tests;

use PHPUnit\Framework\TestCase;

use AdminService\Config\Repository;
use AdminService\Cookie;
use AdminService\Exception;
use AdminService\exception\CookieException;
use base\CookieOptions;

use function time;

/**
 * Cookie 默认属性测试
 */
class CookieTest extends TestCase {

    /**
     * 创建 Cookie 服务
     *
     * @access private
     * @param array<string,mixed> $cookie cookie 配置
     * @return Cookie
     */
    private function createCookie(array $cookie=array()): Cookie {
        return new Cookie(new Repository(array('cookie'=>$cookie)));
    }

    /**
     * 测试默认属性
     *
     * @return void
     */
    public function testDefaults(): void {
        $built=$this->createCookie()->buildAll(array('name'=>'value'));
        $this->assertTrue($built['name']['httponly']);
        $this->assertFalse($built['name']['secure']);
        $this->assertSame('Lax',$built['name']['samesite']);
    }

    /**
     * 测试显式属性覆盖默认值
     *
     * @return void
     */
    public function testExplicitOptionsOverrideDefaults(): void {
        $cookie=$this->createCookie(array('httponly'=>true,'secure'=>true,'samesite'=>'Strict'));
        $built=$cookie->buildAll(array('name'=>array(
            'value'=>'value',
            'httponly'=>false,
            'secure'=>false,
            'samesite'=>'Strict'
        )));
        $this->assertFalse($built['name']['httponly']);
        $this->assertFalse($built['name']['secure']);
        $this->assertSame('Strict',$built['name']['samesite']);
    }

    /**
     * 测试空串表示不设置 SameSite
     *
     * @return void
     */
    public function testEmptySameSiteIsAllowed(): void {
        $built=$this->createCookie(array('samesite'=>''))->buildAll(array('name'=>'value'));
        $this->assertSame('',$built['name']['samesite']);
    }

    /**
     * 测试非法 SameSite 抛出异常
     *
     * @return void
     */
    public function testInvalidSameSiteThrows(): void {
        try {
            $this->createCookie()->buildAll(array('name'=>array(
                'value'=>'value',
                'samesite'=>'Bad'
            )));
            $this->fail('非法 SameSite 应抛出异常');
        } catch(CookieException $e) {
            $this->assertInstanceOf(Exception::class,$e);
            $this->assertSame('Cookie SameSite value is invalid: Bad',$e->getMessage());
            $this->assertSame(array('samesite'=>'Bad'),$e->getData());
        }
    }

    /**
     * 测试 SameSite=None 必须配合 secure
     *
     * @return void
     */
    public function testSameSiteNoneRequiresSecure(): void {
        try {
            $this->createCookie()->buildAll(array('name'=>array(
                'value'=>'value',
                'samesite'=>'None',
                'secure'=>false
            )));
            $this->fail('SameSite=None 未配合 secure 应抛出异常');
        } catch(CookieException $e) {
            $this->assertSame('Cookie SameSite=None requires secure=true',$e->getMessage());
            $this->assertSame(array('samesite'=>'None'),$e->getData());
        }
    }

    /**
     * 测试 SameSite=None 与 secure 同时设置
     *
     * @return void
     */
    public function testSameSiteNoneWithSecureIsAllowed(): void {
        $built=$this->createCookie()->buildAll(array('name'=>array(
            'value'=>'value',
            'samesite'=>'None',
            'secure'=>true
        )));
        $this->assertSame('None',$built['name']['samesite']);
        $this->assertTrue($built['name']['secure']);
    }

    /**
     * 测试绝对过期时间原样保留
     *
     * @return void
     */
    public function testAbsoluteExpiresIsPreserved(): void {
        $expires=time()+100;
        $built=$this->createCookie()->build('name',new CookieOptions('value',$expires));
        $this->assertSame($expires,$built['expire']);
    }

    /**
     * 测试旧数组键 expire 按相对秒数处理
     *
     * @return void
     */
    public function testLegacyExpireArrayIsRelative(): void {
        $built=$this->createCookie()->buildAll(array('name'=>array(
            'value'=>'value',
            'expire'=>60
        )));
        $now=time();
        $this->assertGreaterThanOrEqual($now+59,$built['name']['expire']);
        $this->assertLessThanOrEqual($now+61,$built['name']['expire']);
    }

    /**
     * 测试非法 Cookie 名称抛出异常
     *
     * @return void
     */
    public function testInvalidNameThrows(): void {
        try {
            $this->createCookie()->build('bad name','value');
            $this->fail('非法 Cookie 名称应抛出异常');
        } catch(CookieException $e) {
            $this->assertSame('Cookie name is invalid.',$e->getMessage());
            $this->assertSame(array('name'=>'bad name'),$e->getData());
        }
    }

    /**
     * 测试值中的控制字符抛出异常
     *
     * @return void
     */
    public function testControlCharacterValueThrows(): void {
        try {
            $this->createCookie()->build('name',new CookieOptions("a\r\nb"));
            $this->fail('值中的控制字符应抛出异常');
        } catch(CookieException $e) {
            $this->assertSame('Cookie value contains control characters.',$e->getMessage());
            $this->assertSame(array('field'=>'value'),$e->getData());
        }
    }

    /**
     * 测试名称尾随换行被拒绝
     *
     * @return void
     */
    public function testTrailingNewlineNameThrows(): void {
        try {
            $this->createCookie()->build("name\n",'value');
            $this->fail('名称尾随换行应抛出异常');
        } catch(CookieException $e) {
            $this->assertSame('Cookie name is invalid.',$e->getMessage());
            $this->assertSame(array('name'=>"name\n"),$e->getData());
        }
    }

    /**
     * 测试前缀参与名称校验
     *
     * @return void
     */
    public function testPrefixIsValidated(): void {
        $cookie=$this->createCookie(array('prefix'=>'bad prefix_'));
        try {
            $cookie->build('name','value');
            $this->fail('非法前缀应抛出异常');
        } catch(CookieException $e) {
            $this->assertSame('Cookie name is invalid.',$e->getMessage());
            $this->assertSame(array('name'=>'bad prefix_name'),$e->getData());
        }
    }

    /**
     * 测试完整属性透传
     *
     * @return void
     */
    public function testAllAttributesAreMapped(): void {
        $built=$this->createCookie()->build('name',new CookieOptions(
            'value',
            123,
            '/path',
            'example.com',
            true,
            false,
            'Strict'
        ));
        $this->assertSame('value',$built['value']);
        $this->assertSame(123,$built['expire']);
        $this->assertSame('/path',$built['path']);
        $this->assertSame('example.com',$built['domain']);
        $this->assertTrue($built['secure']);
        $this->assertFalse($built['httponly']);
        $this->assertSame('Strict',$built['samesite']);
    }

    /**
     * 测试未知选项键被拒绝
     *
     * @return void
     */
    public function testUnknownOptionThrows(): void {
        try {
            $this->createCookie()->buildAll(array('name'=>array(
                'value'=>'value',
                'htponly'=>true
            )));
            $this->fail('未知选项键应抛出异常');
        } catch(CookieException $e) {
            $previous=$e->getPrevious();
            $this->assertInstanceOf(\InvalidArgumentException::class,$previous);
            $this->assertSame($previous->getMessage(),$e->getMessage());
            $data=$e->getData();
            $this->assertSame(array('value'=>'value','htponly'=>true),$data['options']);
            $this->assertSame($previous->getMessage(),$data['error']);
            $this->assertStringContainsString('htponly',$data['error']);
        }
    }

    /**
     * 测试 path / domain 中的非法字符被拒绝
     *
     * @return void
     */
    public function testPathWithInvalidCharactersThrows(): void {
        try {
            $this->createCookie()->buildAll(array('name'=>array(
                'value'=>'value',
                'path'=>'/my dir/'
            )));
            $this->fail('path 非法字符应抛出异常');
        } catch(CookieException $e) {
            $this->assertSame('Cookie path contains invalid characters.',$e->getMessage());
            $this->assertSame(array('field'=>'path'),$e->getData());
        }
    }

    /**
     * 测试 expire 与 expires 不能同时出现
     *
     * @return void
     */
    public function testExpireAndExpiresConflictThrows(): void {
        try {
            $this->createCookie()->buildAll(array('name'=>array(
                'value'=>'value',
                'expire'=>60,
                'expires'=>time()+60
            )));
            $this->fail('expire 与 expires 同时出现应抛出异常');
        } catch(CookieException $e) {
            $previous=$e->getPrevious();
            $this->assertInstanceOf(\InvalidArgumentException::class,$previous);
            $this->assertSame($previous->getMessage(),$e->getMessage());
            $data=$e->getData();
            $this->assertSame('value',$data['options']['value']);
            $this->assertSame($previous->getMessage(),$data['error']);
            $this->assertStringContainsString('expire',$data['error']);
        }
    }

    /**
     * 测试 expires/expire 只接受整数与整数字符串
     *
     * - 非数字过期时间不再静默转 0(会话 Cookie)
     * - 负数时间戳合法(用于过期删除)
     *
     * @return void
     */
    public function testExpiresAcceptsOnlyIntegers(): void {
        foreach(array('expires','expire') as $key) {
            try {
                CookieOptions::fromArray(array($key=>'abc'));
                $this->fail($key.' 非法值应抛异常');
            } catch(\InvalidArgumentException $e) {
                $this->assertStringContainsString($key,$e->getMessage());
            }
            try {
                CookieOptions::fromArray(array($key=>'1.5'));
                $this->fail($key.' 浮点字符串应抛异常');
            } catch(\InvalidArgumentException $e) {
                $this->assertStringContainsString($key,$e->getMessage());
            }
        }
        // 整数字符串与负数时间戳合法
        $this->assertSame(123,CookieOptions::fromArray(array('expires'=>'123'))->expires);
        $this->assertSame(-100,CookieOptions::fromArray(array('expires'=>-100))->expires);
        $this->assertGreaterThan(time(),CookieOptions::fromArray(array('expire'=>'60'))->expires);
    }

    /**
     * 测试 Cookie 层把非法 expires 包装为受控异常
     * @return void
     */
    public function testBuildAllWrapsInvalidExpires(): void {
        try {
            $this->createCookie()->buildAll(array('name'=>array(
                'value'=>'value',
                'expires'=>'abc'
            )));
            $this->fail('非法 expires 应抛出异常');
        } catch(CookieException $e) {
            $previous=$e->getPrevious();
            $this->assertInstanceOf(\InvalidArgumentException::class,$previous);
            $this->assertSame($previous->getMessage(),$e->getMessage());
            $data=$e->getData();
            $this->assertSame('value',$data['options']['value']);
            $this->assertSame($previous->getMessage(),$data['error']);
            $this->assertStringContainsString('expires',$data['error']);
        }
    }

}
