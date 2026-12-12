@php($summaryAttachments = isset($practice) ? $practice->attachments : ($existingAttachments ?? collect()))
{{-- Customer Details --}}
@include('partials.practice.customer-preview-fields')

{{-- Attachments --}}
@if (!empty($practiceForm->attachments) || $summaryAttachments->isNotEmpty())
    <div class="mt-6 flex flex-col gap-1.5">
        <flux:label>Allegati</flux:label>

        {{-- Old Attachements for Uploaded Practice --}}
        @if ($summaryAttachments->isNotEmpty())
            @foreach ($summaryAttachments as $attachment)
                <x-display-input value="{{ $attachment->file_name }}" />
            @endforeach
        @endif

        {{-- New Attachments --}}
        @foreach ($practiceForm->attachments as $attachment)
            <x-display-input value="{{ $attachment->getClientOriginalName() }}" />
        @endforeach
    </div>
@endif

{{-- Practice Details --}}
<div class="grid grid-cols-2 gap-6 mt-6">
    @if (isset($practice))
        <div>
            <flux:label>Stato pratica</flux:label>
            <x-display-input :value="\App\Enums\PracticeStatus::tryFrom($practiceForm->practiceStatus)?->getLabelText()" />
        </div>
        @if ($practiceForm->practiceStatus === \App\Enums\PracticeStatus::DISBURSED->value)
            <div>
                <flux:label>Data di liquidazione</flux:label>
                <x-display-input :value="$practiceForm->disbursementDate ? \Carbon\Carbon::parse($practiceForm->disbursementDate)->format('d/m/Y') : null" />
            </div>
        @endif
    @endif
    <div><flux:label>ATC</flux:label><x-display-input :value="$practiceForm->atc" /></div>
    <div><flux:label>Tipo ATC</flux:label><x-display-input :value="$practiceForm->atcType" /></div>
    <div>
        <flux:label>Data di assunzione</flux:label>
        <x-display-input :value="$practiceForm->employmentStartDate ? \Carbon\Carbon::parse($practiceForm->employmentStartDate)->format('d/m/Y') : null" />
    </div>
    {{-- Product Type --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Prodotto</flux:label>
        <x-display-input :value="$productTypes[$practiceForm->productTypeId] ?? null" />
    </div>
    {{-- Product Subtype --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Tipo prodotto</flux:label>
        <x-display-input :value="$productSubtypes[$practiceForm->productSubtypeId] ?? null" />
    </div>
    {{-- Team Member --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Assegna a</flux:label>
        <x-display-input :value="$teamMembers[$practiceForm->userId] ?? null" />
    </div>
    {{-- Started At Date --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Data di inizio</flux:label>
        <x-display-input
            :value="$practiceForm->firstInstallmentDate ? \Carbon\Carbon::parse($practiceForm->firstInstallmentDate)->format('d/m/Y') : null" />
    </div>
    {{-- Paid At Date --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Data di fine</flux:label>
        <x-display-input
            :value="$practiceForm->lastInstallmentDate ? \Carbon\Carbon::parse($practiceForm->lastInstallmentDate)->format('d/m/Y') : null" />
    </div>
    {{-- Amount Disbursed --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Importo</flux:label>
        <x-display-input value="{{ $practiceForm->amountDisbursed }}" />
    </div>
    {{-- Installment --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Rate</flux:label>
        <x-display-input :value="$installments[$practiceForm->installmentId] ?? null" />
    </div>
    {{-- Rate Amount --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Rata mensile</flux:label>
        <x-display-input value="{{ $practiceForm->rateAmount }}" />
    </div>
    {{-- Taeg --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Taeg fisso</flux:label>
        <x-display-input value="{{ $practiceForm->taeg }}" />
    </div>
    {{-- Tan --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Tan fisso</flux:label>
        <x-display-input value="{{ $practiceForm->tan }}" />
    </div>
    {{-- Total Amount --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Totale dovuto</flux:label>
        <x-display-input value="{{ $practiceForm->totalAmount }}" />
    </div>
    {{-- Renewability Percentage --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Percentuale rinnovabilità </flux:label>
        <x-display-input value="{{ $practiceForm->renewabilityPercentage }}" />
    </div>
    {{-- Percentage Alert --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Percentuale alert </flux:label>
        <x-display-input value="{{ $practiceForm->percentageAlert }}" />
    </div>
    {{-- Renewed --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Data rinnovabilità</flux:label>
        <x-display-input :value="$practiceForm->renewabilityDate ? \Carbon\Carbon::parse($practiceForm->renewabilityDate)->format('d/m/Y') : null" />
    </div>
    {{-- Customer Type --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Tipologia cliente</flux:label>
        <x-display-input :value="$customerTypes[$practiceForm->customerTypeId] ?? null" />
    </div>
    {{-- Insurance --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Assicurazione</flux:label>
        <x-display-input :value="$insurances[$practiceForm->insuranceId] ?? null" />
    </div>
    {{-- Financial Table --}}
    <div class="flex flex-col gap-1.5">
        <flux:label>Tabella provvigionale</flux:label>
        <x-display-input :value="$financialTables[$practiceForm->financialTableId] ?? null" />
    </div>
    {{-- Notes --}}
    <div><flux:label>Canale di acquisizione</flux:label><x-display-input :value="$leadSources[$practiceForm->acquisitionChannel] ?? null" /></div>
    <div><flux:label>Produzione</flux:label><x-display-input :value="$productionTypes[$practiceForm->productionType] ?? null" /></div>
    <div><flux:label>Rinnovo</flux:label><x-display-input :value="$practiceForm->isRenewal ? 'Sì' : 'No'" /></div>
    <div><flux:label>Ente erogante</flux:label><x-display-input :value="$practiceForm->disbursingInstitution" /></div>
    <div><flux:label>Istituto finanziario</flux:label><x-display-input :value="$practiceForm->financialInstitution" /></div>
    <div><flux:label>Finanziaria estinta</flux:label><x-display-input :value="$practiceForm->previousFinance" /></div>
    <div><flux:label>Teg fisso</flux:label><x-display-input :value="$practiceForm->teg" /></div>
    <div class="flex flex-col gap-1.5 col-span-2">
        <flux:label>Note</flux:label>
        <x-display-textarea value="{{ $practiceForm->notes }}" />
    </div>
</div>
