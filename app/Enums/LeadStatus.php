<?php

namespace App\Enums;

use Illuminate\Validation\Rules\Enum;

enum LeadStatus: string
{
    case NEW = 'new';
    case TO_RECONTACT = 'to_recontact';
    case IN_NEGOTIATION = 'in_negotiation';
    case NOT_FEASIBLE = 'not_feasible';
    case NOT_FEASIBLE_RETIRED = 'not_feasible_retired';
    case NOT_FEASIBLE_EMPLOYEE = 'not_feasible_employee';
    case NEGOTIATION_FAILED = 'negotiation_failed';
    case FEASIBLE_PENDING = 'feasible_pending';
    case FEASIBLE_PRACTICE = 'feasible_practice';
    case FEASIBLE = 'feasible';
    case AWAITING_DOCUMENTATION = 'Attesa documentazione';
    case NOT_INTERESTED = 'Non interessato';
    case AWAITING_CDS = 'Attesa CDS';
    case INTERNAL_RENEWAL = 'Rinnovo interno';
    case EXTERNAL_RENEWAL = 'Rinnovo esterno';
    case INTERNAL_RENEWAL_NOT_INTERESTED = 'Rinnovo interno N.I.';
    case EXTERNAL_RENEWAL_NOT_INTERESTED = 'Rinnovo esterno N.I.';
    case UNREACHABLE = 'Irreperibile';
    case NOT_ANSWERING = 'Non risponde';
    case ALREADY_RENEWED = 'Ha già rinnovato';
    case WRONG_NUMBER = 'Numero errato';
    case DECEASED = 'Deceduto';
    case INTERESTED = 'Interessato';

    public static function assignmentRule(?self $current): Enum
    {
        return (new Enum(self::class))
            ->except($current === self::NOT_FEASIBLE ? [] : [self::NOT_FEASIBLE]);
    }

    public function excludesSidialCreation(): bool
    {
        return in_array($this, [self::WRONG_NUMBER, self::NOT_ANSWERING, self::DECEASED], true);
    }

    public static function normalizeOutcome(?string $text): string
    {
        $value = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text ?? '')));

        return match ($value) {
            'ha gi rinnovato', 'ha gia rinnovato' => mb_strtolower(self::ALREADY_RENEWED->value),
            default => $value,
        };
    }

    public static function fromImport(?string $text): self
    {
        $normalized = self::normalizeOutcome($text);
        foreach (self::cases() as $status) {
            if ($normalized === mb_strtolower($status->value) || $normalized === mb_strtolower($status->getLabelText())) {
                return $status;
            }
        }

        return $normalized === 'fattibile' ? self::FEASIBLE : self::NEW;
    }

    /**
     * Get the display label for the current lead status
     */
    public function getLabelText(): string
    {
        return match ($this) {
            self::NEW => 'Nuovo',
            self::TO_RECONTACT => 'Da Ricontattare',
            self::IN_NEGOTIATION => 'In Trattativa',
            self::NOT_FEASIBLE => 'Non Fattibile',
            self::NOT_FEASIBLE_RETIRED => 'Non Fattibile Pensionato',
            self::NOT_FEASIBLE_EMPLOYEE => 'Non Fattibile Dipendente',
            self::NEGOTIATION_FAILED => 'Trattativa Fallita',
            self::FEASIBLE_PENDING => 'Fattibile in Attesa',
            self::FEASIBLE_PRACTICE => 'Fattibile Pratica',
            self::FEASIBLE => 'Completa',
            self::AWAITING_DOCUMENTATION => 'Attesa Doc',
            self::NOT_INTERESTED => 'Non interessato',
            self::AWAITING_CDS => 'Attesa CDS/Quota/Preventivo',
            self::INTERNAL_RENEWAL => 'Rinnovo interno',
            self::EXTERNAL_RENEWAL => 'Rinnovo esterno',
            self::INTERNAL_RENEWAL_NOT_INTERESTED => 'Rinnovo interno N.I.',
            self::EXTERNAL_RENEWAL_NOT_INTERESTED => 'Rinnovo esterno N.I.',
            self::UNREACHABLE => 'Irreperibile',
            self::NOT_ANSWERING => 'Non risponde',
            self::ALREADY_RENEWED, self::WRONG_NUMBER, self::DECEASED => $this->value,
            self::INTERESTED => 'Interessato',
        };
    }

    /**
     * Get the CSS class for the current lead status
     */
    public function getLabelColor(): string
    {
        return match ($this) {
            self::NEW => 'lead-status-new',
            self::NOT_FEASIBLE => 'lead-status-not-feasible',
            self::TO_RECONTACT => 'lead-status-to-recontact',
            self::FEASIBLE => 'lead-status-feasible',
            self::IN_NEGOTIATION => 'lead-status-in-negotiation',
            self::AWAITING_DOCUMENTATION => 'lead-status-in-negotiation',
            self::NOT_INTERESTED => 'lead-status-not-feasible',
            self::NOT_FEASIBLE_RETIRED => 'lead-status-not-feasible',
            self::NOT_FEASIBLE_EMPLOYEE => 'lead-status-not-feasible',
            self::NEGOTIATION_FAILED => 'lead-status-not-feasible',
            self::FEASIBLE_PENDING => 'lead-status-feasible-pending',
            self::FEASIBLE_PRACTICE => 'lead-status-feasible-practice',
            self::AWAITING_CDS => 'lead-status-awaiting-cds',
            self::INTERNAL_RENEWAL => 'lead-status-to-recontact',
            self::EXTERNAL_RENEWAL => 'lead-status-to-recontact',
            self::INTERNAL_RENEWAL_NOT_INTERESTED => 'lead-status-in-negotiation',
            self::EXTERNAL_RENEWAL_NOT_INTERESTED => 'lead-status-in-negotiation',
            self::UNREACHABLE => 'lead-status-in-negotiation',
            self::NOT_ANSWERING => 'lead-status-in-negotiation',
            self::ALREADY_RENEWED => 'lead-status-to-recontact',
            self::WRONG_NUMBER, self::DECEASED => 'lead-status-not-feasible',
            self::INTERESTED => 'lead-status-new',

        };
    }
}
