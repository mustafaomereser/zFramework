<?php

namespace App\Middlewares;

use zFramework\Core\Facades\Cookie;
use zFramework\Core\Facades\Lang;

class Language
{
    public function attempt()
    {
        # Read, not written: the cookie is for a visitor who picked a language, and
        # LanguageController writes it then. Without one the browser's own is used.
        Lang::locale(Cookie::get('lang') ?? null, false);
        return true;
    }
}
