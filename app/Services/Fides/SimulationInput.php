<?php

namespace App\Services\Fides;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final readonly class SimulationInput
{
    private function __construct(public array $values, public array $combination) {}

    public static function from(array $values, CommercialCatalog $catalog): self
    {
        $values = Validator::make($values, [
            'combination' => ['required', 'string', 'size:64'],
            'employmentCombination' => ['nullable', 'string', 'size:64'],
            'birthDate' => ['required', 'date_format:Y-m-d', 'before:today'],
            'employmentDate' => ['nullable', 'date_format:Y-m-d', 'after:birthDate', 'before_or_equal:today'],
            'effectiveDate' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'sex' => ['required', Rule::in(['M', 'F'])],
            'customerType' => ['nullable', Rule::in(['P', 'R', 'M', 'A'])],
            'qualification' => ['required', 'string', 'size:1', Rule::in(array_keys(config('fides.qualifications', [])))],
            'category' => ['nullable', 'string', 'regex:/^[A-Z0-9]{1,2}$/D'],
            'monthlyPayment' => ['required', 'string', 'regex:/^\d{1,11}(?:[.,]\d{1,2})?$/D', function ($attribute, $value, $fail) {
                if (preg_match('/^0+(?:[.,]0{1,2})?$/D', $value)) {
                    $fail('La rata deve essere maggiore di zero.');
                }
            }],
            'monthlyIncome' => ['required', 'string', 'regex:/^\d{1,11}(?:[.,]\d{1,2})?$/D', function ($attribute, $value, $fail) {
                if (preg_match('/^0+(?:[.,]0{1,2})?$/D', $value)) {
                    $fail('Il netto mensile deve essere maggiore di zero.');
                }
            }],
            'installments' => ['required', 'integer', 'between:1,999'],
        ])->validate();

        return new self($values, $catalog->select($values['combination'], $values['employmentCombination'] ?? null));
    }
}
