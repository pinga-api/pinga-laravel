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
                'api_key' => self::validatedApiKey(self::nonEmpty($config['api_key'] ?? null)),
                'base_url' => self::validatedBaseUrl(self::nonEmpty($config['base_url'] ?? null)),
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
        // Mensagens da regra DeliverableEmail: `pinga::validation.*`, em pt_BR e en.
        $this->loadTranslationsFrom(__DIR__ . '/../lang', 'pinga');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/pinga.php' => $this->app->configPath('pinga.php')], 'pinga-config');
            $this->publishes([__DIR__ . '/../lang' => $this->app->langPath('vendor/pinga')], 'pinga-lang');
        }

        $this->callAfterResolving('mail.manager', function (MailManager $manager): void {
            $manager->extend('pinga', fn (): PingaTransport => new PingaTransport(fn (): Pinga => $this->app->make(Pinga::class)));
        });
    }

    /**
     * Mesma regra do SDK, conferida aqui também: o valor vem do .env e a mensagem nunca ecoa a chave.
     *
     * @internal
     */
    public static function validatedApiKey(#[\SensitiveParameter] ?string $apiKey): ?string
    {
        if ($apiKey !== null && preg_match('/\A[\x21-\x7E]+\z/', $apiKey) !== 1) {
            throw new \InvalidArgumentException('pinga.api_key malformada: esperado texto ASCII visível, sem espaço nem quebra de linha.');
        }

        return $apiKey;
    }

    /**
     * A base URL recebe o Bearer: só https, exceto http em loopback exato (stack local). Sem
     * credenciais, query ou fragmento.
     *
     * @internal
     */
    public static function validatedBaseUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower($parts['scheme'] ?? '') : '';
        $host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';
        $loopback = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        $ok = is_array($parts)
            && $host !== ''
            && ($scheme === 'https' || ($scheme === 'http' && $loopback))
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['query'])
            && !isset($parts['fragment'])
            && !str_contains($url, '@');
        if (!$ok) {
            throw new \InvalidArgumentException('pinga.base_url inválida: use https:// (http:// só em localhost, 127.0.0.1 ou [::1]), sem credenciais, query ou fragmento.');
        }

        return $url;
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
