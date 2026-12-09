<?php

namespace App\Support\CoreHub;

use App\Support\CoreHub\Contracts\CoreHubClient;
use App\Support\CoreHub\Exceptions\HubUnreachable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * HTTP implementation of the kernel's read seam, consumer side.
 *
 * The hub answers on its machine surface with the same `{status, message, data}`
 * envelope every API uses, so this class validates the envelope rather than a
 * bare payload: a proxy error page or a 500 is a `HubUnreachable`, never a
 * silently empty snapshot. A 404 is "the hub has never heard of it" and answers
 * `null` — absence is data here.
 *
 * Every call is signed with the consumer's own secret (`HubSignature`), and the
 * signature covers the URL path with the query string kept out of it, so a proxy
 * that reorders parameters cannot break the check.
 */
final class HttpHubClient implements CoreHubClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $consumer,
        private readonly string $secret,
        private readonly string $product,
    ) {}

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->consumer !== '';
    }

    public function identity(IdentityRef $ref): ?IdentitySnapshot
    {
        if (! $ref->isValid()) {
            return null;
        }

        $data = $this->read('internal/v1/identity/'.$ref->externalId, [
            'product' => $ref->product,
        ]);

        return $data === null ? null : IdentitySnapshot::fromArray($data);
    }

    public function entitlement(IdentityRef $ref): Entitlement
    {
        if (! $ref->isValid()) {
            return Entitlement::none('', '');
        }

        $data = $this->read('internal/v1/entitlement', [
            'external_id' => $ref->externalId,
            'product' => $ref->product,
        ]);

        return $data === null
            ? Entitlement::none($ref->externalId, $ref->product)
            : Entitlement::fromArray($data);
    }

    public function gatewayCredentials(IdentityRef $ref): ?array
    {
        $data = $this->read('internal/v1/gateway/credentials', [
            'external_id' => $ref->externalId,
            'product' => $ref->product,
        ]);

        return is_array($data) ? $data : null;
    }

    /**
     * Product this consumer consumes when a caller does not name one.
     */
    public function product(): string
    {
        return $this->product;
    }

    /**
     * @param  array<string, string>  $query
     * @return array<string, mixed>|null
     */
    private function read(string $path, array $query): ?array
    {
        $url = rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
        $ts = time();
        $signedPath = '/'.ltrim($path, '/');

        try {
            $response = Http::timeout((int) config('core_hub.hub.timeout', 5))
                ->connectTimeout((int) config('core_hub.hub.connect_timeout', 2))
                ->withHeaders([
                    'Accept' => 'application/json',
                    HubSignature::CONSUMER_HEADER => $this->consumer,
                    HubSignature::TIMESTAMP_HEADER => (string) $ts,
                    HubSignature::HEADER => HubSignature::sign($this->secret, $ts, 'GET', $signedPath, ''),
                ])
                ->withQueryParameters($query)
                ->get($url);
        } catch (ConnectionException $e) {
            throw HubUnreachable::timeout($e);
        }

        return $this->envelope($response);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function envelope(Response $response): ?array
    {
        if ($response->status() === 404) {
            return null;
        }

        if (! $response->successful()) {
            throw HubUnreachable::http($response->status());
        }

        $json = $response->json();

        if (! is_array($json) || ($json['status'] ?? null) !== 'success') {
            throw HubUnreachable::malformed();
        }

        $data = $json['data'] ?? null;

        return is_array($data) ? $data : null;
    }
}
