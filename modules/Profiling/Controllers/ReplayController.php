<?php

namespace modules\Profiling\Controllers;

use modules\Profiling\Queries;
use modules\Profiling\Recorder;
use zFramework\Core\Abstracts\Controller;
use zFramework\Core\Facades\Config;
use zFramework\Core\Facades\Response;

/**
 * Runs a request again: what it answered, and where every millisecond of it went.
 *
 * The page sends the request itself, as the visitor looking at it, with an id in the
 * X-Profile-Run header; Recorder keeps that one under the id and result() hands it over.
 * Only with debug on: the steps carry the statements of the queries.
 */
class ReplayController extends Controller
{
    /**
     * @return string
     */
    public function index()
    {
        if (!Config::debug()) return view('Profiling.views.replay', ['tab' => 'replay', 'locked' => true]);

        $records = Recorder::all();
        $chosen  = null;
        foreach ($records as $record) if ($record['file'] === ($_GET['record'] ?? null)) $chosen = $record;

        # Compared with the same kind: an analysed request ran its queries twice.
        $alike   = array_filter($records, fn($record) => ($record['analyzer'] ?? false) === Queries::analyzing());
        $medians = [];
        foreach (Recorder::summary($alike) as $row) $medians[$row['url']] = $row['median_ms'];

        $url = $_GET['url'] ?? $chosen['url'] ?? '/';

        return view('Profiling.views.replay', [
            'tab'     => 'replay',
            'locked'  => false,
            'url'     => is_string($url) ? $url : '/',
            'record'  => $chosen ? $chosen + Recorder::breakdown($chosen) : null,
            'medians' => $medians,
        ]);
    }

    /**
     * @param string $id
     * @return mixed
     */
    public function result($id)
    {
        $record = Config::debug() ? Recorder::takeRun((string) $id) : null;

        return Response::json($record ? $record + Recorder::breakdown($record) : ['waiting' => true]);
    }
}
