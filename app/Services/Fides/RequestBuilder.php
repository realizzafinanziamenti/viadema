<?php

namespace App\Services\Fides;

use DOMDocument;
use DOMElement;

final class RequestBuilder
{
    public function build(SimulationInput $input, string $key): string
    {
        $v = $input->values;
        $c = $input->combination;
        $date = fn ($value) => str_replace('-', '', $value);
        $data = [
            'LK_COPY_MFTLOGON_B' => ['MSFLOGON_REC' => [
                'MSFLOGON_HEADER' => [
                    'MSFLOGON_TMP_KEY' => $key,
                    'MSFLOGON_ID_CHIAMANTE' => config('fides.caller'),
                    'MSFLOGON_TRANSAZIONE' => 'CQSIMCON',
                ],
                'MSFLOGON_INPUT' => [
                    'MSFILOGON_MSG_LEN' => '624',
                    'MSFILOGON_MSG_CODE' => 'LOGON',
                    'MSFILOGON_MSG_VERSIONE' => '2',
                    'MSFILOGON_SENDER_TIPO' => config('fides.sender_type'),
                    'MSFILOGON_SENDER_CODICE' => config('fides.sender'),
                    'MSFILOGON_TIPO_CARICAMENTO' => 'ES',
                    'MSFILOGON_MASFE_RELEASE' => '1',
                    'MSFILOGON_UTENTE' => config('fides.user'),
                    'MSFILOGON_FORMATO_MSG' => 'VF',
                ],
            ]],
            'LK_COPY_MFTCQSIM_B' => ['MFTCQSIM_TEXT' => [
                'MFTCQSIM_HEADER' => [
                    'MFTCQSIM_MSG_LEN' => (string) config('fides.message_length'),
                    'MFTCQSIM_MSG_CODE' => 'CQSIM',
                    'MFTCQSIM_MSG_VERSIONE' => '2',
                ],
                'MFTCQSIM_DATI_INPUT' => [
                    'MFTCQSIM_IN_MODALITA' => '',
                    'MFTCQSIM_DATI_CEDENTE' => [
                        'MFTCQSIM_IN_DATA_NASCITA' => $date($v['birthDate']),
                        'MFTCQSIM_IN_SESSO' => $v['sex'],
                        'MFTCQSIM_IN_DATA_ASSUNZIONE' => empty($v['employmentDate']) ? null : $date($v['employmentDate']),
                    ],
                    'MFTCQSIM_DATI_VARI' => [
                        'MFTCQSIM_IN_NUMERO_RATE' => (string) $v['installments'],
                        'MFTCQSIM_IN_IMPORTO_RATA' => Decimal::cents($v['monthlyPayment']),
                        'MFTCQSIM_IN_BANCA' => $c['bank'],
                        'MFTCQSIM_IN_PRODOTTO' => $c['product'],
                        'MFTCQSIM_IN_NETTO_MENSILE' => Decimal::cents($v['monthlyIncome']),
                        'MFTCQSIM_IN_TABELLA_FINANZ' => $c['table'],
                        'MFTCQSIM_IN_ASSICURAZIONE' => $c['insurance'],
                        'MFTCQSIM_IN_TIPO_AMMI' => ($v['customerType'] ?? '') ?: null,
                        'MFTCQSIM_IN_CED_DATA_DECORR' => $date($v['effectiveDate']),
                        'MFTCQSIM_IN_DATA_INSERIMENTO' => now()->format('Ymd'),
                        'MFTCQSIM_IN_MODALITA_CALCOLO' => ' ',
                    ],
                ],
                'MFTCQSIM_DATI_INPUT_2' => [
                    'MFTCQSIM_IN_ASSICURAZIONE_2' => $c['employment_insurance'],
                    'MFTCQSIM_IN_QUALIFICA' => $v['qualification'],
                ],
                'MFTCQSIM_DATI_INPUT_5' => ['MFTCQSIM_IN_CALCOLA_QUOTA' => 'N'],
                'MFTCQSIM_DATI_INPUT_6' => [
                    'MFTCQSIM_IN_CATEGORIA_ATC' => ($v['category'] ?? '') ?: null,
                    'MFTCQSIM_IN_SIM_EVO' => 'N',
                ],
            ]],
        ];
        $doc = new DOMDocument('1.0', 'UTF-8');
        $envelope = $doc->appendChild($doc->createElementNS(SoapXml::SOAP, 'soapenv:Envelope'));
        $body = $envelope->appendChild($doc->createElementNS(SoapXml::SOAP, 'soapenv:Body'));
        $operation = $body->appendChild($doc->createElementNS(SoapXml::NS, 'ser:CQSIMCON'));
        $this->append($doc, $operation, ['inputData' => $data]);
        SoapXml::validate($operation);

        return $doc->saveXML();
    }

    private function append(DOMDocument $doc, DOMElement $parent, array $data): void
    {
        foreach ($data as $name => $value) {
            if ($value === null) {
                continue;
            }
            $element = $parent->appendChild($doc->createElementNS(SoapXml::NS, 'ser:'.$name));
            if (is_array($value)) {
                $this->append($doc, $element, $value);
            } else {
                $element->appendChild($doc->createTextNode($value));
            }
        }
    }
}
