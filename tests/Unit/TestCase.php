<?php

declare(strict_types=1);

namespace Pinga\Laravel\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Orchestra\Testbench\TestCase as Orchestra;
use Pinga\Laravel\PingaServiceProvider;
use Pinga\Pinga;
use Psr\Http\Message\RequestInterface;

abstract class TestCase extends Orchestra
{
    protected const API_KEY = 'pg_test_SEGREDO_nao_vaza_123';

    /** @var list<array{request: RequestInterface}> */
    protected array $history = [];
    protected MockHandler $mock;

    protected function getPackageProviders($app): array
    {
        return [PingaServiceProvider::class];
    }

    protected function getPackageAliases($app): array
    {
        return ['Pinga' => \Pinga\Laravel\Facades\Pinga::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('mail.default', 'pinga');
        $app['config']->set('pinga.api_key', self::API_KEY);
        $app['config']->set('view.paths', [__DIR__ . '/Fixtures/views']);
    }

    /** Troca o HTTP do SDK por respostas (ou erros de rede) enfileiradas, guardando as requisições. */
    protected function fakeApi(Response|\Throwable ...$responses): void
    {
        $this->history = [];
        $this->mock = new MockHandler($responses);
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->app->instance(Pinga::class, new Pinga([
            'api_key' => self::API_KEY,
            'base_url' => 'https://api.test',
            'http_client' => new Client(['handler' => $stack]),
            'max_retries' => 2,
            'sleep' => static function (int $ms): void {
            },
        ]));
        // O transporte e o mailer guardam o cliente: recria-os com o fake.
        $this->app['mail.manager']->forgetMailers();
    }

    protected static function accepted(string $deliveryId = '7b0c8c33-2f37-4a6b-9a8e-6b1f0c1d2e3f'): Response
    {
        return new Response(202, ['Content-Type' => 'application/json'], json_encode(['delivery_id' => $deliveryId, 'status' => 'queued', 'campo_novo' => 1]));
    }

    /** @return array<string, mixed> */
    protected function sentBody(int $index = 0): array
    {
        return json_decode((string) $this->history[$index]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}
