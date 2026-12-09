<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Core hub — consumer side
    |--------------------------------------------------------------------------
    |
    | The kernel ships the contract, the signature policy and the engine
    | (`silverspoonmedia/platform`, its own `config/core_hub.php`, merged shallow
    | by `KernelServiceProvider`). The keys below are what this install adds on
    | top — never a replacement for a kernel key, so `client`, `hub.base_url`,
    | `hub.consumer` and `inbound.consumers` still resolve when this file is
    | absent.
    |
    | `hub.*` is what this consumer calls (the pull fallback): origin, its own
    | consumer key, its product key and the shared secret. `inbound.*` is what it
    | accepts (push): the same key and secret, as the hub registered them.
    | `ConsumerHubProvider` publishes the pair into `core_hub.inbound.consumers`,
    | the shape the kernel middleware reads.
    |
    | Leave `CORE_HUB_URL` empty and this install runs standalone: the kernel
    | registry stays empty, every reader answers "no hub", and the local mirror
    | answers instead.
    |
    */

    'hub' => [
        'base_url' => env('CORE_HUB_URL', ''),
        'consumer' => env('CORE_HUB_CONSUMER', ''),
        'product' => env('CORE_HUB_PRODUCT', ''),
        'secret' => env('CORE_HUB_SECRET', ''),
        'timeout' => (int) env('CORE_HUB_TIMEOUT', 5),
        'connect_timeout' => (int) env('CORE_HUB_CONNECT_TIMEOUT', 2),
        'retries' => (int) env('CORE_HUB_RETRIES', 1),
    ],

    // The consumer identity this install answers pushes as. `consumers` itself
    // stays kernel-owned (an empty array here) — `ConsumerHubProvider` writes the
    // one pair at boot, so a second consumer secret can never be declared in a
    // committed file.
    'inbound' => [
        'secret' => env('CORE_HUB_INBOUND_SECRET', ''),
        'consumer' => env('CORE_HUB_INBOUND_CONSUMER', ''),
    ],

    'mirror' => [
        // Short freshness window for the local mirror read; a push forgets the
        // key immediately, so this only bounds how long an unnoticed change may
        // sit stale.
        'cache_seconds' => (int) env('CORE_HUB_MIRROR_CACHE_SECONDS', 300),

        // The host-owned table `IdentityLocalRepository` checks for rows besides
        // `users` when a push lands before the person has signed in here. Named
        // as `model` because the repository reads `core_hub.mirror.model`. This
        // install's own tables (`product_analytics`) are per-bucket aggregates
        // with no per-person link, so a consumer that links identity to its own
        // records names the model here — null means "`users` only".
        'model' => null,
    ],

    // Where pushed snapshots travel. Kept identical to the kernel's `paths` so
    // both directions agree byte for byte; a proxy that rewrites one breaks the
    // signature, which is the point.
    'paths' => [
        'identity' => 'internal/v1/identity/sync',
        'entitlement' => 'internal/v1/entitlement/change',
    ],

];
