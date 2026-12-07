<?php

namespace App\Services\Fides;

use DOMElement;
use DOMXPath;

final class ResponseParser
{
    public function parse(#[\SensitiveParameter] string $xml, string $key): SimulationResult
    {
        $doc = SoapXml::load($xml);
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('s', SoapXml::SOAP);
        $xpath->registerNamespace('f', SoapXml::NS);
        if ($xpath->query('/s:Envelope/s:Body/s:Fault')->length) {
            throw new FidesException('fault');
        }
        $responses = $xpath->query('/s:Envelope/s:Body/f:CQSIMCONResponse');
        if ($responses->length !== 1) {
            throw new FidesException('response');
        }
        SoapXml::validate($responses->item(0));
        $root = $xpath->query('f:CQSIMCONReturn', $responses->item(0))->item(0);
        if (! $root instanceof DOMElement) {
            throw new FidesException('response');
        }
        $read = static function (string $path, ?DOMElement $context = null) use ($xpath, $root): ?string {
            $nodes = $xpath->query($path, $context ?? $root);
            if ($nodes->length > 1) {
                throw new FidesException('response');
            }
            $value = $nodes->length ? trim($nodes->item(0)->textContent) : '';

            return $value === '' ? null : $value;
        };
        $logon = 'f:LK_COPY_MFTLOGON_B/f:MSFLOGON_REC/';
        $returnedKey = $read($logon.'f:MSFLOGON_HEADER/f:MSFLOGON_TMP_KEY');
        if ($returnedKey !== null && $returnedKey !== $key) {
            throw new FidesException('response');
        }
        $status = $read($logon.'f:MSFLOGON_OUTPUT/f:MSFOLOGON_STATUS');
        $error = $read($logon.'f:MSFLOGON_OUTPUT/f:MSFOLOGON_ERRORE');
        $code = static fn (?string $value) => $value !== null && preg_match('/^[A-Za-z0-9_-]{1,10}$/D', $value) ? $value : null;
        $description = $read($logon.'f:MSFLOGON_OUTPUT/f:MSFOLOGON_ERRORE_DES');
        $diagnostics = ['logon' => ['status' => $code($status), 'error' => $code($error)]
            + LogonDiagnostic::describe($description)];
        if ($error !== null && in_array($error, config('fides.authentication_errors', []), true)) {
            throw new FidesException('authentication', $diagnostics);
        }
        if ($status === 'KO' || ($status !== null && in_array($status, config('fides.failure_statuses', []), true))
            || ($error !== null && in_array($error, config('fides.error_codes', []), true))) {
            throw new FidesException('logon_error', $diagnostics);
        }
        $logonState = $status !== null && in_array($status, config('fides.success_statuses', []), true)
            && ($error === null || in_array($error, config('fides.no_error_codes', []), true))
            ? 'confirmed_success' : 'unknown';
        // Until the ERR severity dictionary is supplied, fail closed on any diagnostic.
        foreach ($xpath->query('f:LK_COPY_MFTERR_O//f:MSFERR_ERRORI', $root) as $diagnostic) {
            if ($read('f:MSFERR_CODICE', $diagnostic) !== null || $read('f:MSFERR_DESCRIZIONE', $diagnostic) !== null) {
                throw new FidesException('application', $diagnostics + ['application' => [
                    'code' => $code($read('f:MSFERR_CODICE', $diagnostic)),
                    'type' => $code($read('f:MSFERR_TIPO', $diagnostic)),
                    'field' => $code($read('f:MSFERR_N_CAMPO', $diagnostic)),
                    'message_code' => $code($read('f:MSFERR_COD_MSG', $diagnostic)),
                    'description_present' => $read('f:MSFERR_DESCRIZIONE', $diagnostic) !== null,
                ]]);
            }
        }
        $base = 'f:LK_COPY_MFTCQSIM_B/f:MFTCQSIM_TEXT/';
        $output = $base.'f:MFTCQSIM_DATI_OUTPUT/f:MFTCQSIM_OUT_';
        $money = static function (?string $value, ?string $sign = null): ?string {
            if ($sign !== null && ! in_array($sign, ['+', '-'], true)) {
                throw new FidesException('response');
            }

            return $value === null ? null : Decimal::money(($sign === '-' ? '-' : '').$value);
        };
        $figures = [];
        foreach (['financed' => 'FINANZIATO', 'net' => 'DA_EROGARE', 'payment' => 'IMPORTO_RATA'] as $name => $field) {
            $sign = $name === 'payment' ? null : $read($base.'f:MFTCQSIM_DATI_OUTPUT_2/f:MFTCQSIM_OUT_'.$field.'_S');
            $figures[$name] = $money($read($output.$field), $sign);
        }
        $figures['installments'] = $read($output.'NUMERO_RATE');
        $figures['total'] = $money($read($output.'MONTANTE'));
        $figures['disbursable'] = $money($read($base.'f:MFTCQSIM_DATI_OUTPUT_2/f:MFTCQSIM_OUT_EROGABILE'),
            $read($base.'f:MFTCQSIM_DATI_OUTPUT_2/f:MFTCQSIM_OUT_EROGABILE_S'));
        // WSDL decimals already have an explicit separator: 7.25 means 7.25%, not 0.0725%.
        foreach (['tan', 'taeg', 'teg'] as $rate) {
            $figures[$rate] = $read($output.strtoupper($rate));
        }
        if ($logonState === 'confirmed_success' && count(array_filter($figures, fn ($value) => $value !== null)) === 0) {
            throw new FidesException('financial', $diagnostics);
        }
        $costs = [];
        foreach (['BANCA_INTERESSI', 'COSTO_FINANZIARIA', 'BANCA_COMMISSIONI', 'COSTO_BANCA', 'BANCA_IMPOSTE', 'PV_COSTO', 'PI_COSTO', 'SPESE', 'COMMISSIONI_FISSE', 'COMM_PER_RATA', 'COMM_PER_DURATA', 'SPESE_FISSE', 'SPESE_PER_DURATA'] as $field) {
            $costs[$field] = $money($read($output.$field));
        }
        $commissions = [];
        // Keep each chain separate; never sum base/maturity/service amounts.
        foreach (['FPPVP', 'FPPVA'] as $message) {
            foreach ($xpath->query('f:LK_COPY_MFT'.$message.'_O//f:MFT'.$message.'_CATENA', $root) as $chain) {
                $item = ['source' => $message];
                foreach (['TOT_PRV_BASE', 'TOT_PRV_MATURAZ', 'TOT_PRV_SERVIZI', 'TOT_PREMI'] as $field) {
                    $item[$field] = $money($read('f:MFT'.$message.'_'.$field, $chain));
                }
                $commissions[] = $item;
            }
        }

        // Only short technical codes are retained, never free-form provider messages.
        $code = static fn (?string $value) => $value !== null && preg_match('/^[A-Za-z0-9_-]{1,4}$/D', $value) ? $value : null;

        return new SimulationResult($figures, $costs, $commissions, $logonState, [
            'status' => $code($status), 'error' => $code($error),
        ]);
    }
}
