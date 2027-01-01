<?php

namespace modules\Hookshot\Controllers;

use modules\Hookshot\Routes;
use zFramework\Core\Abstracts\Controller;
use zFramework\Core\Facades\Response;

class HookshotController extends Controller
{
    private const MIME_TYPES = [
        'js'   => 'application/javascript',
        'css'  => 'text/css',
        'json' => 'application/json',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'svg'  => 'image/svg+xml',
    ];

    /** Index page | GET: /
     * @return mixed
     */
    public function index()
    {
        return view('modules.Hookshot.views.index', ['tree' => Routes::tree()]);
    }

    /** Asset | ANY: /assets/hookshot-css
     * @param string $asset File name, its dots written as dashes.
     * @return mixed
     */
    public function asset($asset)
    {
        # Looked up among the files that are there, never built from the url.
        foreach (glob(base_path('/modules/Hookshot/assets') . '/*') as $file) {
            if (str_replace('.', '-', basename($file)) !== $asset) continue;

            $mime = self::MIME_TYPES[pathinfo($file, PATHINFO_EXTENSION)] ?? null;
            if (!$mime) abort(400, 'There is no mimetype');

            Response::header('Content-Type', $mime);
            return file_get_contents($file);
        }

        abort(404);
    }
}
