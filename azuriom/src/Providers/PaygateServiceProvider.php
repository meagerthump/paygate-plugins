<?php

namespace Azuriom\Plugin\Paygate\Providers;

use Azuriom\Extensions\Plugin\BasePluginServiceProvider;
use Azuriom\Plugin\Paygate\Payment\PaygateMethod;
use Azuriom\Plugin\Shop\Payment\PaymentManager;

class PaygateServiceProvider extends BasePluginServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any plugin services.
     */
    public function boot(): void
    {
        // Admin gateway settings view, exposed under the `paygate::` namespace.
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'paygate');

        $this->registerPaymentMethod();
    }

    /**
     * Self-register the Paygate payment method into the Shop plugin, so no manual
     * edits to Plugin-Shop files are needed (and nothing is lost on Shop updates).
     */
    protected function registerPaymentMethod(): void
    {
        // Shop plugin not installed / not enabled — nothing to hook into.
        if (! class_exists(PaymentManager::class)) {
            return;
        }

        $register = function ($manager) {
            if (method_exists($manager, 'registerPaymentMethod')) {
                $manager->registerPaymentMethod('paygate', PaygateMethod::class);
            }
        };

        // Register whenever the PaymentManager is resolved from the container.
        // Covers both singleton and per-resolve bindings across Shop versions.
        $this->app->resolving(PaymentManager::class, $register);

        // If it was already resolved before this hook fired (e.g. bound as a
        // singleton and touched earlier in the boot cycle), register now too.
        if ($this->app->resolved(PaymentManager::class)) {
            $register($this->app->make(PaymentManager::class));
        }
    }
}
