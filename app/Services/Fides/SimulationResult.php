<?php

namespace App\Services\Fides;

final readonly class SimulationResult
{
    public function __construct(
        public array $figures,
        public array $costs,
        public array $commissions,
        public string $logonState = 'unknown',
        public array $logonCodes = [],
        public string $financialState = 'not_evaluated',
        public array $rawFigures = [],
    ) {}

    public function toArray(): array
    {
        return ['figures' => $this->figures, 'costs' => $this->costs, 'commissions' => $this->commissions,
            'logon_state' => $this->logonState, 'financial_state' => $this->financialState,
            'raw_figures' => $this->rawFigures];
    }

    public function standard(SimulationInput $input): self
    {
        $valid = true;
        $cents = [];
        foreach (['total', 'financed', 'disbursable', 'net'] as $field) {
            $value = $this->figures[$field] ?? null;
            if ($value === null || str_starts_with($value, '-')) {
                $valid = false;

                continue;
            }
            $cents[$field] = (int) Decimal::cents($value);
            $valid = $valid && $cents[$field] > 0;
        }
        $expected = (int) Decimal::cents($input->values['monthlyPayment']) * (int) $input->values['installments'];
        $valid = $valid && $cents['total'] === $expected
            && $cents['financed'] <= $cents['total']
            && $cents['disbursable'] <= $cents['financed'] && $cents['net'] <= $cents['disbursable'];
        if ($valid && ($this->costs['BANCA_INTERESSI'] ?? null) !== null) {
            $valid = $cents['financed'] === $cents['total'] - (int) Decimal::cents($this->costs['BANCA_INTERESSI']);
        }
        $figures = $this->figures;
        $figures['payment'] = Decimal::money(Decimal::cents($input->values['monthlyPayment']));
        $figures['installments'] = (string) $input->values['installments'];

        return new self($figures, $this->costs, $this->commissions, $this->logonState, $this->logonCodes,
            $valid ? 'coherent' : 'invalid_or_incomplete', $this->figures);
    }
}
