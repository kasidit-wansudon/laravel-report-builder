<?php

return [

    // What saved reports may be about: a name for the API => a class that extends ReportSource.
    'sources' => [
        // 'sales_orders' => App\Reports\SalesOrders::class,
    ],

    'routes' => [
        'enabled' => true,
        'prefix' => 'api/reports',
        'middleware' => ['web', 'auth'],     // the login of your site; for tokens ['api', 'auth:sanctum']
    ],

    'exports' => [
        // Never a public disk: files are handed out by the download route, to their owner only.
        'disk' => 'local',
        'directory' => 'reports',
        'keep_days' => 7,

        'connection' => null,
        'queue' => null,

        // Seconds. "retry_after" of the queue connection has to be longer than this.
        'timeout' => 600,
    ],

    // Excel needs the byte order mark to read a CSV as UTF-8. Some other programs stumble over it.
    'csv_bom' => true,

    // A PDF is laid out in memory: with eight columns, 250 lines took 90 MB and 1000 lines 380 MB.
    // Raise this together with memory_limit. Longer reports belong into csv or excel.
    'pdf_max_lines' => 250,

];
