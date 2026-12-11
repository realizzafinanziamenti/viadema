<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('trash:purge')
    ->dailyAt('02:00')
    ->withoutOverlapping();

Schedule::job(new \App\Jobs\SyncSidial)->everyMinute()->when(fn () => config('sidial.enabled'));

Artisan::command('sidial:map {operator} {user}', function () {
    $operator = filter_var($this->argument('operator'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $user = \App\Models\User::find($this->argument('user'));
    if (! $operator || ! $user || \Illuminate\Support\Facades\Gate::forUser($user)->denies('create', [\App\Models\Customer::class, \App\Enums\CustomerStatus::LEAD])) {
        $this->error('Verificare gli ID e il permesso di creazione lead.');

        return 1;
    }
    $mapping = \Illuminate\Support\Facades\DB::table('sidial_operators');
    $mapping->insertOrIgnore(['operator_id' => $operator, 'user_id' => $user->id]);
    if (! $mapping->where('operator_id', $operator)->where('user_id', $user->id)->exists()) {
        $this->error('Associazione in conflitto con un mapping esistente.');

        return 1;
    }
    $this->info('Associazione registrata.');

    return 0;
});
