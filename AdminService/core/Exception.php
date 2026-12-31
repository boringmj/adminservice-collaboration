<?php

namespace AdminService;

use base\Exception as BaseException;
use base\HttpStatusExceptionInterface;
use base\LogInterface;

use function error_log;
use function get_class;
use function json_encode;

class Exception extends BaseException {

    /**
     * 构造方法
     *
     * - 仅调试模式(app.debug=true)在构造时写入日志, 便于排查
     * - 生产环境依赖全局异常出口(Error::renderAndExit)记录未捕获异常, 避免已捕获/流程控制异常刷日志
     * - HTTP 状态异常属于预期控制流, 由错误出口按级别记录, 构造期不写日志
     *
     * @access public
     * @param string $message
     * @param int $error_code 错误码占位, 框架不再分配错误码
     * @param array<string,mixed> $data
     * @param \Throwable|null $previous 原始异常
     */
    public function __construct(string $message,int $error_code=0,array $data=array(),?\Throwable $previous=null) {
        parent::__construct($message,$error_code,$data,$previous);
        $this->writeDebugLog();
    }

    /**
     * 写入构造期调试日志
     *
     * - 仅在调试模式、非 HTTP 状态异常且容器可用时写入
     * - 日志写入失败回落系统错误日志, 不向输出流回显
     *
     * @access private
     * @return void
     */
    private function writeDebugLog(): void {
        if(!Error::isDebug()||$this instanceof HttpStatusExceptionInterface)
            return;
        // 容器未就绪(引导期异常 / 容器不可用)时不写日志: 与生产环境一致, 避免引导期刷日志
        $container=Error::container();
        if($container===null)
            return;
        try{
            //写入日志
            $container->get(LogInterface::class)->error(
                '{class_name}: {message} | data: {data} in {file} on line {line}, trace: {trace}',
                array(
                    'class_name'=>get_class($this),
                    'message'=>$this->getMessage(),
                    'data'=>json_encode($this->getData()),
                    'file'=>$this->getFile(),
                    'line'=>$this->getLine(),
                    'trace'=>$this->getTraceAsString()
                )
            );
        } catch(\Throwable $e) {
            // 日志写入失败走系统错误日志; 不向输出流回显, 避免破坏未发送的响应头与消息暴露
            error_log('Exception log write failed: '.get_class($e).': '.$e->getMessage());
        }
    }

}