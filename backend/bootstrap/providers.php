<?php

return [
    App\Providers\AppServiceProvider::class,

    // Registered explicitly so permission gate checks keep working even when
    // the package manifest cache (bootstrap/cache/packages.php) is stale.
    Spatie\Permission\PermissionServiceProvider::class,
];
