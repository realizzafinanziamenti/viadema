<?php

namespace App\Console\Commands;

use App\Services\Fides\CallSequence;
use App\Services\Fides\CommercialCatalog;
use App\Services\Fides\FidesClient;
use App\Services\Fides\FidesException;
use App\Services\Fides\RequestBuilder;
use App\Services\Fides\SimulationInput;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class FidesPreflight extends Command
{
    protected $signature = 'fides:preflight {--life= : ID della riga vita nel catalogo} {--employment= : ID della riga impiego compatibile} {--send : Una sola chiamata TEST, solo se FIDES_ENABLED=true}';

    protected $description = 'Valida una prova sintetica CQSIM 1726/v2 senza rete per default';

    public function handle(CommercialCatalog $catalog, FidesClient $client, RequestBuilder $builder, CallSequence $sequence): int
    {
        try {
            $client->assertConfigured(false);
            // Fixed synthetic scenario from the supplied example, with current future decorrenza.
            // No customers/practices are loaded, and no names or fiscal codes are sent.
            $input = SimulationInput::from([
                'combination' => (string) $this->option('life'),
                'employmentCombination' => $this->option('employment'),
                'birthDate' => '1970-10-10', 'employmentDate' => '2010-11-10',
                'effectiveDate' => now()->addMonthNoOverflow()->startOfMonth()->format('Y-m-d'),
                'sex' => 'M', 'customerType' => 'R', 'qualification' => 'P',
                'category' => '', 'monthlyPayment' => '150.00',
                'monthlyIncome' => '3001.00', 'installments' => '120',
            ], $catalog);
            // Reserve a real sequence even for dry-run; never reset or reuse it.
            $builder->build($input, $sequence->next());
            $this->info('Preflight OK: endpoint TEST, CQSIM 1726/v2, XML valido, progressivo persistente, combinazione CSV presente, scenario sintetico.');
            $this->warn('Ipotesi non confermate: equivalenza caller/user, qualifica P, ammissibilita commerciale TEST. Nessuna conferma fornitore implicita.');
            if (! $this->option('send')) {
                $this->line('Nessuna chiamata HTTP. Invio locale: '.(config('fides.enabled') ? 'abilitato' : 'disabilitato'));

                return self::SUCCESS;
            }
            $client->assertConfigured();
            // Durable one-shot guard. A timeout must never lead to a second automatic attempt.
            $marker = config('fides.sequence_path').'.first-test-attempt';
            $guard = @fopen($marker, 'x');
            if ($guard === false) {
                $this->error('Tentativo gia registrato o guardia non scrivibile: nessuna chiamata eseguita.');

                return self::FAILURE;
            }
            fclose($guard);
            $result = $client->simulate($input);
            $this->line('Risposta SOAP interpretata. LOGON: '.$result->logonState);
            // Codes only; no response XML, identifiers, free-form messages or request data.
            $this->line('Codici LOGON: '.json_encode($result->logonCodes));
            $complete = count(array_filter(array_intersect_key($result->figures, array_flip(['total', 'financed', 'disbursable', 'net'])), fn ($value) => $value !== null)) === 4;
            $coherent = $result->financialState === 'coherent';
            $this->line('Campi economici richiesti presenti: '.($complete ? 'si' : 'no'));
            $this->line('Output standard coerenti con rata e durata input: '.($coherent ? 'si' : 'no'));
            if ($result->logonState !== 'confirmed_success' || ! $coherent) {
                $this->warn('Simulazione non confermata. Nessun secondo tentativo.');

                return self::FAILURE;
            }
            $this->info('Simulazione TEST confermata e coerente.');

            return self::SUCCESS;
        } catch (FidesException $e) {
            $this->error('Esito tecnico: '.$e->kind.'. '.$e->getMessage());
            $this->line('Diagnostica: '.json_encode($e->diagnostics));
        } catch (ValidationException) {
            $this->error('Preflight non valido: verificare selezione commerciale e qualifica configurata. Nessuna chiamata eseguita.');
        }

        return self::FAILURE;
    }
}
