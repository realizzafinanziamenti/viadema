<?php

namespace App\Services\Fides;

use RuntimeException;

class FidesException extends RuntimeException
{
    public function __construct(public readonly string $kind, public readonly array $diagnostics = [])
    {
        parent::__construct(match ($kind) {
            'configuration' => 'Simulatore Fides TEST non configurato: contattare l’amministratore.',
            'schema' => 'Schema contrattuale Fides mancante o illeggibile.',
            'catalog' => 'Catalogo Fides non disponibile o combinazione non valida.',
            'authentication' => 'Autenticazione Fides TEST rifiutata. Verificare le credenziali lato server.',
            'application' => 'Fides ha rifiutato la simulazione. Verificare parametri e codici autorizzati.',
            'financial' => 'Output finanziari standard assenti o incoerenti: simulazione non confermata.',
            'logon' => 'Esito LOGON Fides non riconosciuto. Occorre verificare la configurazione tecnica.',
            'logon_error' => 'Fides ha rifiutato il LOGON. Verificare i codici diagnostici; il motivo potrebbe non essere documentato.',
            'timeout' => 'Fides non ha risposto entro il tempo previsto. Esito della richiesta non noto.',
            'transport' => 'Servizio Fides temporaneamente non raggiungibile.',
            'fault' => 'Il servizio Fides ha restituito un errore SOAP.',
            'sequence' => 'Progressivo Fides non disponibile. Contattare l’amministratore.',
            default => 'Risposta Fides non valida o incompleta.',
        });
    }
}
