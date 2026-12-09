<?php

/*
|--------------------------------------------------------------------------
| Core hub answers
|--------------------------------------------------------------------------
|
| Namespace for the consumer-side hub surface. It lands in the same
| `api/common.*` group the kernel owns (`silverspoonmedia/platform/resources/lang`),
| so a hub and a consumer say the same thing about the same wire contract.
|
| Every key here has a row in `lang/{en,id}/api/common.php`. A key without one
| renders as a raw dotted string — `LocaleUsageTest` fails the build for that.
|
*/

return [

    // The local mirror answered because the hub could not be reached. The SPA
    // renders this beside the data so a reader knows it may be behind.
    'core_hub_stale_warning' => 'The core hub is unreachable. This is the last synced data.',

    // Neither the hub nor the mirror has a row for this user and product yet.
    'core_hub_mirror_empty' => 'No entitlement has been synced for this account yet.',

];
