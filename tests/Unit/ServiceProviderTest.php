<?php

declare(strict_types=1);

namespace Pinga\Laravel\Tests\Unit;

use Illuminate\Support\Facades\Mail;
use Pinga\Laravel\Facades\Pinga as PingaFacade;
use Pinga\Laravel\PingaClient;
use Pinga\Laravel\Transport\PingaTransport;
use Pinga\Pinga;
use Pinga\Resources\Emails;

final class ServiceProviderTest extends TestCase
{
    public function test_config_e_mailer_sao_registrados(): void
    {
        self::assertSame('https://api.pinga.api.br', config('pinga.base_url'));
        self::assertSame(['transport' => 'pinga'], config('mail.mailers.pinga'));
        self::assertInstanceOf(PingaTransport::class, Mail::mailer('pinga')->getSymfonyTransport());
        self::assertSame('pinga', (string) Mail::mailer('pinga')->getSymfonyTransport());
    }

    public function test_facade_expoe_os_recursos_do_sdk(): void
    {
        self::assertInstanceOf(Emails::class, PingaFacade::emails());
        self::assertInstanceOf(Pinga::class, PingaFacade::client());
        self::assertSame(app(Pinga::class), PingaFacade::client());
        self::assertSame(app('pinga'), app(PingaClient::class));
    }

    public function test_app_sobe_sem_api_key_e_so_falha_no_uso(): void
    {
        $this->refreshApplicationWith(['pinga.api_key' => null]);
        $previous = getenv('PINGA_API_KEY');
        putenv('PINGA_API_KEY');
        try {
            self::assertInstanceOf(PingaTransport::class, Mail::mailer('pinga')->getSymfonyTransport());
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('PINGA_API_KEY');
            PingaFacade::emails();
        } finally {
            if ($previous !== false) {
                putenv("PINGA_API_KEY={$previous}");
            }
        }
    }

    public function test_api_key_com_newline_e_recusada_sem_ecoar_a_chave(): void
    {
        $this->refreshApplicationWith(['pinga.api_key' => self::API_KEY . "\n"]);
        try {
            PingaFacade::client();
            self::fail('esperava InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsString(self::API_KEY, $e->getMessage());
        }
    }

    public function test_api_key_nao_aparece_em_dumps(): void
    {
        $client = app(PingaClient::class);
        $client->emails();
        $transport = Mail::mailer('pinga')->getSymfonyTransport();
        foreach ([$client, $transport, app(Pinga::class)] as $object) {
            self::assertStringNotContainsString(self::API_KEY, print_r($object, true));
            ob_start();
            var_dump($object);
            self::assertStringNotContainsString(self::API_KEY, (string) ob_get_clean());
        }
    }

    /** @param array<string, mixed> $config */
    private function refreshApplicationWith(array $config): void
    {
        foreach ($config as $key => $value) {
            $this->app['config']->set($key, $value);
        }
        $this->app->forgetInstance(Pinga::class);
        $this->app->forgetInstance(PingaClient::class);
        $this->app['mail.manager']->forgetMailers();
    }
}
