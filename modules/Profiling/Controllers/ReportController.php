<?php

namespace modules\Profiling\Controllers;

use modules\Profiling\Recorder;
use zFramework\Core\Abstracts\Controller;
use zFramework\Core\Facades\Config;

class ReportController extends Controller
{
    /**
     * Every recorded run, grouped by url.
     *
     * @return string
     */
    public function index()
    {
        $records = Recorder::all();
        $totals  = array_column($records, 'total_ms');
        sort($totals);

        return view('Profiling.views.report', [
            'tab'       => 'requests',
            'summary'   => Recorder::summary($records),
            'recent'    => array_slice($records, 0, 25),
            'enabled'   => (bool) Config::framework('profiling.enabled'),
            'rate'      => Config::framework('profiling.rate'),
            'keep'      => (int) (Config::framework('profiling.keep') ?? 200),
            'total'     => count($records),
            'median'    => $totals[intdiv(count($totals), 2)] ?? null,
            'debug'     => Config::debug(),
            'analyzing' => \modules\Profiling\Queries::analyzing(),
        ]);
    }

    /**
     * Throw the records away and start over - after a deploy, when the numbers
     * before it are answering a question about code that is gone.
     *
     * @return mixed
     */
    public function clear()
    {
        Recorder::clear();

        return redirect(route('profiling.index'));
    }
}
