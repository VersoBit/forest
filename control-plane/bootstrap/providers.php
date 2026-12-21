<?php

use App\Providers\AppServiceProvider;
use Forest\Kernel\KernelServiceProvider;
use Forest\Kernel\Modules;

return [
    AppServiceProvider::class,
    KernelServiceProvider::class,
    ...Modules::providers(),
];
