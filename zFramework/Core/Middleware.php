<?php

namespace zFramework\Core;

class Middleware
{
    /**
     * Check Middlewares
     * @param array $middlewares
     * @param object $callback
     * @return array|int
     */
    public static function middleware(array $middlewares, $callback = null)
    {
        $declined = [];
        foreach ($middlewares as $middleware) {
            $timing = \zFramework\Run::timing();
            try {
                $call   = new $middleware();
                $passed = $call->attempt();
            } finally {
                if ($timing) Profiler::mark('middleware', hrtime(true) - $timing, $middleware);
            }
            if ($passed) continue;
            $declined[] = $middleware;
            if (!$callback) $call->error();
        }

        return $callback ? $callback($declined) : (count($declined) ? false : true);
    }
}
