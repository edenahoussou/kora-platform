<?php

namespace Tests\Support;

use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;

/**
 * Deterministic Stripe HTTP transport for tests.
 *
 * The official SDK is exercised for real (parameter encoding, response
 * decoding, error mapping); only the network hop is replaced.
 */
final class FakeStripeHttpClient implements ClientInterface
{
    /** @var list<array{method: string, url: string, params: array<string, mixed>}> */
    public array $requests = [];

    /** @var list<array{0: string, 1: int, 2: array<int, string>}> */
    private array $responses = [];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function queueJson(array $payload, int $status = 200): self
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->responses[] = [$body, $status, ['Request-Id: req_test', 'Content-Type: application/json']];

        return $this;
    }

    public function queueRaw(string $body, int $status = 200): self
    {
        $this->responses[] = [$body, $status, ['Content-Type: application/json']];

        return $this;
    }

    /**
     * @param  'delete'|'get'|'post'  $method
     * @param  array<int, string>  $headers
     * @param  array<string, mixed>  $params
     * @return array{0: string, 1: int, 2: array<int, string>}
     */
    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $this->requests[] = ['method' => $method, 'url' => $absUrl, 'params' => $params];

        if ($this->responses === []) {
            throw new ApiConnectionException('No Stripe response queued for '.$method.' '.$absUrl);
        }

        return array_shift($this->responses);
    }
}
