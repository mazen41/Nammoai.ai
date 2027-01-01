<?php

use App\Http\Controllers\Finance\PaymentProcessController;
use App\Http\Controllers\SallaWebhookController;
use Illuminate\Support\Facades\Route;

Route::prefix('webhooks')
    ->name('webhooks.')
    ->group(function () {
        // Salla must be registered before the {gateway} wildcard below,
        // otherwise POST webhooks/salla is captured as a payment gateway.
        Route::post('salla', [SallaWebhookController::class, 'handle'])->name('salla');

        Route::match(['get', 'post'], '/{gateway}', [PaymentProcessController::class, 'handleWebhook']);

        Route::any('stripe/{subscription}/success', [PaymentProcessController::class, 'stripeSuccess'])->name('stripe.success');
        Route::any('stripe/{subscription}/cancel', [PaymentProcessController::class, 'stripeCancel'])->name('stripe.cancel');

        Route::any('stripe/{plan}/{user}/success/prepaid', [PaymentProcessController::class, 'prepaidStripeSuccess'])->name('stripe.success');
        Route::any('stripe/cancel/prepaid', [PaymentProcessController::class, 'stripeCancel'])->name('stripe.cancel');

    });

// Alias matching the webhook URL configured in the Salla Partners portal
// (https://ai.nammoai.com/salla/webhook).
Route::post('salla/webhook', [SallaWebhookController::class, 'handle'])->name('salla.webhook');

Route::prefix('webhook')
    ->name('webhook.')
    ->group(function () {
        Route::match(['get', 'post'], '/{gateway}', [PaymentProcessController::class, 'handleWebhook']);
    });
