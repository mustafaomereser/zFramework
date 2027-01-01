<?php

namespace modules\Examples\migrations\products;

use zFramework\Core\Facades\DB;

#[\AllowDynamicProperties]
class Products
{
    static $charset = 'utf8mb4_general_ci';
    static $table   = 'demo_products';
    static $db      = 'local';

    public static function columns()
    {
        return [
            'id'    => ['primary'],
            'name'  => ['varchar:60', 'required'],
            'price' => ['int', 'required'],
            # /demo/table writes between these two lines
            # end
        ];
    }

    public static function oncreateSeeder(?string $db = null)
    {
        foreach (['Desk lamp' => 40, 'Notebook' => 6, 'Coffee mug' => 12] as $name => $price)
            (new DB($db))->table('demo_products')->insert(['name' => $name, 'price' => $price]);
    }
}
