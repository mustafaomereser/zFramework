<?php

namespace zFramework\Kernel\Modules;

use zFramework\Kernel\Terminal;

class Run
{
    /**
     * Run the project.
     * Usage: php terminal run [--host=0.0.0.0] [--port=8080]
     * Usage: php terminal run server [serve|status|reload|stop]
     * @param server (optional) run under php-application-server, see server.json
     * @param --host (optional)
     * @param --port (optional)
     * @param --opcache (optional) run with opcache.
     */
    public static function begin()
    {
        if (strtolower((string) @Terminal::$commands[1]) === 'server') return self::server();

        chdir(config('app.public'));

        $server = Terminal::$parameters['--host'] ?? null;
        $port   = Terminal::$parameters['--port'] ?? 80;

        if (!$server) {
            # The address of this machine on its network: nothing is sent, the system only
            # picks the way out. Streams, because ext-sockets is often not loaded.
            $way    = @stream_socket_client('udp://8.8.8.8:53', $errno, $errstr, 1);
            $server = $way ? strstr(stream_socket_get_name($way, false), ':', true) : gethostbyname(gethostname());
        }

        while (true) if (!@fsockopen($server, $port, $errno, $errstr, 2)) break;
        else Terminal::text("[color=red]$port is already using,[/color][color=yellow] new port is " . (++$port) . ".[/color]");

        # Linux and macOS keep the ports below 1024 to root.
        if ($port < 1024 && PHP_OS_FAMILY !== 'Windows' && !($probe = @stream_socket_server("tcp://$server:$port"))) {
            Terminal::text("[color=yellow]Port $port needs root here, using 8080.[/color]");
            $port = 8080;
            while (@fsockopen($server, $port, $errno, $errstr, 2)) $port++;
        }
        if (isset($probe) && $probe) fclose($probe);

        $open = match (PHP_OS_FAMILY) {
            'Windows' => "start http://$server:$port",
            'Darwin'  => "open http://$server:$port",
            default   => getenv('DISPLAY') || getenv('WAYLAND_DISPLAY') ? "xdg-open http://$server:$port >/dev/null 2>&1 &" : null,
        };
        if ($open) shell_exec($open);

        Terminal::clear();

        echo "\e[33mServer running on \e[32m`" . getHostName() . "`\e[33m host: \e[31m\n";

        $opcache = "";

        if (in_array('--opcache', Terminal::$parameters)) $opcache = '-d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.validate_timestamps=1 -d opcache.revalidate_freq=0 -d opcache.memory_consumption=128 -d opcache.max_accelerated_files=20000';

        shell_exec("php $opcache -S $server:$port");
    }

    /**
     * php-application-server: serve in the foreground (--watch: reload when a file changes), show what the workers do, reload them after a deploy, stop.
     *
     * @return mixed
     */
    private static function server()
    {
        $action = strtolower((string) (@Terminal::$commands[2] ?: 'serve'));
        $config = BASE_PATH . '/server.json';
        $binary = FRAMEWORK_PATH . '/vendor/bin/app-server';

        if (!in_array($action, ['serve', 'status', 'reload', 'stop'], true)) return Terminal::text("[color=red]Unknown sub-command `$action`. Use: serve, status, reload, stop.[/color]");
        if (!is_file($config)) return Terminal::text('[color=red]server.json not found in ' . BASE_PATH . '[/color]');
        if (!function_exists('posix_kill')) return Terminal::text('[color=red]It needs the PHP extensions pcntl, posix and sockets - Linux, or WSL on Windows.[/color]');

        if ($action === 'serve' || $action === 'status') {
            if (!is_file($binary)) return Terminal::text("[color=red]The server is not installed:[/color]\n[color=yellow]  composer require mustafaomereser/php-application-server:^1.4[/color]");
            passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($binary) . ($action === 'status' ? ' --status ' : ' ') . escapeshellarg($config) . ($action === 'serve' && isset(Terminal::$parameters['--watch']) ? ' --watch' : ''));
            return;
        }

        $file = (string) (json_decode((string) file_get_contents($config), true)['pid-file'] ?? '');
        if ($file !== '' && $file[0] !== '/') $file = BASE_PATH . "/$file";
        $pid = (int) @file_get_contents($file);
        if ($pid < 1 || !@posix_kill($pid, $action === 'stop' ? SIGTERM : SIGHUP)) return Terminal::text('[color=red]The server is not running, or it belongs to another user.[/color]');
        Terminal::text($action === 'stop' ? '[color=green]Stopping: running requests finish first.[/color]' : '[color=green]New workers are starting; the old ones finish their requests. If the new code does not start, the old workers stay - see the log.[/color]');
    }
}
