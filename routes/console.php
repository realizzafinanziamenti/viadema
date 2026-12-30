<?php

use App\Enums\CustomerStatus;
use App\Models\Customer;
use App\Models\User;
use App\Services\SidialSync;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('trash:purge')
    ->dailyAt('02:00')
    ->withoutOverlapping();

Schedule::job(new \App\Jobs\SyncSidial)->everyMinute()->when(fn () => config('sidial.enabled'));

Artisan::command('sidial:activate', function (SidialSync $sync) {
    if (! config('sidial.enabled')) {
        $this->error('Sidial disabilitato.');

        return 1;
    }
    try {
        $this->info($sync->activate() ? 'Checkpoint inizializzato.' : 'Checkpoint esistente conservato.');

        return 0;
    } catch (Throwable) {
        $this->error('Attivazione fallita. Verificare connessione e migrazioni con sidial:diagnose.');

        return 1;
    }
});

Artisan::command('sidial:sync', function (SidialSync $sync) {
    if (! config('sidial.enabled')) {
        $this->error('Sidial disabilitato.');

        return 1;
    }
    try {
        if (! DB::table('sidial_checkpoint')->where('id', 1)->exists()) {
            $this->error('Checkpoint assente. Eseguire sidial:activate al collaudo.');

            return 1;
        }
        $sync->run();
        $this->info('Ciclo completato. Verificare lead e sospesi con sidial:diagnose.');

        return 0;
    } catch (Throwable) {
        $this->error('Sincronizzazione interrotta. Verificare connessione e schema con sidial:diagnose.');

        return 1;
    }
});

Artisan::command('sidial:retry {event}', function () {
    if (! config('sidial.enabled')) {
        $this->error('Sidial disabilitato.');

        return 1;
    }
    $changed = DB::table('sidial_events')->where('event_id', $this->argument('event'))
        ->update(['needs_review' => false, 'attempts' => 0, 'retry_at' => now()]);
    $this->line($changed ? 'Evento disponibile per sidial:sync.' : 'Evento assente.');

    return $changed ? 0 : 1;
});

Artisan::command('sidial:diagnose {--operator=} {--user=} {--lead=}', function (SidialSync $sync) {
    try {
        $this->line('Sincronizzazione '.(config('sidial.enabled') ? 'abilitata' : 'disabilitata'));
        $this->line('TLS '.$sync->checkConnection());
        $source = DB::connection('sidial');
        foreach ([
            'leadsStatusChangeLogRepl' => 'id leadId whenDate username leadStatus actionType',
            'leadsCdrRepl' => 'id lead user whenCall status leadStatus',
            'leads' => 'id name surname phone1 phone2 phone3 phone4 email fiscalCode notes address1 municipality province zipCode callbackDatetime',
            'recalls' => 'lead whenCall active',
            'users' => 'id username email active',
            'leadsLog' => 'leadid userId field createdWhen',
        ] as $table => $columns) {
            $source->table($table)->whereRaw('1 = 0')->get(explode(' ', $columns));
        }
        $this->info('Schema replica verificato.');
        if ($operator = $this->option('operator')) {
            $this->line('Operatore presente '.($source->table('users')->where('id', $operator)->exists() ? 'si' : 'no'));
        }
        if ($id = $this->option('user')) {
            $user = User::find($id);
            $this->line('Utente CRM abilitato alla creazione '.($user && Gate::forUser($user)->allows('create', [Customer::class, CustomerStatus::LEAD]) ? 'si' : 'no'));
        }
        if (! Schema::hasColumns('customers', ['sidial_event_at', 'lead_source'])) {
            $this->error('Migrazioni Sidial da applicare nel CRM di collaudo.');

            return 1;
        }
        $checkpoint = DB::table('sidial_checkpoint')->where('id', 1)->first();
        $this->line('Checkpoint '.($checkpoint ? $checkpoint->activated_at.' / cursore '.$checkpoint->cursor : 'assente'));
        $this->line('Intervalli ID in verifica '.DB::table('sidial_gaps')->count());
        $this->table(['ID Sidial (legacy)', 'ID CRM (legacy)'], DB::table('sidial_operators')->orderBy('operator_id')->get(['operator_id', 'user_id'])->map(fn ($r) => (array) $r));
        $this->table(['Motivo', 'In revisione', 'Totale'], DB::table('sidial_events')->selectRaw('reason, needs_review, count(*) as total')->groupBy('reason', 'needs_review')->get()->map(fn ($r) => (array) $r));
        $pending = DB::table('sidial_events');
        if ($leadId = $this->option('lead')) {
            $events = $source->table('leadsStatusChangeLogRepl')->where('leadId', $leadId)->where('actionType', 'agent')
                ->when($checkpoint, fn ($q) => $q->where('whenDate', '>', $checkpoint->activated_at))
                ->orderByDesc('id')->limit(30)->get(['id', 'whenDate']);
            $this->table(['Evento operatore sulla replica', 'Data replica'], $events->map(fn ($r) => (array) $r));
            $pending->whereIn('event_id', $events->pluck('id'));
        }
        $this->table(['Evento', 'Tentativi', 'Riprova dal', 'Motivo', 'In revisione'], $pending->orderByDesc('event_id')->limit(30)->get(['event_id', 'attempts', 'retry_at', 'reason', 'needs_review'])->map(fn ($r) => (array) $r));
        $leads = DB::table('customers')->whereNotNull('sidial_id')->when($this->option('lead'), fn ($q, $id) => $q->where('sidial_id', $id));
        $this->line('Anagrafiche CRM sincronizzate '.$leads->count());
        $this->table(['ID CRM', 'Lead Sidial', 'Ultimo evento', 'Assegnatario CRM'], $leads->orderByDesc('sidial_event_at')->limit(10)->get(['id', 'sidial_id', 'sidial_event_id', 'user_id'])->map(fn ($r) => (array) $r));

        return 0;
    } catch (Throwable $e) {
        $this->error('Diagnosi interrotta. Verificare configurazione TLS, accesso SELECT e migrazioni. Tipo '.$e::class);

        return 1;
    }
});

Artisan::command('sidial:sample {size=100}', function (SidialSync $sync) {
    $size = filter_var($this->argument('size'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
    if (! $size) {
        $this->error('Indicare da 1 a 500 eventi.');

        return 1;
    }
    try {
        $sync->checkConnection();
        $source = DB::connection('sidial');
        $events = $source->table('leadsStatusChangeLogRepl')->where('actionType', 'agent')->orderByDesc('id')
            ->limit($size)->get(['id', 'leadId', 'username', 'whenDate', 'leadStatus']);
        $counts = [];
        foreach ($events as $event) {
            $users = $source->table('users')->where('username', $event->username)->limit(2)->pluck('id');
            $reason = $users->count() === 1 ? $sync->checkDisposition($event, $users->sole(), $event->id) : 'unknown_operator';
            $reason ??= 'correlated';
            $counts[$reason] = ($counts[$reason] ?? 0) + 1;
        }
        $this->table(['Risultato', 'Eventi'], collect($counts)->map(fn ($n, $reason) => [$reason, $n])->values());

        return 0;
    } catch (Throwable $e) {
        $this->error('Campionamento interrotto. Tipo '.$e::class);

        return 1;
    }
});
