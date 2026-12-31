<?php
return [
    // PostgreSQL: uncomment, adjust, done - the driver is picked from the DSN
    // (Drivers/pgsql.php; needs extension=pdo_pgsql in php.ini). Same options
    // apply. ATTR_EMULATE_PREPARES is for speed here: without it every query is
    // prepared on the server first, one more round-trip each.
    // 'pgsql' => ['pgsql:host=127.0.0.1;port=5432;dbname=z_framework', 'postgres', '', 'options' => [
    //     [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
    //     [\PDO::ATTR_EMULATE_PREPARES, true],
    //     [\PDO::ATTR_PERSISTENT, true],
    //     [\PDO::ATTR_TIMEOUT, 2],
    // ]],

    // MongoDB does NOT go here - it is not a PDO connection. Its entries live
    // next door in database/mongoconnections.php (same idea: first entry is the
    // default); models extend Abstracts\MongoModel. See README 2.9.

    'local' => ['mysql:host=127.0.0.1;port=3306;dbname=z_framework;charset=utf8mb4', 'root', '', 'options' => [
        [\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION],
        [\PDO::ATTR_EMULATE_PREPARES, true], # for PDO lastInsertId method.

        # Reuse the connection across requests instead of a handshake and auth
        # round-trip each time. Worth most where the database is on another
        # machine; over a unix socket the saving is small.
        #
        # Count first: one connection per FPM worker per entry in this file stays
        # open even while idle, so 50 workers across 5 tenants holds 250 against
        # max_connections. `php terminal bench run` reports what it saves here.
        [\PDO::ATTR_PERSISTENT, true],

        # Seconds to wait for the server to answer. Without it the driver
        # decides: a stopped server costs 2s per request, an unreachable host up
        # to its own connect_timeout. Every request pays it in full before the
        # 503, so this is a ceiling - lower it to 1 for a database on the same
        # machine. Connect timeout only; a slow query is unaffected.
        #
        # Write the host as an address: `localhost` is tried over IPv6 first and
        # then again over IPv4, which doubles the wait.
        [\PDO::ATTR_TIMEOUT, 2],
    ],
        # Read replicas, for queries built with ->replica(). README 2.10.
        // 'read'    => ['10.0.0.2', '10.0.0.3:3307'],
        // 'max-lag' => 10, # seconds; one further behind is passed over
    ]
];