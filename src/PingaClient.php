<?php

declare(strict_types=1);

namespace Pinga\Laravel;

use Pinga\Pinga;
use Pinga\Resources\Deliveries;
use Pinga\Resources\Emails;
use Pinga\Resources\Notifications;
use Pinga\Resources\Suppressions;
use Pinga\Resources\Templates;
use Pinga\Resources\Webhooks;

/**
 * O que a facade `Pinga` expõe. Facade do Laravel encaminha chamadas de método, não acesso a
 * propriedade; por isso cada recurso do SDK vira um método: `Pinga::emails()->send([...])`.
 *
 * O cliente do SDK só é criado no primeiro uso: a aplicação sobe mesmo sem PINGA_API_KEY.
 */
final class PingaClient
{
    private ?Pinga $client = null;

    /** @param \Closure(): Pinga $factory */
    public function __construct(private readonly \Closure $factory)
    {
    }

    /** O cliente do SDK `pinga-api/pinga-php`, para o que não tiver atalho aqui. */
    public function client(): Pinga
    {
        return $this->client ??= ($this->factory)();
    }

    public function emails(): Emails
    {
        return $this->client()->emails;
    }

    public function notifications(): Notifications
    {
        return $this->client()->notifications;
    }

    public function templates(): Templates
    {
        return $this->client()->templates;
    }

    public function deliveries(): Deliveries
    {
        return $this->client()->deliveries;
    }

    public function webhooks(): Webhooks
    {
        return $this->client()->webhooks;
    }

    public function suppressions(): Suppressions
    {
        return $this->client()->suppressions;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['resolved' => $this->client !== null];
    }
}
