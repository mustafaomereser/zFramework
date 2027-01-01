<?php

namespace modules\Examples\Jobs;

use modules\Examples\Trace;
use zFramework\Core\Facades\Log;

class PackOrder
{
    public function handle(array $payload)
    {
        $started = microtime(true);
        usleep(400_000); # stands for the work
        Log::info('Order packed', ['order' => $payload['order']]);
        Trace::add($payload['trace'], 'job', 'PackOrder::handle() packed it', $started);
    }
}
