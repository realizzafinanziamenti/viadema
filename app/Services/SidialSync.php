<?php

namespace App\Services;

use App\Enums\CustomerStatus;
use App\Enums\LeadSource;
use App\Enums\LeadStatus;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class SidialSync
{
    public function checkConnection(): string
    {
        $source = DB::connection('sidial');
        if ($source->getDriverName() === 'sqlite' && app()->runningUnitTests()) {
            return 'test';
        }
        $cipher = $source->selectOne("SELECT variable_value AS cipher FROM information_schema.session_status WHERE variable_name = 'SSL_CIPHER'")->cipher ?? '';
        if ($cipher === '') {
            throw new \RuntimeException('TLS Sidial non attivo.');
        }

        return $cipher;
    }

    public function activate(): bool
    {
        if (! config('sidial.enabled')) {
            throw new \RuntimeException('Sidial disabilitato.');
        }
        $this->checkConnection();
        $baseline = DB::connection('sidial')->table('leadsStatusChangeLogRepl')
            ->selectRaw('COALESCE(MAX(id), 0) as cursor, CURRENT_TIMESTAMP as activated_at')->first();

        return DB::table('sidial_checkpoint')->insertOrIgnore(['id' => 1, ...(array) $baseline]) === 1;
    }

    public function run(): void
    {
        if (! config('sidial.enabled')) {
            return;
        }
        $this->checkConnection();
        $source = DB::connection('sidial');
        DB::transaction(function () use ($source) {
            $checkpoint = DB::table('sidial_checkpoint')->where('id', 1)->lockForUpdate()->first();
            if (! $checkpoint) {
                throw new \RuntimeException('Inizializzare il checkpoint con sidial:activate.');
            }
            $events = $source->table('leadsStatusChangeLogRepl');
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

        $pending = DB::table('sidial_events')->where('needs_review', false)->where('retry_at', '<=', now())
            ->orderBy('retry_at')->orderBy('event_id')->limit(50)->pluck('event_id');
        foreach ($pending as $id) {
            DB::transaction(function () use ($id) {
                // Serialize decisions on the same CRM identity, including first creation.
                DB::table('sidial_checkpoint')->where('id', 1)->lockForUpdate()->first();
                $queue = DB::table('sidial_events')->where('event_id', $id);
                $item = (clone $queue)->where('needs_review', false)->where('retry_at', '<=', now())->lockForUpdate()->first();
                if (! $item) {
                    return;
                }
                try {
                    $reason = DB::transaction(fn () => $this->apply($id));
                } catch (\Illuminate\Database\QueryException $e) {
                    $reason = $e->getConnectionName() === 'sidial' ? 'replica_error' : 'crm_write_error';
                }
                if ($reason === null) {
                    $queue->delete();

                    return;
                }

                $attempts = $item->attempts + 1;
                $review = $attempts >= 10;
                $queue->update(['reason' => $reason, 'attempts' => $attempts, 'needs_review' => $review,
                    'retry_at' => now()->addMinutes(2 ** min(8, $item->attempts))]);
                if ($review || $item->reason !== $reason) {
                    Log::warning('Sidial: evento da verificare', ['event_id' => $id, 'reason' => $reason, 'review' => $review]);
                }
            }, 3);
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

    private function apply(int $id): ?string
    {
        $db = DB::connection('sidial');
        $event = $db->table('leadsStatusChangeLogRepl')->where('id', $id)->first(['leadId', 'username', 'whenDate', 'leadStatus', 'actionType']);
        if (! $event || $event->actionType !== 'agent' || blank($event->username)) {
            return 'incomplete_event';
        }
        $lead = Customer::withTrashed()->where('sidial_id', $event->leadId)->lockForUpdate()->first() ?? new Customer;
        if ($lead->exists && ($lead->trashed() || ! $lead->isLead()
            || ($lead->sidial_event_at && $lead->sidial_event_at > $event->whenDate)
            || ((! $lead->sidial_event_at || $lead->sidial_event_at === $event->whenDate) && $lead->sidial_event_id >= $id))) {
            return null;
        }
        $operators = $db->table('users')->where('username', $event->username)->limit(2)->get(['id', 'email', 'active']);
        if ($operators->count() !== 1) {
            return 'unknown_operator';
        }
        $operator = $operators->first();
        $user = $this->resolveUser($operator);
        if (is_string($user)) {
            return $user;
        }
        $gate = Gate::forUser($user);
        if ($gate->denies('create', [Customer::class, CustomerStatus::LEAD]) || ($lead->exists && $gate->denies('update', $lead))) {
            return 'unauthorized';
        }
        $reason = $this->checkDisposition($event, $operator->id, $id);
        if ($reason !== null) {
            return $reason;
        }
        $outcome = trim((string) $event->leadStatus);
        $status = LeadStatus::fromImport($outcome);
        if (! $lead->exists && $status->excludesSidialCreation()) {
            return null;
        }
        $fields = ['name', 'surname', 'phone1', 'phone2', 'phone3', 'phone4', 'email', 'fiscalCode as tax_id', 'notes', 'address1 as address', 'municipality as city', 'province as state', 'zipCode as postal_code'];
        // callbackDatetime can survive cancellation. Only use a matching active recall.
        $record = $db->table('leads')->where('id', $event->leadId)->select($fields)
            ->selectSub($db->table('recalls')->select('whenCall')
                ->whereColumn('lead', 'leads.id')->whereColumn('whenCall', 'leads.callbackDatetime')
                ->where('active', 'y')->limit(1), 'callback_at')->first();
        if (! $record) {
            return 'missing_contact';
        }
        $identity = SidialNameNormalizer::normalize($record->name, $record->surname, $lead->first_name, $lead->last_name);
        $callback = $record->callback_at;
        unset($record->name, $record->surname, $record->callback_at);
        $record->phone = collect([$record->phone1, $record->phone2, $record->phone3, $record->phone4])
            ->map(fn ($phone) => preg_replace('/[\s()\-]/', '', (string) $phone))
            ->first(fn ($phone) => preg_match('/^\+?\d{10,23}$|^\d{24}$/D', $phone));
        unset($record->phone1, $record->phone2, $record->phone3, $record->phone4);
        $values = ($identity ?? []) + array_filter((array) $record, fn ($v) => filled($v));
        if (! $lead->exists && ! isset($values['first_name'], $values['last_name'], $values['phone'])) {
            return 'missing_identity';
        }
        if (($status === LeadStatus::NEW && ! in_array(mb_strtolower($outcome), ['new', 'nuovo'], true))
            || ($status === LeadStatus::NOT_FEASIBLE && $lead->lead_status !== $status)) {
            $status = null;
        }
        if (! $lead->exists) {
            $values['lead_source'] = LeadSource::DB_SIDIAL;
        }
        if (is_string($callback) && preg_match('/^(\d{4})-(\d\d)-(\d\d) (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D', $callback, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $values['recontact_date'] = substr($callback, 0, 10);
        }
        $values['user_id'] = $user->id;
        if ($lead->exists && $lead->user_id !== $user->id && $user->cannot('assign lead to user')) {
            unset($values['user_id']);
        }
        if ($lead->exists && $status && $lead->lead_status !== $status && $gate->denies('updateLeadStatus', $lead)) {
            return 'unauthorized_status';
        }
        if ($status || ! $lead->exists) {
            $values['lead_status'] = ($status ?? LeadStatus::NEW)->value;
        }
        $hashes = json_decode($lead->sidial_hashes ?? '{}', true);
        foreach ($values as $key => $value) {
            $current = $lead->getRawOriginal($key);
            if ($lead->exists && (isset($hashes[$key]) ? $hashes[$key] !== $this->fieldHash($key, $current) : filled($current))) {
                continue;
            }
            $lead->$key = $value;
            $hashes[$key] = $this->fieldHash($key, $lead->getAttributes()[$key]);
        }
        $lead->customer_status = CustomerStatus::LEAD;
        $lead->sidial_id = $event->leadId;
        $lead->sidial_event_id = $id;
        $lead->sidial_event_at = $event->whenDate;
        $lead->sidial_disposition = $outcome;
        $lead->sidial_hashes = json_encode($hashes, JSON_THROW_ON_ERROR);
        if (\Illuminate\Support\Facades\Validator::make($lead->getAttributes(), [
            'first_name' => 'required|string|max:255', 'last_name' => 'required|string|max:255', 'email' => 'nullable|email|max:255',
            'address' => 'nullable|string|max:255', 'city' => 'nullable|string|max:255', 'state' => 'nullable|string|max:255',
            'tax_id' => 'nullable|string|size:16', 'postal_code' => 'nullable|string|max:10', 'notes' => 'nullable|string|max:65535',
        ])->fails()) {
            return 'invalid_contact';
        }
        $duplicates = Customer::matchingLeadIdentity($lead->first_name, $lead->last_name, $lead->phone);
        if ($lead->exists) {
            $duplicates->whereKeyNot($lead->id);
        }
        if ($duplicates->exists() || $this->matchesLegacySpacing($lead)) {
            return 'duplicate_identity';
        }
        // Keep the normal customer observers and a CRM audit entry without copying contact details into logs.
        $auditEvent = $lead->exists ? 'updated' : 'created';
        $lead->disableLogging()->save();
        activity('lead')->performedOn($lead)->causedBy($user)->event($auditEvent)
            ->withProperties(['sidial_event_id' => $id])
            ->log('Sincronizzazione lead Sidial');

        return null;
    }

    private function fieldHash(string $key, mixed $value): string
    {
        // Eloquent serializes midnight, MariaDB returns only the DATE.
        return hash('sha256', $key === 'recontact_date' ? substr((string) $value, 0, 10) : (string) $value);
    }

    private function matchesLegacySpacing(Customer $lead): bool
    {
        // Only multi-word fields need a second check for legacy internal whitespace.
        if (! preg_match('/\s/u', $lead->first_name.$lead->last_name)) {
            return false;
        }

        $contacts = Customer::where('phone', $lead->phone);
        if ($lead->exists) {
            $contacts->whereKeyNot($lead->id);
        }

        return $contacts->select('first_name', 'last_name')->toBase()->get()->contains(
            fn ($contact) => SidialNameNormalizer::sameField($lead->first_name, $contact->first_name)
                && SidialNameNormalizer::sameField($lead->last_name, $contact->last_name)
        );
    }

    private function resolveUser(object $operator): User|string
    {
        if ($operator->active !== 'y') {
            return 'inactive_operator';
        }
        $email = strtolower(trim((string) $operator->email));
        if ($email === '') {
            return 'missing_operator_email';
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'invalid_operator_email';
        }
        if (DB::connection('sidial')->table('users')->where('id', '!=', $operator->id)
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])->exists()) {
            return 'duplicate_sidial_email';
        }

        // Include deleted accounts when checking uniqueness, but never assign to them.
        $users = User::withTrashed()->whereRaw('LOWER(TRIM(email)) = ?', [$email])->limit(2)->get();
        if ($users->count() > 1) {
            return 'duplicate_crm_email';
        }
        $user = $users->first();
        // A database collation may also ignore accents.
        if (! $user || strtolower(trim($user->email)) !== $email) {
            return 'unmatched_operator_email';
        }
        if ($user->trashed()) {
            return 'inactive_crm_user';
        }

        // Legacy links can veto a match in either direction, never supply one.
        if (DB::table('sidial_operators')
            ->where(fn ($q) => $q->where('operator_id', $operator->id)->where('user_id', '!=', $user->id))
            ->orWhere(fn ($q) => $q->where('user_id', $user->id)->where('operator_id', '!=', $operator->id))
            ->exists()) {
            return 'mapping_conflict';
        }

        return $user;
    }

    /** Read-only correlation, shared with the replica sampling command. */
    public function checkDisposition(object $event, int $operator, int $id): ?string
    {
        $db = DB::connection('sidial');
        $from = (new \DateTimeImmutable($event->whenDate))->modify('-2 hours')->format('Y-m-d H:i:s');
        $calls = $db->table('leadsCdrRepl')->where('lead', $event->leadId)->where('user', $operator)
            ->whereBetween('whenCall', [$from, $event->whenDate])->orderByDesc('whenCall')->limit(2)
            ->get(['whenCall', 'leadStatus', 'status']);
        $call = $calls->first();
        if (! $call) {
            return 'missing_cdr';
        }
        if ($call->whenCall === $calls->get(1)?->whenCall) {
            return 'ambiguous_cdr';
        }
        $outcome = LeadStatus::normalizeOutcome($event->leadStatus);
        $cdr = LeadStatus::normalizeOutcome($call->leadStatus);
        if (in_array(LeadStatus::normalizeOutcome($call->status), ['', 'in chiamata'], true)
            || in_array($outcome, ['', 'in chiamata'], true)
            || ($cdr !== $outcome && ! ($outcome === 'già cliente fides' && $cdr === 'gi cliente fides'))) {
            return 'cdr_mismatch';
        }
        $previous = $db->table('leadsStatusChangeLogRepl')->where('leadId', $event->leadId)
            ->where('username', $event->username)->where('actionType', 'agent')
            ->whereBetween('whenDate', [$call->whenCall, $event->whenDate])
            ->where(fn ($q) => $q->where('whenDate', '<', $event->whenDate)->orWhere('id', '<', $id))->exists();
        if ($previous) {
            return 'cdr_already_used';
        }

        return null;
    }
}
