<?php

declare(strict_types=1);

namespace Efac\Laravel\Tests;

use Efac\Laravel\Efac;
use Efac\Laravel\EfacServiceProvider;
use Efac\Laravel\LaravelCacheAdapter;
use Efac\Sdk\EfacClient;
use Efac\Sdk\Resource\Invoices;
use Illuminate\Support\Facades\Cache;
use Orchestra\Testbench\TestCase;
use RuntimeException;

final class EfacServiceProviderTest extends TestCase
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [EfacServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('efac.base_url', 'https://api.g-efac.com');
        $app['config']->set('efac.client_id', 'tenant-101000001');
        $app['config']->set('efac.secret', 's3cret');
    }

    public function test_it_resolves_the_client_as_a_singleton(): void
    {
        $client = $this->app->make(EfacClient::class);

        self::assertInstanceOf(EfacClient::class, $client);
        self::assertSame($client, $this->app->make(EfacClient::class));
    }

    public function test_the_facade_reaches_the_invoices_resource(): void
    {
        self::assertInstanceOf(Invoices::class, Efac::invoices());
    }

    /**
     * Failing at first resolution rather than at boot is deliberate: a hard
     * boot failure would break artisan in any environment without credentials
     * — CI, a fresh clone, a container running migrations — for no benefit.
     */
    public function test_missing_credentials_fail_loudly_on_resolution(): void
    {
        $this->app['config']->set('efac.client_id', null);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('EFAC_CLIENT_ID');

        $this->app->make(EfacClient::class);
    }

    public function test_a_blank_secret_is_treated_as_missing(): void
    {
        $this->app['config']->set('efac.secret', '   ');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('EFAC_CLIENT_SECRET');

        $this->app->make(EfacClient::class);
    }

    public function test_the_config_file_is_publishable(): void
    {
        $this->artisan('vendor:publish', ['--tag' => 'efac-config'])->assertSuccessful();

        self::assertFileExists(config_path('efac.php'));
        @unlink(config_path('efac.php'));
    }

    public function test_the_cache_adapter_round_trips_through_laravel(): void
    {
        $adapter = new LaravelCacheAdapter(Cache::store());

        self::assertTrue($adapter->set('efac.token.abc', ['value' => 'tok', 'expiresAt' => 1]));
        self::assertSame(['value' => 'tok', 'expiresAt' => 1], $adapter->get('efac.token.abc'));
        self::assertTrue($adapter->has('efac.token.abc'));

        $adapter->delete('efac.token.abc');
        self::assertNull($adapter->get('efac.token.abc'));
    }
}
