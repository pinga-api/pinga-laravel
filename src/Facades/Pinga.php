<?php

declare(strict_types=1);

namespace Pinga\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use Pinga\Laravel\PingaClient;

/**
 * @method static \Pinga\Pinga client()
 * @method static \Pinga\Resources\Emails emails()
 * @method static \Pinga\Resources\Notifications notifications()
 * @method static \Pinga\Resources\Templates templates()
 * @method static \Pinga\Resources\Deliveries deliveries()
 * @method static \Pinga\Resources\Webhooks webhooks()
 * @method static \Pinga\Resources\Suppressions suppressions()
 *
 * @see PingaClient
 */
final class Pinga extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return PingaClient::class;
    }
}
