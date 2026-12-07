<?php

return [
    // Sending requires explicit local enablement. PROD is reserved only.
    'enabled' => env('FIDES_ENABLED', false),
    'environment' => env('FIDES_ENVIRONMENT', 'test'),
    'endpoints' => [
        'test' => 'https://evotr.cedacri.it/WebServiceMasfe_TEST/ocsService/CQSIMCON',
        'production' => env('FIDES_PRODUCTION_ENDPOINT'),
    ],
    'caller' => env('FIDES_TEST_CALLER'),
    'sender' => env('FIDES_TEST_SENDER'),
    'sender_type' => env('FIDES_TEST_SENDER_TYPE', 'SA'),
    'user' => env('FIDES_TEST_USER'),
    // Explicit opt-in; sanitized descriptions remain restricted to APP_ENV=local + CLI.
    // Does not enable requests or retain original SOAP responses.
    'local_diagnostics' => env('FIDES_LOCAL_DIAGNOSTICS', false),
    'timeout' => 30,
    'connect_timeout' => 10,
    // Example: 1684; updated MASFE CQSIM document: 1726, both version 2.
    'message_length' => env('FIDES_CQSIM_LENGTH', 1726),
    'profile_confirmed' => env('FIDES_TEST_PROFILE_CONFIRMED', false),
    'failure_statuses' => array_values(array_filter(explode(',', env('FIDES_LOGON_FAILURE_STATUSES', '')), fn ($s) => $s !== '')),
    'error_codes' => array_values(array_filter(explode(',', env('FIDES_LOGON_ERROR_CODES', '')), fn ($s) => $s !== '')),
    // Obtain these codes from the LOGON documentation; never infer success.
    'success_statuses' => array_values(array_filter(explode(',', env('FIDES_LOGON_SUCCESS_STATUSES', '')), fn ($s) => $s !== '')),
    'authentication_errors' => array_values(array_filter(explode(',', env('FIDES_LOGON_AUTH_ERRORS', '')), fn ($s) => $s !== '')),
    'no_error_codes' => array_values(array_filter(explode(',', env('FIDES_LOGON_NO_ERROR_CODES', '')), fn ($s) => $s !== '')),
    'schema_path' => resource_path('fides/cqsimcon.xsd'),
    'catalog_path' => env('FIDES_CATALOG_PATH', storage_path('app/private/fides/catalog.csv')),
    // All workers/hosts must share this durable, flock-capable file. Never reset it.
    'sequence_path' => env('FIDES_SEQUENCE_PATH', storage_path('app/private/fides/sequence')),
    // Populate with authorized CCCRETQL codes => labels supplied by Fides.
    'qualifications' => env('FIDES_TEST_USE_EXAMPLE_QUALIFICATION', false)
        ? ['P' => 'P (esempio Fides, ammissibilita non confermata)'] : [],
];
