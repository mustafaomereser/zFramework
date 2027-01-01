<?php

namespace App\Controllers;

use App\Requests\Welcome\CommandRequest;
use zFramework\Core\Abstracts\Controller;
use zFramework\Core\Facades\Response;

class WelcomeController extends Controller
{

    public function __construct($method)
    {
        //
    }

    /** Index page | GET: /
     * @return mixed
     */
    public function index()
    {
        return view('app.pages.welcome.index', [
            'missing' => array_values(array_filter(['pdo_mysql', 'mbstring', 'openssl', 'curl', 'fileinfo'], fn($extension) => !extension_loaded($extension))),
            'has_key' => is_file(base_path('/config/crypt.php')),
            'debug'   => (bool) \zFramework\Core\Facades\Config::framework('debug'),
        ]);
    }

    /** Does the first connection answer, and was it migrated | GET: /welcome/database
     * @return mixed
     */
    public function database()
    {
        # Its own connection: DB answers a database that is down with a 503, and here that is the news.
        $entry = array_values($GLOBALS['databases']['connections'] ?? [])[0] ?? null;
        try {
            $pdo = $entry instanceof \PDO ? $entry : new \PDO($entry[0] ?? '', $entry[1] ?? null, $entry[2] ?? null, [\PDO::ATTR_TIMEOUT => 2]);
        } catch (\Throwable) {
            return Response::json(['ok' => false, 'state' => _l('lang.start.unreachable'), 'hint' => _l('lang.start.database-hint') . ' <code>database/connections.php</code>']);
        }

        try {
            $pdo->query('SELECT 1 FROM users LIMIT 1');
        } catch (\Throwable) {
            return Response::json(['ok' => false, 'state' => _l('lang.start.no-tables'), 'hint' => '<code>php terminal db migrate --seed</code>']);
        }

        return Response::json(['ok' => true, 'state' => _l('lang.start.ready')]);
    }

    /** Show page | GET: /id
     * @param integer $id
     * @return mixed
     */
    public function show($id)
    {
        abort(404);
    }

    /** Create page | GET: /create
     * @return mixed
     */
    public function create()
    {
        abort(404);
    }

    /** Edit page | GET: /id/edit
     * @param integer $id
     * @return mixed
     */
    public function edit($id)
    {
        abort(404);
    }

    /** POST page | POST: /
     * @return mixed
     */
    public function store(CommandRequest $command)
    {
        $command = $command->validated()['command'];
        if (!$command) return \zFramework\Kernel\Terminal::begin('start --web');
        return \zFramework\Kernel\Terminal::begin("$command --web");
    }

    /** Update page | PATCH/PUT: /id
     * @return mixed
     */
    public function update($id)
    {
        abort(404);
    }

    /** Delete page | DELETE: /id
     * @return mixed
     */
    public function delete($id)
    {
        abort(404);
    }
}
