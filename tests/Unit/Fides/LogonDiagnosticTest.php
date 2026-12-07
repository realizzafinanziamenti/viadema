<?php

use App\Services\Fides\FidesException;
use App\Services\Fides\LogonDiagnostic;
use App\Services\Fides\ResponseParser;

uses(Tests\TestCase::class);

beforeEach(function () {
    app()->instance('env', 'local');
    config(['fides.local_diagnostics' => true, 'fides.caller' => 'PRIVATEID',
        'fides.user' => 'PRIVATEUSR', 'fides.sender' => '1234567']);
});

it('shows only positively recognized technical descriptions in local CLI', function () {
    expect(LogonDiagnostic::describe('  SENDER   NON ABILITATO.  '))->toMatchArray([
        'description' => 'sender non abilitato.', 'description_class' => 'technical',
        'description_visibility' => 'local_cli',
    ]);
});

it('discards the entire variable fragment of a recognized diagnostic', function ($text) {
    $result = LogonDiagnostic::describe($text);
    expect($result['description'])->toBe('utente [redacted] non abilitato')
        ->and($result['description_class'])->toBe('technical_with_redactions');
})->with(['utente Mario Rossi non abilitato', 'utente a@b.it non abilitato', 'utente token=secret non abilitato']);

it('never releases arbitrary text or sensitive identifiers', function ($text) {
    expect(LogonDiagnostic::describe($text)['description'])->toBe('[redacted]');
})->with([
    'Mario Rossi', 'CF RSSMRA80A01H501U', 'password=secret', 'Bearer abc123',
    'session_id=123', 'IT60X0542811101000000123456', 'https://private.local',
    'utente PRIVATEUSR non abilitato', 'sender 1234567 non valido',
    "utente non valido\nSECRET", "\e[31mutente non valido", '<b>utente non valido</b>',
    'utente non valido SECRET', 'utеnte non valido',
]);

it('does not disclose even a grammar word when it is a configured identifier', function () {
    config(['fides.user' => 'UTENTE']);
    expect(LogonDiagnostic::describe('utente non valido'))->toMatchArray([
        'description' => '[redacted]', 'description_visibility' => 'blocked_identifier',
    ]);
});

it('requires explicit opt-in and local CLI independently of APP_DEBUG', function () {
    config(['app.debug' => true, 'fides.local_diagnostics' => false]);
    expect(LogonDiagnostic::describe('utente non valido')['description'])->toBe('[redacted]');
    config(['fides.local_diagnostics' => true]);
    app()->instance('env', 'production');
    expect(LogonDiagnostic::describe('utente non valido')['description'])->toBe('[redacted]');
    app()->instance('env', 'local');
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), false);
    expect(LogonDiagnostic::describe('utente non valido')['description'])->toBe('[redacted]');
});

it('distinguishes absence, unknown text and a disabled safe description', function () {
    expect(LogonDiagnostic::describe(null)['description_class'])->toBe('absent');
    expect(LogonDiagnostic::describe('MESSAGGIO NON CATALOGATO')['description_visibility'])->toBe('blocked_unclassified');
    config(['fides.local_diagnostics' => false]);
    expect(LogonDiagnostic::describe('utente non valido')['description_visibility'])->toBe('disabled');
});

it('keeps KO and code authoritative while exposing only the sanitized diagnostic', function () {
    $xml = file_get_contents(base_path('tests/Fixtures/Fides/success.xml'));
    $xml = str_replace('<f:MSFOLOGON_STATUS>OK</f:MSFOLOGON_STATUS>', '<f:MSFOLOGON_STATUS>KO</f:MSFOLOGON_STATUS><f:MSFOLOGON_ERRORE>4407</f:MSFOLOGON_ERRORE><f:MSFOLOGON_ERRORE_DES>Sender non abilitato</f:MSFOLOGON_ERRORE_DES>', $xml);
    try {
        app(ResponseParser::class)->parse($xml, 'synthetic');
        $this->fail('KO must reject');
    } catch (FidesException $e) {
        expect($e->kind)->toBe('logon_error')->and($e->diagnostics['logon'])->toMatchArray([
            'status' => 'KO', 'error' => '4407', 'description' => 'sender non abilitato',
        ]);
    }
});
