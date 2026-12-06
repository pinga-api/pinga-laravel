<?php

declare(strict_types=1);

namespace Pinga\Laravel\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Pinga\Laravel\Facades\Pinga as PingaFacade;
use Pinga\Laravel\PingaClient;
use Pinga\Laravel\PingaServiceProvider;
use Pinga\Pinga;

final class ConfigValidationTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function validUrls(): iterable
    {
        yield 'producao' => ['https://api.pinga.api.br'];
        yield 'https com porta e path' => ['https://api.test:8443/base/'];
        yield 'localhost' => ['http://localhost:8080'];
        yield 'ipv4 loopback' => ['http://127.0.0.1:8080'];
        yield 'ipv6 loopback' => ['http://[::1]:8080'];
    }

    /** @return iterable<string, array{string}> */
    public static function invalidUrls(): iterable
    {
        yield 'http fora de loopback' => ['http://evil.com'];
        yield 'userinfo' => ['https://evil.com@api.pinga.api.br'];
        yield 'userinfo com senha' => ['https://u:p@api.pinga.api.br'];
        yield 'loopback de mentira' => ['http://localhost.evil.com'];
        yield 'query' => ['https://api.pinga.api.br/?x=1'];
        yield 'fragmento' => ['https://api.pinga.api.br/#x'];
        yield 'sem esquema' => ['api.pinga.api.br'];
        yield 'outro esquema' => ['ftp://api.pinga.api.br'];
    }

    #[DataProvider('validUrls')]
    public function test_base_url_valida(string $url): void
    {
        self::assertSame($url, PingaServiceProvider::validatedBaseUrl($url));
    }

    #[DataProvider('invalidUrls')]
    public function test_base_url_invalida_e_recusada_no_uso(string $url): void
    {
        $this->reconfigure(['pinga.base_url' => $url]);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('pinga.base_url inválida');
        PingaFacade::client();
    }

    /** @return iterable<string, array{string}> */
    public static function invalidKeys(): iterable
    {
        yield 'newline no fim' => [self::API_KEY . "\n"];
        yield 'espaco' => ['pg_test_abc def'];
        yield 'nao ascii' => ['pg_test_ção'];
        yield 'tab' => ["\tpg_test_abc"];
    }

    #[DataProvider('invalidKeys')]
    public function test_api_key_malformada_e_recusada_sem_ecoar(string $key): void
    {
        $this->reconfigure(['pinga.api_key' => $key]);
        try {
            PingaFacade::client();
            self::fail('esperava InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('pinga.api_key malformada', $e->getMessage());
            self::assertStringNotContainsString(trim($key), $e->getMessage());
        }
    }

    /** @param array<string, mixed> $config */
    private function reconfigure(array $config): void
    {
        foreach ($config as $key => $value) {
            $this->app['config']->set($key, $value);
        }
        $this->app->forgetInstance(Pinga::class);
        $this->app->forgetInstance(PingaClient::class);
    }
}
