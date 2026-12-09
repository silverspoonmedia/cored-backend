<?php

use App\Support\ApiResponder;
use App\Support\CoreHub\Contracts\CoreHubClient;
use App\Support\CoreHub\CoreHubRegistry;
use App\Support\CoreHub\Exceptions\HubUnreachable;
use App\Support\CoreHub\IdentityLocalRepository;
use App\Support\CoreHub\IdentityRef;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/*
|--------------------------------------------------------------------------
| Client-specific versioned API v1 endpoints
|--------------------------------------------------------------------------
|
| The core surface is already mounted by the loader above; this file is the only
| place a project adds its own routes, so the package list never has to be edited
| by hand. The loader applies the `api/v1` prefix and the `api.v1.` name prefix.
|
| Read half of the core-hub contract: an authenticated SPA asks what the hub says
| about it, and learns from `X-Hub-Stale` when the local mirror had to answer.
| The signed machine surface a hub pushes to (`/internal/v1/*`) is mounted by
| `bootstrap/app.php`, not here — a browser never reaches it.
|
*/

Route::middleware(['api', 'auth:api'])->group(function (): void {
    Route::get('core-hub/entitlement', function (Request $request) {
        $user = $request->user();
        $externalId = (string) ($user->getAttribute('external_id') ?? '');
        $product = (string) $request->query('product', config('core_hub.hub.product', ''));

        if ($externalId === '' || $product === '') {
            return ApiResponder::error(__('api/common.core_hub_mirror_empty'), Response::HTTP_NOT_FOUND);
        }

        $repository = app(IdentityLocalRepository::class);
        $registry = app(CoreHubRegistry::class);

        try {
            /** @var array{data: array<string, mixed>|null, stale: bool} $answer */
            $answer = $repository->withFallback(
                static fn (CoreHubClient $client): ?array => $client->entitlement(new IdentityRef($externalId, $product))->toArray(),
                fn (): ?array => $repository->mirrorEntitlement($externalId, $product)?->toArray(),
            );
        } catch (HubUnreachable) {
            // Neither the hub nor the mirror has a row: "nothing synced yet" is a
            // 404, not a 500. The SPA renders the empty state from this message.
            return ApiResponder::error(__('api/common.core_hub_mirror_empty'), Response::HTTP_NOT_FOUND);
        }

        if ($answer['data'] === null) {
            return ApiResponder::error(__('api/common.core_hub_mirror_empty'), Response::HTTP_NOT_FOUND);
        }

        $headers = [];

        if ($answer['stale']) {
            // A stale answer is a mirror answer: the SPA renders its warning from
            // this header, so a cached page cannot claim freshness.
            $headers['X-Hub-Stale'] = '1';
        }

        if (! $registry->has()) {
            $headers['X-Hub-Unconfigured'] = '1';
        }

        return ApiResponder::success(
            $answer['data'],
            $answer['stale'] ? __('api/common.core_hub_stale_warning') : __('api/common.core_hub_entitlement_read'),
        )->withHeaders($headers);
    })->name('core_hub.entitlement.show');
});
