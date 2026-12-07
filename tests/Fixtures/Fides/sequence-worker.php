<?php

// Isolated subprocess for the concurrency test; no database or network access.
require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['fides.sequence_path' => $argv[1]]);
echo (new App\Services\Fides\CallSequence)->next();
