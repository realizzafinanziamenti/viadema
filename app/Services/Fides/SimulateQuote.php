<?php

namespace App\Services\Fides;

class SimulateQuote
{
    public function __construct(private CommercialCatalog $catalog, private FidesClient $client) {}

    public function run(array $parameters): SimulationResult
    {
        if (! config('fides.enabled')) {
            throw new FidesException('configuration');
        }

        return $this->client->simulate(SimulationInput::from($parameters, $this->catalog));
    }
}
