<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Runs on its own connection, outside the test transaction, so the delete is
// committed and the shared test database is left clean for subsequent tests.
DB::table('children')->where('child_code', 'like', 'QAZA%')->delete();
