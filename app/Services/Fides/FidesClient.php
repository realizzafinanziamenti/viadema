<?php

namespace App\Services\Fides;

final class FidesClient
{
    public function __construct(
        private RequestBuilder $builder,
        private CallSequence $sequence,
        private SoapTransport $transport,
        private ResponseParser $parser,
    ) {}

    public function simulate(SimulationInput $input): SimulationResult
    {
        $this->assertConfigured();
        $key = $this->sequence->next();

        return $this->parser->parse($this->transport->send($this->builder->build($input, $key)), $key)->standard($input);
    }

    public function assertConfigured(bool $requireEnabled = true): void
    {
        if (($requireEnabled && ! config('fides.enabled')) || config('fides.environment') !== 'test'
            || config('fides.sender_type') !== 'SA'
            || config('fides.endpoints.test') !== 'https://evotr.cedacri.it/WebServiceMasfe_TEST/ocsService/CQSIMCON'
            || ! preg_match('/^[A-Za-z0-9_\-]{1,10}$/D', (string) config('fides.caller'))
            || ! preg_match('/^[A-Za-z0-9_\-]{1,10}$/D', (string) config('fides.user'))
            || ! preg_match('/^\d{1,9}$/D', (string) config('fides.sender'))
            || (string) config('fides.message_length') !== '1726') {
            throw new FidesException('configuration');
        }
    }
}
