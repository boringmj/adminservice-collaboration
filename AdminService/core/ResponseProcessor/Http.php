<?php

namespace AdminService\ResponseProcessor;

use AdminService\Exception;
use base\AbstractResponseProcessor;
use base\ResponseDtoInterface;

use function is_array;
use function is_bool;
use function is_numeric;
use function is_object;
use function is_string;
use function json_encode;
use function json_last_error_msg;

/**
 * HTTP响应处理器
 */
class Http extends AbstractResponseProcessor {
   
    /**
     * 处理响应数据
     *
     * @access public
     * @return void
     */
    public function handle(): void {
        $temp=$this->getResponse()->body();
        // 响应 DTO 先转数组, 输出字段由 toArray() 决定
        if($temp instanceof ResponseDtoInterface)
            $temp=$temp->toArray();
        // 将bool值转为字面量
        if(is_bool($temp)) $temp=$temp?'true':'false';
        // 如果是数字型则转为字符串
        if(is_numeric($temp)) $temp=(string)$temp;
        // 如果是数组或对象则转为json字符串
        if(is_array($temp)||is_object($temp)) {
            $temp=json_encode($temp);
            if($temp===false)
                throw new Exception('HTTP 响应序列化失败: '.json_last_error_msg());
        }
        // 如果是字符串则直接返回
        if(is_string($temp)) {
            $this->getResponse()->rendered($temp);
            return;
        }
    }

}