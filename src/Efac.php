<?php

declare(strict_types=1);

namespace Efac\Laravel;

use Efac\Sdk\EfacClient;
use Efac\Sdk\Resource\Archive;
use Efac\Sdk\Resource\Invoices;
use Illuminate\Support\Facades\Facade;

/**
 * @method static Invoices invoices()
 * @method static Archive archive()
 *
 * @see EfacClient
 */
final class Efac extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return EfacClient::class;
    }
}
