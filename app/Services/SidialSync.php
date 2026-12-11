<?php

namespace App\Services;

use App\Enums\CustomerStatus;
use App\Enums\LeadStatus;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class SidialSync
{
    public function run(): void
    {
        $source = DB::connection('sidial');
        if ($source->getDriverName() === 'mariadb' && blank($source->getConfig('options')[\PDO::MYSQL_ATTR_SSL_CA] ?? null)) {
            throw new \RuntimeException('Configurare la CA Sidial.');
        }
        DB::transaction(function () use ($source) {
            $checkpoint = DB::table('sidial_checkpoint')->where('id', 1)->lockForUpdate()->first();
            $events = $source->table('leadsStatusChangeLogRepl');
            if (! $checkpoint) {
                $baseline = $events->selectRaw('COALESCE(MAX(id), 0) as cursor, CURRENT_TIMESTAMP as activated_at')->first();
                DB::table('sidial_checkpoint')->insert(['id' => 1, ...(array) $baseline]);

                return;
            }

            $batch = $events->where('id', '>', $checkpoint->cursor)->orderBy('id')->limit(200)->get(['id', 'actionType', 'whenDate']);
            $cursor = $this->capture($batch, $checkpoint->cursor, $checkpoint->activated_at);
            // An ID gap may be a rollback or a transaction still arriving on the replica.
            $gap = DB::table('sidial_gaps')->where('retry_at', '<=', now())->orderBy('retry_at')->orderBy('first_id')->first();
            if ($gap) {
                $late = $source->table('leadsStatusChangeLogRepl')->whereBetween('id', [$gap->first_id, $gap->last_id])
                    ->orderBy('id')->limit(200)->get(['id', 'actionType', 'whenDate']);
                DB::table('sidial_gaps')->where('first_id', $gap->first_id)->delete();
                $found = $this->capture($late, $gap->first_id - 1, $checkpoint->activated_at);
                $this->rememberGap($found + 1, $gap->last_id);
            }
            if ($batch->isNotEmpty()) {
                DB::table('sidial_checkpoint')->where('id', 1)->update(['cursor' => $cursor]);
            }
        });

        $pending = DB::table('sidial_events')->where('retry_at', '<=', now())->orderBy('retry_at')->orderBy('event_id')->limit(50)->get();
        foreach ($pending as $item) {
            try {
                DB::transaction(function () use ($item) {
                    $queue = DB::table('sidial_events')->where('event_id', $item->event_id);
                    if ($queue->lockForUpdate()->first() && $this->apply($item->event_id)) {
                        $queue->delete();
                    } else {
                        $this->defer($item);
                    }
                });
            } catch (\Exception $e) {
                Log::warning('Sidial: evento rinviato', ['event_id' => $item->event_id, 'type' => $e::class]);
                $this->defer($item);
            }
        }
    }

    private function capture(iterable $events, int $cursor, string $activated): int
    {
        foreach ($events as $event) {
            $this->rememberGap($cursor + 1, $event->id - 1);
            if ($event->actionType === 'agent' && $event->whenDate > $activated) {
                DB::table('sidial_events')->insert(['event_id' => $event->id, 'retry_at' => now()]);
            }
            $cursor = $event->id;
        }

        return $cursor;
    }

    private function rememberGap(int $first, int $last): void
    {
        if ($first <= $last) {
            DB::table('sidial_gaps')->insert(['first_id' => $first, 'last_id' => $last, 'retry_at' => now()->addMinute()]);
        }
    }

    private function defer(object $item): void
    {
        DB::table('sidial_events')->where('event_id', $item->event_id)->update([
            'attempts' => $item->attempts + 1,
            'retry_at' => now()->addMinutes(2 ** min(8, $item->attempts)),
        ]);
    }

    private function apply(int $id): bool
    {
        $db = DB::connection('sidial');
        $event = $db->table('leadsStatusChangeLogRepl')->where('id', $id)->first(['leadId', 'username', 'whenDate', 'leadStatus', 'actionType']);
        if (! $event || $event->actionType !== 'agent' || blank($event->username)) {
            return false;
        }
        $operators = $db->table('users')->where('username', $event->username)->limit(2)->pluck('id');
        if ($operators->count() !== 1) {
            return false;
        }
        $operator = $operators->first();
        $userId = DB::table('sidial_operators')->where('operator_id', $operator)->value('user_id');
        $user = $userId ? User::find($userId) : null;
        if (! $user || Gate::forUser($user)->denies('create', [Customer::class, CustomerStatus::LEAD])) {
            return false;
        }
        // No call ID on the event. Require the same lead, agent, disposition and a nearby CDR.
        $from = (new \DateTimeImmutable($event->whenDate))->modify('-15 minutes')->format('Y-m-d H:i:s');
        $calls = $db->table('leadsCdrRepl')->where('lead', $event->leadId)->where('user', $operator)
            ->where('status', $event->leadStatus)->whereBetween('whenCall', [$from, $event->whenDate])
            ->whereNotIn('status', ['', 'In chiamata'])->limit(2)->pluck('id');
        if ($calls->count() !== 1) {
            return false;
        }
        $fields = ['name as first_name', 'surname as last_name', 'phone1', 'phone2', 'phone3', 'phone4', 'email', 'fiscalCode as tax_id', 'notes', 'address1 as address', 'municipality as city', 'province as state', 'zipCode as postal_code'];
        $record = $db->table('leads')->where('id', $event->leadId)->first($fields);
        if (! $record) {
            return false;
        }

        $lead = Customer::withTrashed()->where('sidial_id', $event->leadId)->lockForUpdate()->first() ?? new Customer;
        if ($lead->exists && ($lead->trashed() || ! $lead->isLead() || $lead->sidial_event_id >= $id)) {
            return true;
        }
        $record->phone = collect([$record->phone1, $record->phone2, $record->phone3, $record->phone4])
            ->map(fn ($phone) => preg_replace('/[\s()\-]/', '', (string) $phone))
            ->first(fn ($phone) => preg_match('/^\+?\d{10,23}$|^\d{24}$/D', $phone));
        unset($record->phone1, $record->phone2, $record->phone3, $record->phone4);
        $values = array_filter((array) $record, fn ($v) => filled($v));
        if (! $lead->exists && ! isset($values['first_name'],$values['last_name'],$values['phone'])) {
            return false;
        }
        $status = LeadStatus::tryFrom($event->leadStatus) ?? collect(LeadStatus::cases())->first(fn ($s) => mb_strtolower($s->getLabelText()) === mb_strtolower($event->leadStatus));
        $values['user_id'] = $user->id;
        if ($status || ! $lead->exists) {
            $values['lead_status'] = ($status ?? LeadStatus::NEW)->value;
        }
        $hashes = json_decode($lead->sidial_hashes ?? '{}', true);
        foreach ($values as $key => $value) {
            $current = $lead->getRawOriginal($key);
            if ($lead->exists && (isset($hashes[$key]) ? $hashes[$key] !== hash('sha256', (string) $current) : filled($current))) {
                continue;
            }
            $lead->$key = $value;
            $hashes[$key] = hash('sha256', (string) $value);
        }
        $lead->customer_status = CustomerStatus::LEAD;
        $lead->sidial_id = $event->leadId;
        $lead->sidial_event_id = $id;
        $lead->sidial_hashes = json_encode($hashes, JSON_THROW_ON_ERROR);
        if (\Illuminate\Support\Facades\Validator::make($lead->getAttributes(), [
            'first_name' => 'required|string|max:255', 'last_name' => 'required|string|max:255', 'email' => 'nullable|email|max:255',
            'tax_id' => 'nullable|string|size:16', 'postal_code' => 'nullable|string|max:10', 'notes' => 'nullable|string|max:65535',
        ])->fails()) {
            return false;
        }
        $duplicates = Customer::matchingLeadIdentity($lead->first_name, $lead->last_name, $lead->phone);
        if ($lead->exists) {
            $duplicates->whereKeyNot($lead->id);
        }
        if ($duplicates->exists()) {
            return false;
        }
        $lead->save();

        return true;
    }
}
