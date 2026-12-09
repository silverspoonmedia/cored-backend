<?php

namespace App\Http\Middleware;

use App\Providers\ConsumerHubProvider;
use App\Support\ApiResponder;
use App\Support\CoreHub\HubSignature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies a push from the core hub before the receiver behind it runs.
 *
 * The internal surface (`/internal/v1/*`) is not browser traffic: no SPA marker,
 * no JWT cookie, no CSRF nonce — a machine caller holds a shared secret instead.
 * The secret is looked up per consumer key from `core_hub.inbound.consumers`
 * (the kernel's own shape, which {@see ConsumerHubProvider}
 * publishes from this install's single `CORE_HUB_INBOUND_*` pair), so a payload
 * signed for another consumer is worthless here and the signature covers method,
 * path, timestamp and body hash ({@see HubSignature}).
 *
 * One 401 for every cause: a probe cannot tell an unknown key from a replayed
 * one. The kernel ships a class with the same name; this project's `app/` wins
 * the PSR-4 race, so the receiver behind it is always guarded by this copy.
 */
class RequireCoreHubSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secrets = (array) config('core_hub.inbound.consumers', []);
        $consumer = (string) $request->header(HubSignature::CONSUMER_HEADER, '');
        $secret = is_string($secrets[$consumer] ?? null) ? $secrets[$consumer] : '';

        if ($secret === '') {
            return ApiResponder::error(__('api/common.core_hub_signature_invalid'), Response::HTTP_UNAUTHORIZED);
        }

        $valid = HubSignature::verify(
            $secret,
            (int) $request->header(HubSignature::TIMESTAMP_HEADER, '0'),
            $request->getMethod(),
            $request->getPathInfo(),
            (string) $request->getContent(),
            (string) $request->header(HubSignature::HEADER, ''),
        );

        if (! $valid) {
            return ApiResponder::error(__('api/common.core_hub_signature_invalid'), Response::HTTP_UNAUTHORIZED);
        }

        return $next($request);
    }
}
