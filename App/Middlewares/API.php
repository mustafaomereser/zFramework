<?php

namespace App\Middlewares;

use zFramework\Core\Facades\Auth;

#[\AllowDynamicProperties]
class API
{
    public function attempt()
    {
        Auth::$api_mode = true;
        Auth::logout();
        if ($auth_token = $_SERVER['HTTP_AUTH_TOKEN'] ?? null) Auth::token_login($auth_token);
        return true;
    }
}
