<?php

use App\Livewire\Admin\Simulator\SimulatorIndex;
use App\Services\Fides\CallSequence;
use App\Services\Fides\CommercialCatalog;
use App\Services\Fides\Decimal;
use App\Services\Fides\FidesClient;
use App\Services\Fides\FidesException;
use App\Services\Fides\RequestBuilder;
use App\Services\Fides\ResponseParser;
use App\Services\Fides\SimulateQuote;
use App\Services\Fides\SimulationInput;
use App\Services\Fides\SoapTransport;
use App\Services\Fides\SoapXml;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(Tests\TestCase::class);

beforeEach(function () {
    config([
        'fides.catalog_path' => base_path('tests/Fixtures/Fides/catalog.csv'),
        'fides.qualifications' => ['P' => 'Synthetic qualification'],
        'fides.enabled' => true, 'fides.profile_confirmed' => true,
        'fides.environment' => 'test', 'fides.caller' => 'MOCK',
        'fides.sender' => '1', 'fides.sender_type' => 'SA', 'fides.user' => 'MOCK',
        'fides.success_statuses' => ['OK'], 'fides.authentication_errors' => ['AUTH'],
        'fides.sequence_path' => tempnam(sys_get_temp_dir(), 'fides-test-'),
    ]);
    $this->xml = file_get_contents(base_path('tests/Fixtures/Fides/success.xml'));
    $this->rows = array_values(app(CommercialCatalog::class)->rows());
    $this->parameters = [
        'combination' => $this->rows[0]['id'], 'employmentCombination' => $this->rows[1]['id'],
        'birthDate' => '1980-01-01', 'employmentDate' => '2010-01-01',
        'effectiveDate' => now()->addMonth()->format('Y-m-d'),
        'sex' => 'M', 'customerType' => 'R', 'qualification' => 'P', 'category' => '',
        'monthlyPayment' => '150,01', 'monthlyIncome' => '2000.99', 'installments' => '120',
    ];
});

afterEach(function () {
    @unlink(config('fides.sequence_path'));
});

it('serializes the financial request and validates it against the selected schema', function () {
    $input = SimulationInput::from($this->parameters, app(CommercialCatalog::class));
    $xml = app(RequestBuilder::class)->build($input, 'TMP202611240000000001');
    expect($xml)->toContain('<ser:MFTCQSIM_IN_IMPORTO_RATA>15001</ser:MFTCQSIM_IN_IMPORTO_RATA>')
        ->toContain('<ser:MFTCQSIM_IN_NETTO_MENSILE>200099</ser:MFTCQSIM_IN_NETTO_MENSILE>')
        ->toContain('<ser:MFTCQSIM_IN_DATA_NASCITA>19800101</ser:MFTCQSIM_IN_DATA_NASCITA>')
        ->toContain('<ser:MSFILOGON_SENDER_TIPO>SA</ser:MSFILOGON_SENDER_TIPO>')
        ->toContain('<ser:MFTCQSIM_MSG_LEN>1726</ser:MFTCQSIM_MSG_LEN>')
        ->toContain('<ser:MFTCQSIM_IN_SIM_EVO>N</ser:MFTCQSIM_IN_SIM_EVO>')
        ->not->toContain('MFTCQALT', 'MFTCQSIM_IN_NETTO_EROGATO');
});

it('converts money without floating point rounding', function ($value, $expected) {
    expect(Decimal::cents($value))->toBe($expected);
})->with([['0.01', '1'], ['150,01', '15001'], ['99999999999.99', '9999999999999'], ['001.2', '120']]);

it('rejects ambiguous or excessive financial precision', function ($value) {
    expect(fn () => Decimal::cents($value))->toThrow(InvalidArgumentException::class);
})->with(['1.001', '1e3', '1.000,00', '-10', '100000000000']);

it('rejects invalid inputs before sending anything', function ($field, $value) {
    $this->parameters[$field] = $value;
    expect(fn () => SimulationInput::from($this->parameters, app(CommercialCatalog::class)))->toThrow(ValidationException::class);
})->with([['birthDate', '1980-02-31'], ['monthlyPayment', '0.00'], ['monthlyIncome', '0'], ['installments', '1000'], ['qualification', 'Z'], ['sex', ''], ['employmentDate', '1970-01-01']]);

it('selects only compatible life and employment policies', function () {
    $catalog = app(CommercialCatalog::class);
    expect($catalog->select($this->rows[0]['id'], $this->rows[1]['id'])['employment_insurance'])->toBe('12');
    expect(fn () => $catalog->select($this->rows[0]['id'], $this->rows[2]['id']))->toThrow(FidesException::class);
    expect(fn () => $catalog->select($this->rows[3]['id'], null))->toThrow(FidesException::class);
    expect(fn () => $catalog->select('tampered', null))->toThrow(FidesException::class);
});

it('parses economic outputs and preserves absent values and explicit zero', function () {
    $result = app(ResponseParser::class)->parse($this->xml, 'key');
    expect($result->figures)->toMatchArray(['financed' => '15000.01', 'net' => '14000.01', 'payment' => '150.01', 'installments' => '120', 'tan' => '7.25', 'taeg' => '8.10', 'teg' => '7.99']);
    expect($result->costs['SPESE'])->toBe('0.00')->and($result->costs['PV_COSTO'])->toBeNull();
    expect($result->commissions[0]['TOT_PRV_BASE'])->toBe('120.01');
});

it('honors the separate sign field', function () {
    $xml = str_replace('</f:MFTCQSIM_DATI_OUTPUT>', '</f:MFTCQSIM_DATI_OUTPUT><f:MFTCQSIM_DATI_OUTPUT_2><f:MFTCQSIM_OUT_DA_EROGARE_S>-</f:MFTCQSIM_OUT_DA_EROGARE_S></f:MFTCQSIM_DATI_OUTPUT_2>', $this->xml);
    expect(app(ResponseParser::class)->parse($xml, 'key')->figures['net'])->toBe('-14000.01');
});

it('rejects unsafe or invalid XML', function ($xml) {
    expect(fn () => SoapXml::load($xml))->toThrow(FidesException::class);
})->with(['<!DOCTYPE a [<!ENTITY x SYSTEM "file:///secret">]><a>&x;</a>', '<broken>', '<!DOCTYPE a SYSTEM "https://example.invalid/evil"><a/>']);

it('classifies SOAP faults without exposing their sensitive text', function () {
    $xml = '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body><s:Fault><faultcode>s:Server</faultcode><faultstring>SECRET</faultstring></s:Fault></s:Body></s:Envelope>';
    try {
        app(ResponseParser::class)->parse($xml, 'key');
        $this->fail('Expected fault');
    } catch (FidesException $e) {
        expect($e->kind)->toBe('fault')->and($e->getMessage())->not->toContain('SECRET');
    }
});

it('distinguishes authentication and unknown logon errors', function () {
    $xml = str_replace('<f:MSFOLOGON_STATUS>OK</f:MSFOLOGON_STATUS>', '<f:MSFOLOGON_STATUS>NO</f:MSFOLOGON_STATUS><f:MSFOLOGON_ERRORE>AUTH</f:MSFOLOGON_ERRORE>', $this->xml);
    try {
        app(ResponseParser::class)->parse($xml, 'key');
        $this->fail('Expected authentication error');
    } catch (FidesException $e) {
        expect($e->kind)->toBe('authentication');
    }
    expect(app(ResponseParser::class)->parse(str_replace('>OK<', '>??<', $this->xml), 'key')->logonState)->toBe('unknown');
});

it('rejects application diagnostics and empty responses', function () {
    $error = '<f:LK_COPY_MFTERR_O><f:MSFERR_OCCURS><f:MSF_ERR_TEXT><f:MSFERR_ERRORI><f:MSFERR_CODICE>TEST</f:MSFERR_CODICE></f:MSFERR_ERRORI></f:MSF_ERR_TEXT></f:MSFERR_OCCURS></f:LK_COPY_MFTERR_O>';
    $xml = str_replace('</f:CQSIMCONReturn>', $error.'</f:CQSIMCONReturn>', $this->xml);
    try {
        app(ResponseParser::class)->parse($xml, 'key');
        $this->fail('Expected application error');
    } catch (FidesException $e) {
        expect($e->kind)->toBe('application');
    }
    expect(fn () => app(ResponseParser::class)->parse('<a/>', 'key'))->toThrow(FidesException::class);
});

it('blocks absent configuration and production', function () {
    config(['fides.caller' => '']);
    expect(fn () => app(FidesClient::class)->assertConfigured())->toThrow(FidesException::class);
    config(['fides.caller' => 'MOCK', 'fides.environment' => 'production']);
    expect(fn () => app(FidesClient::class)->assertConfigured())->toThrow(FidesException::class);
});

it('requires a separately configured LOGON user and an SA sender', function () {
    config(['fides.user' => null]);
    expect(fn () => app(FidesClient::class)->assertConfigured())->toThrow(FidesException::class);
    config(['fides.user' => 'MOCK', 'fides.sender_type' => 'AG']);
    expect(fn () => app(FidesClient::class)->assertConfigured())->toThrow(FidesException::class);
    config(['fides.sender_type' => 'SA']);
    app(FidesClient::class)->assertConfigured();
});

it('persists monotonic identifiers across generator instances and rejects corrupt state', function () {
    $first = (new CallSequence)->next();
    $second = (new CallSequence)->next();
    expect($first)->toMatch('/^TMP\d{18}$/')->and(substr($first, -10))->toBe('0000000001')->and(substr($second, -10))->toBe('0000000002');
    file_put_contents(config('fides.sequence_path'), 'corrupt');
    expect(fn () => (new CallSequence)->next())->toThrow(FidesException::class);
});

it('executes one complete mocked SOAP exchange with safe transport options', function () {
    $history = [];
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], $this->xml)]));
    $stack->push(Middleware::history($history));
    app()->instance(SoapTransport::class, new SoapTransport(new Client(['handler' => $stack])));
    $result = app(SimulateQuote::class)->run($this->parameters);
    expect($result->figures['financed'])->toBe('15000.01')->and($history)->toHaveCount(1);
    expect((string) $history[0]['request']->getUri())->toBe(config('fides.endpoints.test'));
    expect($history[0]['request']->getHeaderLine('SOAPAction'))->toBe('""');
    expect($history[0]['options']['allow_redirects'])->toBeFalse()->and($history[0]['options']['verify'])->toBeTrue();
});

it('classifies a timeout without retrying or retaining the request', function () {
    $failure = new GuzzleHttp\Exception\ConnectException('SECRET', new GuzzleHttp\Psr7\Request('POST', 'https://example.invalid'), null, ['errno' => 28]);
    $mock = new MockHandler([$failure]);
    $transport = new SoapTransport(new Client(['handler' => HandlerStack::create($mock)]));
    try {
        $transport->send('<synthetic/>');
        $this->fail('Expected timeout');
    } catch (FidesException $e) {
        expect($e->kind)->toBe('timeout')->and($e->getPrevious())->toBeNull()->and($mock->count())->toBe(0);
    }
});

it('validates the Livewire form and renders a mocked financial result', function () {
    Gate::define('access simulator', fn (?App\Models\User $user = null) => true);
    $mock = new MockHandler([new Response(200, [], $this->xml)]);
    app()->instance(SoapTransport::class, new SoapTransport(new Client(['handler' => HandlerStack::create($mock)])));
    Livewire::test(SimulatorIndex::class)->call('generate')->assertHasErrors(['form.birthDate', 'form.monthlyPayment', 'form.qualification'])
        ->set('form', $this->parameters)->call('generate')->assertHasNoErrors()
        ->assertSet('result.figures.financed', '15000.01')->assertSee('15000.01')
        ->set('form.monthlyPayment', '160.00')->assertSet('result', null);
    expect($mock->count())->toBe(0);
});

it('checks permissions on the Livewire action itself', function () {
    Gate::define('access simulator', fn (?App\Models\User $user = null) => false);
    Livewire::test(SimulatorIndex::class)->set('form', $this->parameters)->call('generate')->assertForbidden();
});

it('allocates unique progressives to concurrent processes', function () {
    $workers = [];
    for ($i = 0; $i < 8; $i++) {
        $worker = new Symfony\Component\Process\Process([PHP_BINARY, base_path('tests/Fixtures/Fides/sequence-worker.php'), config('fides.sequence_path')], base_path(), ['APP_ENV' => 'testing']);
        $worker->start();
        $workers[] = $worker;
    }
    $keys = [];
    foreach ($workers as $worker) {
        expect($worker->wait())->toBe(0);
        $keys[] = $worker->getOutput();
    }
    expect(array_unique($keys))->toHaveCount(8);
    sort($keys);
    expect(substr($keys[0], -10))->toBe('0000000001')->and(substr($keys[7], -10))->toBe('0000000008');
});

it('rejects redirects and HTTP errors without following another endpoint', function ($status) {
    $mock = new MockHandler([new Response($status, ['Location' => 'https://example.invalid'], 'untrusted')]);
    $transport = new SoapTransport(new Client(['handler' => HandlerStack::create($mock)]));
    expect(fn () => $transport->send('<synthetic/>'))->toThrow(FidesException::class);
    expect($mock->count())->toBe(0);
})->with([302, 401, 403, 500, 503]);

it('rejects schema violations and cross-request correlation', function () {
    $xml = str_replace('>7.25<', '>7.255<', $this->xml);
    expect(fn () => app(ResponseParser::class)->parse($xml, 'key'))->toThrow(FidesException::class);
    $xml = str_replace('<f:MSFLOGON_REC>', '<f:MSFLOGON_REC><f:MSFLOGON_HEADER><f:MSFLOGON_TMP_KEY>wrong</f:MSFLOGON_TMP_KEY></f:MSFLOGON_HEADER>', $this->xml);
    expect(fn () => app(ResponseParser::class)->parse($xml, 'key'))->toThrow(FidesException::class);
});

it('shows safe configuration errors in Livewire and resets dependent catalog choices', function () {
    Gate::define('access simulator', fn (?App\Models\User $user = null) => true);
    config(['fides.enabled' => false, 'fides.schema_path' => '', 'fides.catalog_path' => '']);
    Livewire::test(SimulatorIndex::class)->set('form', $this->parameters)->call('generate')
        ->assertSet('result', null)->assertSee('Simulatore Fides TEST non configurato')->assertDontSee('Catalogo Fides non disponibile')
        ->set('product', 'BB')->assertSet('form.combination', '')->assertSet('form.employmentCombination', '');
});

it('reports a missing contract schema before transmission', function () {
    config(['fides.schema_path' => '']);
    $transport = Mockery::mock(SoapTransport::class);
    $transport->shouldNotReceive('send');
    app()->instance(SoapTransport::class, $transport);
    expect(fn () => app(SimulateQuote::class)->run($this->parameters))
        ->toThrow(FidesException::class, 'Schema contrattuale Fides mancante o illeggibile.');
});

it('handles missing catalogs without exposing server paths', function () {
    config(['fides.catalog_path' => '/not-a-real-server-path/catalog.csv']);
    Livewire::test(SimulatorIndex::class)->assertSee('Catalogo Fides non disponibile')->assertDontSee('not-a-real-server-path');
});

it('does not infer success from an undocumented LOGON error code', function () {
    config(['fides.no_error_codes' => []]);
    $xml = str_replace('</f:MSFOLOGON_STATUS>', '</f:MSFOLOGON_STATUS><f:MSFOLOGON_ERRORE>0000</f:MSFOLOGON_ERRORE>', $this->xml);
    expect(app(ResponseParser::class)->parse($xml, 'key')->logonState)->toBe('unknown');
    config(['fides.no_error_codes' => ['0000']]);
    expect(app(ResponseParser::class)->parse($xml, 'key')->figures['financed'])->toBe('15000.01');
});

it('allows a configured test request without claiming provider confirmation', function () {
    config(['fides.profile_confirmed' => false, 'fides.success_statuses' => []]);
    app(FidesClient::class)->assertConfigured();
    expect(app(ResponseParser::class)->parse($this->xml, 'key')->logonState)->toBe('unknown');
    config(['fides.message_length' => 1684]);
    expect(fn () => app(FidesClient::class)->assertConfigured())->toThrow(FidesException::class);
});

it('keeps caller and user independent while allowing the same identifier', function () {
    $input = SimulationInput::from($this->parameters, app(CommercialCatalog::class));
    config(['fides.caller' => 'MOCKCALLER', 'fides.user' => 'MOCKUSER']);
    $xml = app(RequestBuilder::class)->build($input, 'TMP202611240000000001');
    expect($xml)->toContain('<ser:MSFLOGON_ID_CHIAMANTE>MOCKCALLER</ser:MSFLOGON_ID_CHIAMANTE>')
        ->toContain('<ser:MSFILOGON_UTENTE>MOCKUSER</ser:MSFILOGON_UTENTE>');
    config(['fides.user' => 'MOCKCALLER']);
    expect(app(RequestBuilder::class)->build($input, 'TMP202611240000000002'))
        ->toContain('<ser:MSFILOGON_UTENTE>MOCKCALLER</ser:MSFILOGON_UTENTE>');
});

it('interprets an unknown status without requiring financial outputs or guessing success', function () {
    $xml = preg_replace('/<f:LK_COPY_MFTCQSIM_B>.*?<\/f:LK_COPY_MFTCQSIM_B>/s', '', $this->xml);
    config(['fides.success_statuses' => []]);
    $result = app(ResponseParser::class)->parse($xml, 'key');
    expect($result->logonState)->toBe('unknown')->and($result->figures['net'])->toBeNull();
    Gate::define('access simulator', fn (?App\Models\User $user = null) => true);
    app()->instance(SoapTransport::class, new SoapTransport(new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $xml)]))])));
    Livewire::test(SimulatorIndex::class)->set('form', $this->parameters)->call('generate')
        ->assertSet('result.logon_state', 'unknown')->assertSee('simulazione non confermata');
});

it('recognizes only configured failure statuses as confirmed LOGON errors', function () {
    config(['fides.failure_statuses' => ['NO']]);
    try {
        app(ResponseParser::class)->parse(str_replace('>OK<', '>NO<', $this->xml), 'key');
        $this->fail('Expected confirmed LOGON error');
    } catch (FidesException $e) {
        expect($e->kind)->toBe('logon_error');
    }
});

it('retains KO diagnostics without requiring an error dictionary or exposing free text', function () {
    config(['fides.failure_statuses' => []]);
    $xml = str_replace('<f:MSFOLOGON_STATUS>OK</f:MSFOLOGON_STATUS>', '<f:MSFOLOGON_STATUS>KO</f:MSFOLOGON_STATUS><f:MSFOLOGON_ERRORE>4407</f:MSFOLOGON_ERRORE><f:MSFOLOGON_ERRORE_DES>SECRET PERSON</f:MSFOLOGON_ERRORE_DES>', $this->xml);
    try {
        app(ResponseParser::class)->parse($xml, 'key');
        $this->fail('KO must reject');
    } catch (FidesException $e) {
        expect($e->kind)->toBe('logon_error')->and($e->diagnostics['logon'])->toMatchArray([
            'status' => 'KO', 'error' => '4407', 'description_present' => true, 'description' => '[redacted]',
        ]);
    }
});

it('evaluates standard outputs independently of zero or missing output payment and term', function () {
    $input = SimulationInput::from($this->parameters, app(CommercialCatalog::class));
    $result = app(ResponseParser::class)->parse($this->xml, 'key');
    $figures = array_replace($result->figures, ['total' => '18001.20', 'disbursable' => '14000.01', 'payment' => '0.00', 'installments' => null]);
    $standard = (new App\Services\Fides\SimulationResult($figures, [], [], 'confirmed_success'))->standard($input);
    expect($standard->financialState)->toBe('coherent')->and($standard->figures['payment'])->toBe('150.01')
        ->and($standard->figures['installments'])->toBe('120')->and($standard->rawFigures['payment'])->toBe('0.00');
    foreach ([['total' => '0.00'], ['financed' => null], ['disbursable' => '-1.00'], ['total' => '18000.00']] as $invalid) {
        expect((new App\Services\Fides\SimulationResult(array_replace($figures, $invalid), [], []))->standard($input)->financialState)->toBe('invalid_or_incomplete');
    }
});

it('omits optional administration and employment fields while explicitly selecting standard mode', function () {
    unset($this->parameters['customerType'], $this->parameters['employmentDate'], $this->parameters['employmentCombination']);
    $input = SimulationInput::from($this->parameters, app(CommercialCatalog::class));
    $xml = app(RequestBuilder::class)->build($input, 'key');
    expect($xml)->toContain('<ser:MFTCQSIM_IN_MODALITA_CALCOLO> </ser:MFTCQSIM_IN_MODALITA_CALCOLO>')
        ->not->toContain('MFTCQSIM_IN_TIPO_AMMI', 'MFTCQSIM_IN_DATA_ASSUNZIONE', 'MFTCQSIM_IN_ASSICURAZIONE_2', 'MFTCQSIM_IN_CATEGORIA_ATC', 'MFTCQSIM_IN_NETTO_EROGATO');
});

it('preflights offline and refuses sending when disabled', function () {
    config(['fides.enabled' => false]);
    $transport = Mockery::mock(SoapTransport::class);
    $transport->shouldNotReceive('send');
    app()->instance(SoapTransport::class, $transport);
    $this->artisan('fides:preflight', ['--life' => $this->rows[0]['id']])->assertSuccessful();
    $this->artisan('fides:preflight', ['--life' => $this->rows[0]['id'], '--send' => true])->assertFailed();
});

it('sends at most once through the controlled test command', function () {
    $transport = Mockery::mock(SoapTransport::class);
    // Unknown status is deliberately not treated as successful simulation.
    $transport->shouldReceive('send')->once()->andReturn($this->xml);
    app()->instance(SoapTransport::class, $transport);
    config(['fides.success_statuses' => []]);
    try {
        $this->artisan('fides:preflight', ['--life' => $this->rows[0]['id'], '--send' => true])->assertFailed();
        $this->artisan('fides:preflight', ['--life' => $this->rows[0]['id'], '--send' => true])->assertFailed();
    } finally {
        @unlink(config('fides.sequence_path').'.first-test-attempt');
    }
});
