<?php

namespace App\Livewire\Admin\Simulator;

use App\Services\Fides\CommercialCatalog;
use App\Services\Fides\FidesException;
use App\Services\Fides\SimulateQuote;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

class SimulatorIndex extends Component
{
    public string $product = '';

    public string $financialTable = '';

    public array $form = [
        'combination' => '', 'employmentCombination' => '', 'effectiveDate' => '',
        'customerType' => '', 'category' => '', 'employmentDate' => '', 'birthDate' => '',
        'monthlyPayment' => '', 'monthlyIncome' => '', 'installments' => '',
        'sex' => '', 'qualification' => '',
    ];

    #[Locked]
    public ?array $result = null;

    #[Locked]
    public ?string $serviceError = null;

    public function updated(string $property): void
    {
        $this->result = null;
        $this->serviceError = null;
        $this->resetValidation();
        if ($property === 'product') {
            $this->financialTable = '';
        }
        if (in_array($property, ['product', 'financialTable'], true)) {
            $this->form['combination'] = '';
        }
        if (in_array($property, ['product', 'financialTable', 'form.combination'], true)) {
            $this->form['employmentCombination'] = '';
        }
    }

    public function generate(SimulateQuote $service): void
    {
        Gate::authorize('access simulator');
        $this->result = null;
        $this->serviceError = null;
        $this->resetValidation();
        try {
            $this->result = $service->run($this->form)->toArray();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ($messages as $message) {
                    $this->addError('form.'.$field, $message);
                }
            }
        } catch (FidesException $e) {
            $this->serviceError = $e->getMessage();
        }
    }

    #[Layout('components.layouts.app')]
    public function render()
    {
        $catalogError = null;
        try {
            $rows = config('fides.enabled') ? app(CommercialCatalog::class)->rows() : [];
        } catch (FidesException $e) {
            $rows = [];
            $catalogError = $e->getMessage();
        }
        $products = [];
        $tables = [];
        $lifePolicies = [];
        $employmentPolicies = [];
        $selection = $this->form['combination'] ?? null;
        $selected = is_string($selection) ? ($rows[$selection] ?? null) : null;
        foreach ($rows as $id => $row) {
            if ($row['policy'] === 'V') {
                $products[$row['product']] = $row['product'].' — '.explode(' / ', $row['label'])[0];
                if ($row['product'] === $this->product) {
                    $tables[$row['table']] = $row['table'];
                    if ($row['table'] === $this->financialTable) {
                        $lifePolicies[$id] = $row['label'];
                    }
                }
            }
            if ($selected && $row['policy'] === 'I' && $row['bank'] === $selected['bank'] && $row['product'] === $selected['product'] && $row['table'] === $selected['table']) {
                $employmentPolicies[$id] = $row['label'];
            }
        }

        return view('livewire.admin.simulator.simulator-index', compact('catalogError', 'products', 'tables', 'lifePolicies', 'employmentPolicies'));
    }
}
