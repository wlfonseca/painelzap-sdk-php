<?php

namespace Painelzap\Laravel;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\ServiceProvider;
use Painelzap\Painelzap;

class PainelzapServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/painelzap.php', 'painelzap');

        $this->app->singleton(Painelzap::class, function ($app) {
            $config = $app['config']->get('painelzap');

            return new Painelzap([
                'authkey' => $config['authkey'] ?? '',
                'appkey' => $config['appkey'] ?? '',
                'base_url' => $config['base_url'] ?? Painelzap::BASE_PADRAO,
                'timeout' => $config['timeout'] ?? 30,
            ]);
        });

        $this->app->alias(Painelzap::class, 'painelzap');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/painelzap.php' => $this->app->configPath('painelzap.php'),
            ], 'painelzap-config');
        }

        // Registra o alias do middleware para usar como
        // Route::post(...)->middleware('painelzap.webhook')
        $router = $this->app['router'];

        if (method_exists($router, 'aliasMiddleware')) {
            $router->aliasMiddleware('painelzap.webhook', VerifyPainelzapSignature::class);
        }
    }
}
