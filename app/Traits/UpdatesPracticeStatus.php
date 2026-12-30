<?php

namespace App\Traits;

use App\Enums\PracticeStatus;
use App\Models\Practice;
use App\Services\PracticeNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Enum;
use Masmerise\Toaster\Toaster;

trait UpdatesPracticeStatus
{
    protected function persistPracticeStatus(?Practice $selection): Practice
    {
        abort_unless($selection, 403);
        $practice = DB::transaction(function () use ($selection) {
            $practice = Practice::query()->lockForUpdate()->findOrFail($selection->getKey());
            Gate::authorize('updateStatus', $practice);
            $this->validate([
                'selectedPracticeStatus' => ['required', new Enum(PracticeStatus::class)],
                'disbursementDate' => ['required_if:selectedPracticeStatus,disbursed', 'nullable', 'date'],
            ]);

            $oldStatus = $practice->practice_status;
            $practice->practice_status = PracticeStatus::from($this->selectedPracticeStatus);
            if ($practice->practice_status === PracticeStatus::DISBURSED) {
                $practice->disbursement_date = $this->disbursementDate;
            }
            $practice->save();
            PracticeNotifications::statusChanged($practice, $oldStatus, $practice->practice_status);

            return $practice;
        });

        Toaster::success('Stato della pratica aggiornato con successo');

        return $practice;
    }
}
