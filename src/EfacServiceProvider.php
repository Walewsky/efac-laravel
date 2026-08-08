<?php

declare(strict_types=1);

namespace Efac\Laravel;

use Efac\Sdk\EfacClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

final class EfacServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/efac.php', 'efac');

        $this->app->singleton(EfacClient::class, static function ($app): EfacClient {
            /** @var ConfigRepository $config */
            $config = $app->make('config');

            $clientId = self::required($config->get('efac.client_id'), 'EFAC_CLIENT_ID');
            $secret = self::required($config->get('efac.secret'), 'EFAC_CLIENT_SECRET');

            /** @var CacheFactory $cache */
            $cache = $app->make('cache');
            $store = $config->get('efac.cache_store');

            $psr17 = new HttpFactory();

            return EfacClient::builder()
                ->baseUrl((string) $config->get('efac.base_url'))
                ->credentials($clientId, $secret)
                ->scope((string) $config->get('efac.scope', 'efac.v1'))
                ->httpClient(new GuzzleClient([
                    'connect_timeout' => (int) $config->get('efac.connect_timeout', 5),
                    'timeout' => (int) $config->get('efac.timeout', 30),
                    'http_errors' => false,
                ]))
                ->requestFactory($psr17)
                ->streamFactory($psr17)
                ->tokenCache(new LaravelCacheAdapter($cache->store(is_string($store) ? $store : null)))
                ->logger($app->make('log'))
                ->build();
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/efac.php' => config_path('efac.php'),
        ], 'efac-config');
    }

    /**
     * Validated here rather than at boot: a hard boot failure would break
     * artisan in every environment without credentials — CI, a fresh clone, a
     * container running migrations — and nothing can call the API before
     * resolving the client anyway.
     */
    private static function required(mixed $value, string $envKey): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException(
                "G-eFac: {$envKey} is not configured. Set it in .env or publish config/efac.php.",
            );
        }

        return $value;
    }
}
