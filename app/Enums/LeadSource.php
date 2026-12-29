<?php

namespace App\Enums;

enum LeadSource: string
{
    case DB_SIDIAL = 'db_sidial';
    case TIK_TOK = 'tik_tok';
    case META = 'meta';
    case SEARCH_ENGINE = 'search_engine';
    case REFERRAL = 'referral';
    case OTHER = 'other';
    case INTERN_DOC = 'portafoglio_interno';
    case EXTERN_DOC = 'portafoglio_esterno';
    case FIDES_PORTFOLIO = 'portafoglio_fides';
    case LEAD_AB = 'lead_ab';
    case LEAD_IA = 'lead_ia';

    /**
     * Get the display label for the current lead source
     */
    public function getLabelText(): string
    {
        return match ($this) {
            self::DB_SIDIAL => 'DB Sidial',
            self::TIK_TOK => 'Tik Tok',
            self::META => 'Meta',
            self::SEARCH_ENGINE => 'Motore di Ricerca',
            self::REFERRAL => 'Passaparola',
            self::OTHER => 'Altro',
            self::INTERN_DOC => 'Portafoglio interno',
            self::EXTERN_DOC => 'Portafoglio Esterno',
            self::FIDES_PORTFOLIO => 'Portafoglio Fides',
            self::LEAD_AB => 'LEAD AB',
            self::LEAD_IA => 'LEAD IA',
        };
    }
}
