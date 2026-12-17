<?php

use App\Enums\LeadStatus;
use App\Jobs\SyncSidial;
use App\Models\Customer;
use App\Models\User;
use App\Services\SidialSync;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['sidial.enabled' => true, 'database.connections.sidial' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    DB::purge('sidial');
    $this->replica = DB::connection('sidial');
    foreach ([
        'leadsStatusChangeLogRepl' => 'id integer primary key, leadId integer, username text, whenDate text, leadStatus text, actionType text',
        'leadsCdrRepl' => 'id integer primary key, lead integer, user integer, whenCall text, status text, leadStatus text',
        'users' => 'id integer primary key, username text, email text, active text',
        'leadsLog' => 'leadid integer, userId integer, field text, createdWhen text',
        'leads' => 'id integer primary key, name text, surname text, phone1 text, phone2 text, phone3 text, phone4 text, email text, fiscalCode text, notes text, address1 text, municipality text, province text, zipCode text',
    ] as $table => $columns) {
        $this->replica->statement("CREATE TABLE $table ($columns)");
    }

    Queue::fake();
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->owner = User::factory()->create()->givePermissionTo(['create leads', 'update leads', 'access leads', 'view leads']);
    $this->replica->table('users')->insert(['id' => 81, 'username' => 'operator', 'email' => $this->owner->email, 'active' => 'y']);
    $this->replica->table('leads')->insert(['id' => 45, 'name' => 'Prova', 'surname' => 'Collaudo', 'phone2' => '333 000 0000']);
    $this->sync = app(SidialSync::class);
    $this->sync->activate();
    $this->start = new DateTimeImmutable(DB::table('sidial_checkpoint')->value('activated_at'));
});

function sidialEvent($t, int $id = 1, int $seconds = 120, string $outcome = 'Non Interessato', string $action = 'agent', string $operator = 'operator'): void
{
    $t->replica->table('leadsStatusChangeLogRepl')->insert(['id' => $id, 'leadId' => 45, 'whenDate' => $t->start->modify("$seconds seconds")->format('Y-m-d H:i:s'), 'actionType' => $action, 'username' => $operator, 'leadStatus' => $outcome]);
}

function sidialCall($t, int $seconds = 65, string $outcome = 'Non Interessato', string $status = 'Risposto', int $operator = 81): void
{
    $t->replica->table('leadsCdrRepl')->insert(['lead' => 45, 'whenCall' => $t->start->modify("$seconds seconds")->format('Y-m-d H:i:s'), 'user' => $operator, 'status' => $status, 'leadStatus' => $outcome]);
}

test('activation fences historical and same-second dispositions and never resets an existing cursor', function () {
    DB::table('sidial_checkpoint')->delete();
    sidialEvent($this, 10, -5);
    $this->artisan('sidial:sync')->assertFailed();
    $this->artisan('sidial:activate')->assertSuccessful();
    expect(DB::table('sidial_checkpoint')->value('cursor'))->toBe(10);
    $this->start = new DateTimeImmutable(DB::table('sidial_checkpoint')->value('activated_at'));
    sidialEvent($this, 11, 0);
    sidialEvent($this, 12, -1);
    expect($this->sync->activate())->toBeFalse();
    $this->sync->run();
    expect(Customer::count())->toBe(0)->and(DB::table('sidial_events')->count())->toBe(0);
});

test('call and engine change alone do not create a lead; manual outcome uses business status and owner identified by email', function () {
    sidialCall($this);
    sidialEvent($this, 1, 80, 'In chiamata', 'engine');
    $this->sync->run();
    expect(Customer::count())->toBe(0);
    sidialEvent($this, 2);
    $this->artisan('sidial:sync')->assertSuccessful();
    $this->sync->run();
    $lead = Customer::sole();
    $audit = $lead->activities()->sole();
    expect($audit->description)->toBe('Sincronizzazione lead Sidial')
        ->and($audit->properties->keys()->sort()->values()->all())->toBe(['field_translations', 'sidial_event_id', 'url']);
    $this->artisan('sidial:diagnose', ['--lead' => 45, '--operator' => 81, '--user' => $this->owner->id])
        ->expectsOutput('Anagrafiche CRM sincronizzate 1')->assertSuccessful();
    expect($lead->isLead())->toBeTrue()->and($lead->user_id)->toBe($this->owner->id)
        ->and($lead->lead_status)->toBe(LeadStatus::NOT_INTERESTED)->and($lead->phone)->toBe('3330000000');
});

test('close calls update one lead and preserve manual edits and original unknown outcome', function () {
    sidialCall($this);
    sidialEvent($this);
    $this->sync->run();
    Customer::sole()->update(['first_name' => 'Manuale']);
    $this->replica->table('leads')->update(['name' => 'Sidial', 'surname' => 'Aggiornato']);
    sidialCall($this, 125, 'Segreteria', 'NOANSWER');
    sidialEvent($this, 2, 150, 'Segreteria');
    $this->sync->run();
    $lead = Customer::sole();
    expect($lead->first_name)->toBe('Manuale')->and($lead->last_name)->toBe('Aggiornato')
        ->and($lead->sidial_disposition)->toBe('Segreteria')->and($lead->lead_status)->toBe(LeadStatus::NOT_INTERESTED);
});

test('verified aliases and unknown outcomes create neutral leads', function ($outcome, $cdr) {
    sidialCall($this, 65, $cdr);
    sidialEvent($this, 1, 120, $outcome);
    $this->sync->run();
    expect(Customer::sole()->lead_status)->toBe(LeadStatus::NEW)->and(Customer::sole()->sidial_disposition)->toBe($outcome);
})->with([['Ha Già Rinnovato', 'Ha Gi Rinnovato'], ['Già cliente Fides', 'Gi cliente Fides'], ['Segreteria', 'Segreteria']]);

test('missing, ambiguous and mismatched calls have a reason and can be retried', function ($variant, $reason) {
    sidialEvent($this);
    if ($variant === 'tie') {
        sidialCall($this);
        sidialCall($this);
    }
    if ($variant === 'wrong') {
        sidialCall($this, 65, 'Segreteria', 'Non Interessato');
    }
    if ($variant === 'open') {
        sidialCall($this, 65, 'Non Interessato', 'In chiamata');
    }
    $this->sync->run();
    expect(Customer::count())->toBe(0)->and(DB::table('sidial_events')->value('reason'))->toBe($reason);
    sidialCall($this, 90);
    $this->travel(2)->minutes();
    $this->sync->run();
    expect(Customer::count())->toBe(1)->and(DB::table('sidial_events')->count())->toBe(0);
})->with([['missing', 'missing_cdr'], ['tie', 'ambiguous_cdr'], ['wrong', 'cdr_mismatch'], ['open', 'cdr_mismatch']]);

test('administrative changes cannot recycle an earlier call', function () {
    sidialCall($this);
    sidialEvent($this);
    sidialEvent($this, 2, 130);
    $this->sync->run();
    expect(Customer::sole()->sidial_event_id)->toBe(1)->and(DB::table('sidial_events')->value('reason'))->toBe('cdr_already_used');
});

test('late gap fills and older timestamps never roll the customer back', function () {
    sidialCall($this, 130, 'Interessato');
    sidialEvent($this, 2, 160, 'Interessato');
    $this->sync->run();
    sidialCall($this);
    sidialEvent($this);
    sidialEvent($this, 3, 110);
    $this->travel(2)->minutes();
    $this->sync->run();
    expect(Customer::sole()->lead_status)->toBe(LeadStatus::INTERESTED)->and(DB::table('sidial_gaps')->count())->toBe(0)
        ->and(DB::table('sidial_events')->count())->toBe(0);
});

test('operator email ignores case and surrounding spaces on both sides', function () {
    $this->owner->update(['email' => ' Agent@example.test ']);
    $this->replica->table('users')->update(['email' => '  agent@EXAMPLE.TEST ']);
    sidialCall($this);
    sidialEvent($this);
    $this->sync->run();
    expect(Customer::sole()->user_id)->toBe($this->owner->id);
    $this->assertDatabaseCount('sidial_operators', 0);
});

test('unusable or ambiguous operators stay pending even with a legacy link', function ($variant, $reason) {
    $owner = $this->owner;
    $users = $this->replica->table('users');
    $duplicate = ['id' => 82, 'username' => 'other', 'email' => ' '.strtoupper($owner->email).' ', 'active' => 'y'];
    DB::table('sidial_operators')->insert(['operator_id' => 81, 'user_id' => $owner->id]);
    match ($variant) {
        'missing' => $users->update(['email' => null]),
        'blank' => $users->update(['email' => '  ']),
        'invalid' => $users->update(['email' => 'invalid']),
        'unknown' => $users->update(['email' => 'different@example.test']),
        'inactive' => $users->update(['active' => 'n']),
        'duplicate' => $users->insert($duplicate),
        'username' => $users->insert(['username' => 'operator'] + $duplicate),
        'crm' => User::factory()->create(['email' => $duplicate['email']]),
        'deleted' => $owner->delete(),
    };
    sidialCall($this);
    sidialEvent($this);
    $this->sync->run();
    $this->assertDatabaseCount('customers', 0);
    $this->assertDatabaseHas('sidial_events', ['event_id' => 1, 'reason' => $reason, 'attempts' => 1]);
})->with([
    ['missing', 'missing_operator_email'], ['blank', 'missing_operator_email'],
    ['invalid', 'invalid_operator_email'], ['unknown', 'unmatched_operator_email'],
    ['inactive', 'inactive_operator'], ['duplicate', 'duplicate_sidial_email'],
    ['username', 'unknown_operator'], ['crm', 'duplicate_crm_email'], ['deleted', 'inactive_crm_user'],
]);

test('legacy conflicts block assignment in either direction until resolved', function (bool $reverse) {
    DB::table('sidial_operators')->insert([
        'operator_id' => $reverse ? 82 : 81,
        'user_id' => $reverse ? $this->owner->id : User::factory()->create()->id,
    ]);
    sidialCall($this);
    sidialEvent($this);
    $this->sync->run();
    $this->assertDatabaseCount('customers', 0);
    $this->assertDatabaseHas('sidial_events', ['reason' => 'mapping_conflict']);
    DB::table('sidial_operators')->update(['operator_id' => 81, 'user_id' => $this->owner->id]);
    $this->travel(2)->minutes();
    $this->sync->run();
    expect(Customer::sole()->user_id)->toBe($this->owner->id);
})->with([true, false]);

test('automatic retry rechecks CRM email and create permission before updating a lead', function () {
    sidialCall($this);
    sidialEvent($this);
    $this->sync->run();
    $lead = Customer::sole();
    $email = $this->owner->email;
    $this->owner->update(['email' => 'different@example.test']);
    sidialCall($this, 125);
    sidialEvent($this, 2, 150);
    $this->sync->run();
    $this->assertDatabaseHas('sidial_events', ['event_id' => 2, 'reason' => 'unmatched_operator_email']);

    $this->owner->update(['email' => $email]);
    $this->owner->revokePermissionTo('create leads');
    $this->travel(2)->minutes();
    $this->sync->run();
    $this->assertDatabaseHas('sidial_events', ['event_id' => 2, 'reason' => 'unauthorized']);
    expect($lead->refresh()->sidial_event_id)->toBe(1);

    $this->owner->givePermissionTo('create leads');
    $this->travel(3)->minutes();
    $this->sync->run();
    $this->assertDatabaseCount('sidial_events', 0);
    $this->assertDatabaseCount('customers', 1);
    $this->assertDatabaseHas('customers', ['id' => $lead->id, 'sidial_event_id' => 2, 'user_id' => $this->owner->id]);
});

test('retry budget sends unmatched emails and invalid identities to review and manual retry recovers', function ($variant, $reason) {
    sidialCall($this);
    sidialEvent($this);
    if ($variant === 'email') {
        $this->owner->update(['email' => 'old@example.test']);
    }
    if ($variant === 'identity') {
        $this->replica->table('leads')->update(['name' => '']);
    }
    if ($variant === 'denied') {
        $this->owner->revokePermissionTo('create leads');
    }
    for ($i = 0; $i < 10; $i++) {
        $this->sync->run();
        $this->travel(1)->days();
    }
    expect(Customer::count())->toBe(0)->and(DB::table('sidial_events')->value('reason'))->toBe($reason)
        ->and(DB::table('sidial_events')->value('needs_review'))->toBe(1);
    $this->owner->givePermissionTo('create leads');
    $this->replica->table('leads')->update(['name' => 'Prova']);
    if ($variant === 'email') {
        $this->owner->update(['email' => $this->replica->table('users')->value('email')]);
    }
    $this->artisan('sidial:retry', ['event' => 1])->assertSuccessful();
    $this->sync->run();
    expect(Customer::sole()->user_id)->toBe($this->owner->id);
    $this->assertDatabaseCount('sidial_events', 0);
})->with([['email', 'unmatched_operator_email'], ['identity', 'missing_identity'], ['denied', 'unauthorized']]);

test('replica query failure rolls capture back and the job resumes at the same cursor', function () {
    sidialEvent($this);
    sidialCall($this);
    $this->replica->statement('ALTER TABLE leadsStatusChangeLogRepl RENAME TO offline');
    expect(fn () => (new SyncSidial)->handle($this->sync))->toThrow(RuntimeException::class, 'Sidial temporaneamente non disponibile');
    expect(DB::table('sidial_checkpoint')->value('cursor'))->toBe(0);
    $this->replica->statement('ALTER TABLE offline RENAME TO leadsStatusChangeLogRepl');
    (new SyncSidial)->handle($this->sync);
    expect(Customer::count())->toBe(1);
});

test('disabled entry points leave the checkpoint and CRM untouched', function () {
    config(['sidial.enabled' => false]);
    DB::table('sidial_checkpoint')->delete();
    sidialEvent($this);
    sidialCall($this);
    $this->artisan('sidial:activate')->assertFailed();
    $this->artisan('sidial:sync')->assertFailed();
    (new SyncSidial)->handle($this->sync);
    expect(DB::table('sidial_checkpoint')->exists())->toBeFalse()->and(Customer::count())->toBe(0);
});

test('different operators require CRM update and assignment rights and preserve manual reassignment', function () {
    sidialEvent($this);
    sidialCall($this);
    $this->sync->run();
    $next = User::factory()->create()->givePermissionTo(['create leads', 'update leads']);
    $this->replica->table('users')->insert(['id' => 82, 'username' => 'other', 'email' => $next->email, 'active' => 'y']);
    sidialCall($this, 125, 'Non Interessato', 'Risposto', 82);
    sidialEvent($this, 2, 150, 'Non Interessato', 'agent', 'other');
    $this->sync->run();
    expect(DB::table('sidial_events')->value('reason'))->toBe('unauthorized')
        ->and(Customer::sole()->user_id)->toBe($this->owner->id);
    $next->assignRole('superadmin');
    $this->artisan('sidial:retry', ['event' => 2])->assertSuccessful();
    $this->sync->run();
    expect(Customer::sole()->user_id)->toBe($next->id);
    Customer::sole()->update(['user_id' => $this->owner->id]);
    sidialCall($this, 180, 'Non Interessato', 'Risposto', 82);
    sidialEvent($this, 3, 200, 'Non Interessato', 'agent', 'other');
    $this->sync->run();
    expect(Customer::sole()->user_id)->toBe($this->owner->id)->and(Customer::sole()->sidial_event_id)->toBe(3);
});

test('a later event recovered from an ID gap updates an earlier disposition', function () {
    sidialCall($this, 10);
    sidialEvent($this, 2, 50);
    $this->sync->run();
    sidialCall($this, 100, 'Non risponde', 'BUSY');
    sidialEvent($this, 1, 160, 'Non risponde');
    $this->travel(2)->minutes();
    $this->sync->run();
    expect(Customer::sole()->sidial_event_id)->toBe(1)->and(Customer::sole()->lead_status)->toBe(LeadStatus::NOT_ANSWERING);
});

test('a lost connection during enrichment keeps the event retryable', function () {
    sidialEvent($this);
    sidialCall($this);
    $failed = false;
    $this->replica->beforeExecuting(function ($sql) use (&$failed) {
        if (! $failed && str_contains($sql, 'leadsCdrRepl')) {
            $failed = true;
            throw new \Illuminate\Database\QueryException('sidial', 'select', [], new PDOException('server has gone away'));
        }
    });
    $this->sync->run();
    expect(DB::table('sidial_events')->value('reason'))->toBe('replica_error')->and(Customer::count())->toBe(0);
    $this->travel(2)->minutes();
    $this->sync->run();
    expect(Customer::sole()->sidial_event_id)->toBe(1);
});

test('a CRM identity collision stays observable and is never silently linked', function () {
    sidialEvent($this);
    sidialCall($this);
    $this->sync->run();
    Customer::sole()->forceFill(['sidial_id' => null])->save();
    sidialEvent($this, 2, 200);
    sidialCall($this, 160);
    $this->sync->run();
    expect(Customer::count())->toBe(1)->and(DB::table('sidial_events')->value('reason'))->toBe('duplicate_identity');
});

function sidialPortalLinks(string $html): DOMNodeList
{
    $dom = new DOMDocument;
    $dom->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);

    return (new DOMXPath($dom))->query('//a[normalize-space(.)="Sidial"]');
}

test('synthetic calls create and update one editable lead in the operators CRM', function () {
    $this->owner->assignRole('consultant');
    $this->assertDatabaseCount('sidial_operators', 0);
    $this->assertDatabaseHas('sidial_checkpoint', ['id' => 1, 'cursor' => 0]);
    sidialCall($this);
    $this->artisan('sidial:sync')->assertSuccessful();
    $this->assertDatabaseCount('customers', 0);
    sidialEvent($this);
    $this->assertDatabaseCount('customers', 0);
    $this->artisan('sidial:sync')->assertSuccessful();
    $lead = Customer::sole();
    $identity = ['id' => $lead->id, 'sidial_id' => 45, 'user_id' => $this->owner->id, 'customer_status' => 'lead'];
    $this->assertDatabaseHas('customers', $identity + ['sidial_event_id' => 1, 'lead_status' => LeadStatus::NOT_INTERESTED->value]);
    $this->actingAs($this->owner);
    $this->get(route('lead.index'))->assertOk()->assertSee($lead->last_name);
    $this->get(route('lead.show', $lead))->assertOk()->assertSee($lead->last_name);
    $this->get(route('lead.edit', $lead))->assertOk();
    \Livewire\Livewire::test(\App\Livewire\Admin\Lead\LeadUpdate::class, ['id' => $lead->id])
        ->set('form.firstName', 'Modifica CRM')->call('save')->assertHasNoErrors()->assertRedirect(route('lead.show', $lead));
    $this->assertDatabaseHas('customers', $identity + ['first_name' => 'Modifica CRM']);
    $this->assertDatabaseCount('practice_opportunities', 0);
    $this->artisan('sidial:sync')->assertSuccessful();
    expect($lead->activities()->where('description', 'Sincronizzazione lead Sidial')->count())->toBe(1);
    $this->assertDatabaseCount('customers', 1);
    sidialCall($this, 125, 'Interessato');
    sidialEvent($this, 2, 160, 'Interessato');
    $this->artisan('sidial:sync')->assertSuccessful();
    $this->assertDatabaseHas('customers', $identity + ['first_name' => 'Modifica CRM', 'sidial_event_id' => 2, 'lead_status' => LeadStatus::INTERESTED->value]);
    $this->assertDatabaseCount('customers', 1);
    $this->assertDatabaseCount('practice_opportunities', 0);
    $this->assertDatabaseCount('sidial_events', 0);
    expect($lead->activities()->where('description', 'Sincronizzazione lead Sidial')->pluck('event')->sort()->values()->all())->toBe(['created', 'updated']);
    $this->actingAs(User::factory()->create()->assignRole('consultant'));
    $this->get(route('lead.index'))->assertOk()->assertDontSee('Modifica CRM');
    $this->get(route('lead.show', $lead))->assertForbidden();
    $this->get(route('lead.edit', $lead))->assertForbidden();
});

test('lead index always renders one link to the official Sidial portal', function (bool $enabled) {
    config(['sidial.enabled' => $enabled]);
    $list = $this->actingAs($this->owner)->get(route('lead.index'))->assertOk();
    $links = sidialPortalLinks($list->getContent());
    expect($links->length)->toBe(1)
        ->and($links->item(0)->getAttribute('href'))->toBe('https://viadema.sidial.cloud/index.php')
        ->and($links->item(0)->getAttribute('target'))->toBe('_blank')
        ->and($links->item(0)->getAttribute('rel'))->toBe('noopener noreferrer');
})->with([true, false]);

test('redelivery of an already applied event leaves customer and audit unchanged', function () {
    sidialCall($this);
    sidialEvent($this);
    $this->sync->run();
    $lead = Customer::sole();
    DB::table('sidial_events')->insert(['event_id' => 1, 'retry_at' => now()]);
    $this->sync->run();
    $this->assertDatabaseCount('customers', 1);
    $this->assertDatabaseCount('sidial_events', 0);
    expect($lead->fresh()->sidial_event_id)->toBe(1)->and($lead->activities()->count())->toBe(1);
});

test('operator can add genuine opportunity data to a synchronized lead', function () {
    sidialCall($this);
    sidialEvent($this);
    $this->sync->run();
    $lead = Customer::sole();
    $this->actingAs($this->owner);
    \Livewire\Livewire::test(\App\Livewire\Admin\Lead\LeadUpdate::class, ['id' => $lead->id])
        ->set('opportunityForm.notes', 'Opportunità richiesta in collaudo')->call('save')
        ->assertHasNoErrors()->assertRedirect(route('lead.show', $lead));
    expect($lead->practiceOpportunities()->sole()->notes)->toBe('Opportunità richiesta in collaudo');
});
