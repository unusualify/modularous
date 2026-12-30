<?php

declare(strict_types=1);

namespace Unusualify\Modularous\Providers;

use Illuminate\Support\ServiceProvider;
use Unusualify\Modularous\Http\Controllers\Payment\PayableReturnController;
use Unusualify\Modularous\Services\Payment\PaymentConfirmationService;
use Unusualify\Modularous\Services\Payment\RevolutOrderVerifier;
use Unusualify\Payable\Http\Controllers\PaymentController;

class PaymentServiceProvider extends ServiceProvider
{
    /**
     * Register payment confirmation and guard the public payable return URL.
     */
    public function register(): void
    {
        $this->app->singleton(RevolutOrderVerifier::class);
        $this->app->singleton(PaymentConfirmationService::class);

        // The payable routes resolve their controller from the container, also with cached routes.
        $this->app->bind(PaymentController::class, PayableReturnController::class);
    }
}
