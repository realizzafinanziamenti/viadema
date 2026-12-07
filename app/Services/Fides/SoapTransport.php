<?php

namespace App\Services\Fides;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;

class SoapTransport
{
    public function __construct(private ?ClientInterface $http = null) {}

    public function send(string $xml): string
    {
        // No Laravel HTTP events, request logging, redirects or automatic retries.
        try {
            $response = ($this->http ?? new Client)->request('POST', config('fides.endpoints.test'), [
                'headers' => ['Content-Type' => 'text/xml; charset=utf-8', 'SOAPAction' => '""'],
                'body' => $xml,
                'timeout' => config('fides.timeout'),
                'connect_timeout' => config('fides.connect_timeout'),
                'allow_redirects' => false,
                'http_errors' => false,
                'verify' => true,
            ]);
            $body = $response->getBody()->read(2097153);
            if ($response->getStatusCode() !== 200 && $response->getStatusCode() !== 500) {
                throw new FidesException('transport');
            }
            if ($response->getStatusCode() === 500 && ! str_contains($body, 'Fault')) {
                throw new FidesException('transport');
            }

            return $body;
        } catch (ConnectException $e) {
            throw new FidesException(($e->getHandlerContext()['errno'] ?? null) === 28 ? 'timeout' : 'transport');
        } catch (GuzzleException) {
            // Do not chain exceptions: they may contain credentials and SOAP bodies.
            throw new FidesException('transport');
        }
    }
}
