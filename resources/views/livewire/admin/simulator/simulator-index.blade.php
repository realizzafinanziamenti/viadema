<div>
    <x-page-title label="Simulatore" class="mt-1" />

    <x-card class="max-w-3xl mx-auto">
        <x-card-header class="mb-3" label="Simulazione cessione del quinto" />

        <p class="text-sm mb-3">Ambiente TEST Fides. Utilizzare esclusivamente dati sintetici autorizzati.</p>
        @if (! config('fides.profile_confirmed'))
            <p class="text-sm mb-3">Profilo TEST basato su ipotesi documentate, ancora da confermare con Fides.</p>
        @endif
        @if ($catalogError)
            <p role="alert" class="text-red-600">{{ $catalogError }}</p>
        @endif
        @if (! config('fides.enabled') || ! config('fides.qualifications'))
            <p role="status" class="text-sm mb-3">Invio TEST in attesa della configurazione tecnica e dei codici autorizzati Fides.</p>
        @endif
        @if ($serviceError)
            <p role="alert" class="text-red-600">{{ $serviceError }}</p>
        @endif

        <form wire:submit="generate" class="w-xl mx-auto mt-10 mb-5">

            <div class="grid grid-cols-2 gap-6">
                {{-- Product Type --}}
                <div class="flex flex-col gap-1.5">
                    <flux:label>Prodotto</flux:label>
                    <div class="flex flex-col gap-0.5">
                        <flux:select size="sm" wire:model.live="product" placeholder="Seleziona prodotto">
                            @foreach ($products as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </flux:select>
                        <flux:error name="product" />
                    </div>
                </div>

                {{-- First Installment Date --}}
                <div class="flex flex-col gap-1.5">
                    <flux:label>Data decorrenza</flux:label>
                    <div class="flex flex-col gap-0.5">
                        <flux:input type="date" size="sm" wire:model="form.effectiveDate" />
                        <flux:error name="form.effectiveDate" />
                    </div>
                </div>

                {{-- Product Subtype --}}
                <div class="flex flex-col gap-1.5">
                    <flux:label>Tabella finanziaria</flux:label>
                    <div class="flex flex-col gap-0.5">
                        <flux:select size="sm" wire:model.live="financialTable" placeholder="Seleziona tabella finanziaria">
                            @foreach ($tables as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </flux:select>
                        <flux:error name="financialTable" />
                    </div>
                </div>

                {{-- Customer Type --}}
                <div class="flex flex-col gap-1.5">
                    <flux:label>Tipologia cliente</flux:label>
                    <div class="flex flex-col gap-0.5">
                        <flux:select size="sm" wire:model.live="form.customerType" placeholder="Seleziona tipologia cliente">
                            <option value="P">Pubblica</option><option value="R">Privata</option><option value="M">Ministeriale</option><option value="A">Altro</option>
                        </flux:select>
                        <flux:error name="form.customerType" />
                    </div>
                </div>

                {{-- Category --}}
                <div class="flex flex-col gap-1.5">
                    <flux:label>Categoria ATC</flux:label>
                    <div class="flex flex-col gap-0.5">
                        <flux:input size="sm" wire:model="form.category" maxlength="2" placeholder="Codice ATC, se previsto" />
                        <flux:error name="form.category" />
                    </div>
                </div>

                {{-- Insurance --}}
                <div class="flex flex-col gap-1.5">
                    <flux:label>Assicurazione vita</flux:label>
                    <div class="flex flex-col gap-0.5">
                        <flux:select size="sm" wire:model.live="form.combination" placeholder="Seleziona assicurazione">
                            @foreach ($lifePolicies as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </flux:select>
                        <flux:error name="form.combination" />
                    </div>
                </div>

                {{-- Date of Employement --}}
                <div class="flex flex-col gap-1.5">
                    <flux:label>Data assunzione</flux:label>
                    <div class="flex flex-col gap-0.5">
                        <flux:input type="date" size="sm" wire:model="form.employmentDate" />
                        <flux:error name="form.employmentDate" />
                    </div>
                </div>

                {{-- Birth Date --}}
                <div class="flex flex-col gap-1.5">
                    <flux:label>Data di nascita</flux:label>
                    <div class="flex flex-col gap-0.5">
                        <flux:input type="date" size="sm" wire:model="form.birthDate" />
                        <flux:error name="form.birthDate" />
                    </div>
                </div>

                {{-- Rate Amount --}}
                <div class="flex flex-col gap-1.5">
                    <flux:label>Rata mensile</flux:label>
                    <div class="flex flex-col gap-0.5">
                        <x-forms.input-with-symbol type="number" min="0.00" max="99999999999.99" step=".01"
                            size="sm" symbol="€" wire:model="form.monthlyPayment" />
                        <flux:error name="form.monthlyPayment" />
                    </div>
                </div>

                {{-- Installment --}}
                <div class="flex flex-col gap-1.5">
                    <flux:label>Rate</flux:label>
                    <div class="flex flex-col gap-0.5">
                        <flux:input type="number" size="sm" wire:model="form.installments" min="1" max="999" step="1" />
                        <flux:error name="form.installments" />
                    </div>
                </div>

                <div class="flex flex-col gap-1.5">
                    <flux:label>Sesso</flux:label>
                    <flux:select size="sm" wire:model="form.sex" placeholder="Seleziona sesso">
                        <option value="M">Maschile</option><option value="F">Femminile</option>
                    </flux:select>
                    <flux:error name="form.sex" />
                </div>
                <div class="flex flex-col gap-1.5">
                    <flux:label>Netto mensile</flux:label>
                    <x-forms.input-with-symbol type="number" min="0.01" max="99999999999.99" step=".01" size="sm" symbol="€" wire:model="form.monthlyIncome" />
                    <flux:error name="form.monthlyIncome" />
                </div>
                <div class="flex flex-col gap-1.5">
                    <flux:label>Qualifica</flux:label>
                    <flux:select size="sm" wire:model="form.qualification" placeholder="Seleziona qualifica">
                        @foreach (config('fides.qualifications', []) as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </flux:select>
                    <flux:error name="form.qualification" />
                </div>
                <div class="flex flex-col gap-1.5">
                    <flux:label>Assicurazione impiego (se prevista)</flux:label>
                    <flux:select size="sm" wire:model="form.employmentCombination">
                        <option value="">Non indicata</option>
                        @foreach ($employmentPolicies as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </flux:select>
                    <flux:error name="form.employmentCombination" />
                </div>
            </div>

            {{-- Buttons --}}
            <div class="flex items-center justify-end gap-x-3 mt-18">
                <flux:button variant="primary" type="submit" size="sm" wire:loading.attr="disabled" wire:target="generate"
                    class="px-10 bg-azure-custom border-azure-custom hover:bg-azure-custom-hover hover:border-azure-custom-hover">
                    <span wire:loading.remove wire:target="generate">Genera preventivo</span>
                    <span wire:loading wire:target="generate" role="status">Simulazione in corso…</span>
                </flux:button>
            </div>

        </form>
        @if ($result)
            <section aria-label="Risultati simulazione" aria-live="polite" class="mt-6" wire:dirty.remove>
                <x-card-header label="Risultati Fides TEST" />
                @if (($result['logon_state'] ?? 'unknown') !== 'confirmed_success')
                    <p role="alert">Esito LOGON sconosciuto: simulazione non confermata. I valori restituiti sono da verificare.</p>
                @endif
                @if (($result['financial_state'] ?? 'not_evaluated') !== 'coherent')
                    <p role="alert">Output finanziari standard assenti o incoerenti: simulazione non confermata.</p>
                @endif
                <dl class="grid grid-cols-2 gap-3 mt-3">
                    @foreach (['financed' => 'Importo finanziato (€)', 'net' => 'Netto erogabile (€)', 'payment' => 'Rata mensile (€)', 'installments' => 'Numero rate', 'tan' => 'TAN (%)', 'taeg' => 'TAEG (%)', 'teg' => 'TEG (%)'] as $key => $label)
                        <dt>{{ $label }}</dt><dd>{{ $result['figures'][$key] ?? 'Non disponibile' }}</dd>
                    @endforeach
                </dl>
                <details class="mt-4">
                    <summary>Costi restituiti (€)</summary>
                    <dl class="grid grid-cols-2 gap-3 mt-3">
                        @foreach (['BANCA_INTERESSI' => 'Interessi banca', 'COSTO_FINANZIARIA' => 'Costo finanziaria', 'BANCA_COMMISSIONI' => 'Commissioni banca', 'COSTO_BANCA' => 'Costo banca', 'BANCA_IMPOSTE' => 'Imposte', 'PV_COSTO' => 'Polizza vita', 'PI_COSTO' => 'Polizza impiego', 'SPESE' => 'Spese', 'COMMISSIONI_FISSE' => 'Commissioni fisse', 'COMM_PER_RATA' => 'Commissioni per rata', 'COMM_PER_DURATA' => 'Commissioni per durata', 'SPESE_FISSE' => 'Spese fisse', 'SPESE_PER_DURATA' => 'Spese per durata'] as $key => $label)
                            <dt>{{ $label }}</dt><dd>{{ $result['costs'][$key] ?? 'Non disponibile' }}</dd>
                        @endforeach
                    </dl>
                </details>
                <details class="mt-4">
                    <summary>Provvigioni restituite (€)</summary>
                    @forelse ($result['commissions'] as $commission)
                        <p class="mt-2">{{ $commission['source'] === 'FPPVA' ? 'Provvigioni aggiuntive' : 'Provvigioni' }} — catena {{ $loop->iteration }}</p>
                        <dl class="grid grid-cols-2 gap-3">
                            @foreach (['TOT_PRV_BASE' => 'Base', 'TOT_PRV_MATURAZ' => 'Maturazione', 'TOT_PRV_SERVIZI' => 'Servizi', 'TOT_PREMI' => 'Premi'] as $key => $label)
                                <dt>{{ $label }}</dt><dd>{{ $commission[$key] ?? 'Non disponibile' }}</dd>
                            @endforeach
                        </dl>
                    @empty
                        <p>Non disponibili</p>
                    @endforelse
                </details>
            </section>
        @endif
    </x-card>
</div>
