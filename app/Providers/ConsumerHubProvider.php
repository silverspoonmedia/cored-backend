<?php

namespace App\Providers;

use App\Support\CoreHub\Contracts\CoreHubClient;
use App\Support\CoreHub\Contracts\CoreHubReceiver;
use App\Support\CoreHub\CoreHubRegistry;
use App\Support\CoreHub\HttpHubClient;
use App\Support\CoreHub\IdentityLocalRepository;
use Illuminate\Support\ServiceProvider;

/**
 * Wires this install to its core hub — and boots identically without one.
 *
 * This repo is the **reference consumer**: it keeps its own JWT, its own
 * `users` table and its own session, and learns identity and the paid layer from
 * a hub through the kernel contract. `CoreHubRegistry::register()` makes the
 * reader reachable for every bound-guarded caller; a host with `CORE_HUB_URL`
 * empty leaves the registry empty and still boots.
 *
 * The receiver is bound unconditionally, but the inbound config stays empty
 * until `CORE_HUB_INBOUND_SECRET` is set — an install that accepts no pushes
 * answers 401 before the receiver is touched.
 */
class ConsumerHubProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(IdentityLocalRepository::class, function ($app): IdentityLocalRepository {
            $client = $app->bound(CoreHubClient::class) ? $app->make(CoreHubClient::class) : null;

            return new IdentityLocalRepository($client);
        });

        $this->app->alias(IdentityLocalRepository::class, CoreHubReceiver::class);

        $baseUrl = (string) config('core_hub.hub.base_url', '');
        $consumer = (string) config('core_hub.hub.consumer', '');

        if ($baseUrl === '' || $consumer === '') {
            // No hub wired: leave the kernel registry empty. Every bound-guarded
            // caller answers "no hub"; nothing throws at boot.
            return;
        }

        $this->app->singleton(HttpHubClient::class, fn (): HttpHubClient => new HttpHubClient(
            $baseUrl,
            $consumer,
            (string) config('core_hub.hub.secret', ''),
            (string) config('core_hub.hub.product', ''),
        ));

        $this->app->alias(HttpHubClient::class, CoreHubClient::class);
    }

    public function boot(): void
    {
        // Consumer-shaped inbound config the kernel middleware reads: this install
        // holds exactly one consumer identity (its own), whatever it is called on
        // the hub side. Empty means "accepts no pushes".
        $inboundSecret = (string) config('core_hub.inbound.secret', '');
        $inboundKey = (string) (config('core_hub.inbound.consumer') ?: config('core_hub.hub.consumer', ''));

        if ($inboundSecret !== '' && $inboundKey !== '') {
            config(['core_hub.inbound.consumers' => [$inboundKey => $inboundSecret]]);
        }

        if (! $this->app->bound(CoreHubClient::class)) {
            return;
        }

        $this->app->make(CoreHubRegistry::class)->register(HttpHubClient::class);
    }
}
