<?php

namespace modules\Examples\Models;

use zFramework\Core\Abstracts\Model;

#[\AllowDynamicProperties]
class Orders extends Model
{
    public $table = 'demo_orders';
    public $db    = 'local';
}
