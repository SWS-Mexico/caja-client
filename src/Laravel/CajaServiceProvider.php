<?php

namespace Sws\Caja\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Sws\Caja\CajaClient;
use Sws\Caja\NoticeVerifier;

class CajaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/caja.php', 'caja');

        $this->app->singleton(CajaClient::class, function (Application $app) {
            $config = $app['config']['caja'];

            foreach (['url', 'system', 'secret'] as $key) {
                if (empty($config[$key])) {
                    throw new RuntimeException('Falta CAJA_'.strtoupper($key).' en la configuración de Caja.');
                }
            }

            return new CajaClient($config['url'], $config['system'], $config['secret'], timeout: $config['timeout']);
        });

        $this->app->singleton(NoticeVerifier::class, fn (Application $app) => new NoticeVerifier([
            $app['config']['caja.secret'],
            $app['config']['caja.previous_secret'],
        ]));
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('caja.notice', VerifyCajaNotice::class);

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../../config/caja.php' => config_path('caja.php')], 'caja-config');
        }
    }
}
