<?php

namespace zFramework\Kernel\Modules;

use zFramework\Core\Facades\Config;
use zFramework\Core\Facades\Str;
use zFramework\Kernel\Terminal;

class Security
{
    public static function begin($methods)
    {
        if (!in_array(@Terminal::$commands[1], $methods)) return Terminal::text('[color=red]You must select in method list: ' . implode(', ', $methods) . '[/color]');
        self::{Terminal::$commands[1]}();
    }

    /**
     * Description: Create the crypt key of a new installation.
     * Usage: php terminal security key [--regen]
     * @param --regen (optional) force regenerate existing key
     */
    public static function key()
    {
        $new = !is_file(base_path('/config/crypt.php'));

        if ($new || in_array('--regen', Terminal::$parameters)) {
            Config::set('crypt', [
                'key'  => Str::rand(30),
                'salt' => Str::rand(30)
            ]);

            Terminal::text($new ? '[color=green]Security crypt key is created: config/crypt.php[/color]' : '[color=green]Security crypt key is regenerated.[/color]');
        } else {
            Terminal::text('[color=red]Security crypt key is already exists! (for force --regen)[/color]');
        }
    }
}
