<?php

namespace App\Jobs;

use App\Services\SidialSync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SyncSidial implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 50;

    public int $uniqueFor = 120;

    public int $tries = 2;

    public int $backoff = 15;

    public function handle(SidialSync $sync): void
    {
        if (! config('sidial.enabled')) {
            return;
        }
        try {
            $sync->run();
        } catch (\Throwable $e) {
            Log::warning('Sidial: sincronizzazione interrotta', ['type' => $e::class]);
            throw new \RuntimeException('Sidial temporaneamente non disponibile');
        }
    }
}
