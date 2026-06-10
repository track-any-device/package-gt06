<?php

return [
    // GT06 TCP server hostname written into device setup (adminip command).
    'server_host' => env('GT06_HOST', env('APP_DOMAIN', '')),

    // GT06 TCP port.
    'server_port' => (int) env('GT06_PORT', 7019),
];
