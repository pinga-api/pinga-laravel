<?php

declare(strict_types=1);

namespace Pinga\Laravel;

use Illuminate\Mail\MailManager;
use Illuminate\Support\ServiceProvider;
use Pinga\Laravel\Transport\PingaTransport;
use Pinga\Pinga;

final class PingaServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/pinga.php', 'pinga');

        $this->app->singleton(Pinga::class, function ($app): Pinga {
            /** @var array<string, mixed> $config */
            $config = $app['config']->get('pinga', []);

            return new Pinga([
                'api_key' => self::nonEmpty($config['api_key'] ?? null),
                'base_url' => self::nonEmpty($config['base_url'] ?? null),
                'timeout' => isset($config['timeout']) ? (float) $config['timeout'] : null,
                'max_retries' => isset($config['max_retries']) ? (int) $config['max_retries'] : null,
            ]);
        });
        $this->app->singleton(PingaClient::class, fn ($app): PingaClient => new PingaClient(fn (): Pinga => $app->make(Pinga::class)));
        $this->app->alias(PingaClient::class, 'pinga');

        // `MAIL_MAILER=pinga` basta: o mailer é registrado aqui quando o config/mail.php da
        // aplicação não o declara.
        $config = $this->app['config'];
        if ($config->get('mail.mailers.pinga') === null) {
            $config->set('mail.mailers.pinga', ['transport' => 'pinga']);
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/pinga.php' => $this->app->configPath('pinga.php')], 'pinga-config');
        }

        $this->callAfterResolving('mail.manager', function (MailManager $manager): void {
            $manager->extend('pinga', fn (): PingaTransport => new PingaTransport(fn (): Pinga => $this->app->make(Pinga::class)));
        });
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
