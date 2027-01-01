<?php

namespace modules\Examples\migrations\orders;

#[\AllowDynamicProperties]
class Orders
{
    static $charset = 'utf8mb4_general_ci';
    static $table   = 'demo_orders';
    static $db      = 'local';

    public static function columns()
    {
        # No index on email, on purpose: /demo/slow-query is about finding that out.
        return [
            'id'         => ['primary'],
            'email'      => ['varchar:120', 'required'],
            'status'     => ['varchar:10', 'required', 'default:new'],
            'total'      => ['decimal', 'required'],
            'created_at' => ['datetime', 'required', 'default:CURRENT_TIMESTAMP'],
        ];
    }
}
