<?php

namespace Tests\Fixtures;

use base\Orm\Model;

/**
 * 构造函数带必填参数的模型
 */
class ModelBindingRequiredConstructorModel extends Model {

    /**
     * 构造方法
     *
     * @access public
     * @param array<string,mixed> $attributes 属性
     */
    public function __construct(array $attributes) {
        parent::__construct($attributes);
    }

}
