<?php

use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\Paygate\Paygate;

// Exclude CSRF for the webhook. Laravel 11 renamed the middleware class
// (VerifyCsrfToken → ValidateCsrfToken); exclude whichever exists so the
// exclusion works across Paymenter/Laravel versions.
$paygateCsrf = [];
foreach ([
    'Illuminate\\Foundation\\Http\\Middleware\\ValidateCsrfToken', // Laravel 11+
    'App\\Http\\Middleware\\VerifyCsrfToken',                      // app-level override
    'Illuminate\\Foundation\\Http\\Middleware\\VerifyCsrfToken',   // Laravel ≤10
] as $paygateCsrfClass) {
    if (class_exists($paygateCsrfClass)) {
        $paygateCsrf[] = $paygateCsrfClass;
    }
}

Route::post('/extensions/gateways/paygate/webhook', [Paygate::class, 'webhook'])
    ->withoutMiddleware($paygateCsrf)
    ->name('extensions.gateways.paygate.webhook');
