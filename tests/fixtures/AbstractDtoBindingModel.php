<?php

namespace Tests\Fixtures;

use base\Orm\Model;

/**
 * 非可实例化模型(用于验证绑定目标校验)
 */
abstract class AbstractDtoBindingModel extends Model {

}
