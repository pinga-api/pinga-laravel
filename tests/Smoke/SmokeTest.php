<?php

declare(strict_types=1);

namespace Pinga\Laravel\Tests\Smoke;

use GuzzleHttp\Client;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Mail;
use Pinga\Laravel\Tests\Unit\Fixtures\ReciboMail;
use Pinga\Laravel\Tests\Unit\TestCase;

/**
 * Smoke: um Mailable de verdade, pelo transporte `pinga`, contra uma API de verdade.
 * Parametrizado por base URL; sem PINGA_SMOKE_BASE_URL, é pulado.
 *
 * Stack de E2E local do monorepo (API em http://localhost:8080), com tenant isolado criado pela
 * fixture `/internal/test/organizations` (só em loopback):
 *
 *   PINGA_SMOKE_BASE_URL=http://localhost:8080 PINGA_SMOKE_PROVISION=1 composer smoke
 *
 * Outro ambiente: PINGA_SMOKE_BASE_URL=... PINGA_API_KEY=pg_test_... \
 *   PINGA_SMOKE_FROM=no-reply@seu-dominio PINGA_SMOKE_TO=sink@seu-dominio composer smoke
 *
 * Manda emails de verdade: fora da stack local, use um destinatário que você controla.
 */
final class SmokeTest extends TestCase
{
    /** @var array{apiKey: string, from: string, to: string}|null */
    private static ?array $tenant = null;
    private static string $runId = '';

    protected function setUp(): void
    {
        $baseUrl = getenv('PINGA_SMOKE_BASE_URL');
        if ($baseUrl === false || $baseUrl === '') {
            self::markTestSkipped('PINGA_SMOKE_BASE_URL ausente: smoke não configurado.');
        }
        if (self::$tenant === null) {
            self::$runId = base_convert((string) time(), 10, 36) . bin2hex(random_bytes(2));
            self::$tenant = getenv('PINGA_SMOKE_PROVISION') === '1' ? self::provision(rtrim($baseUrl, '/')) : self::fromEnv();
        }
        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('pinga.api_key', self::$tenant['apiKey'] ?? null);
        $app['config']->set('pinga.base_url', rtrim((string) getenv('PINGA_SMOKE_BASE_URL'), '/'));
    }

    public function test_mailable_e_entregue_e_reenvio_e_idempotente(): void
    {
        $tenant = self::$tenant;
        $mail = new class ($tenant['from']) extends ReciboMail {
            public function __construct(private string $remetente)
            {
                parent::__construct(pedido: 'smoke');
            }

            public function envelope(): Envelope
            {
                return new Envelope(from: new Address($this->remetente, 'Smoke pinga-laravel'), subject: 'Smoke pinga-laravel');
            }
        };
        $mail->textHeaders = ['Idempotency-Key' => 'smoke-laravel-' . self::$runId, 'X-Pinga-Run' => self::$runId];

        $sent = Mail::to($tenant['to'])->send($mail);
        self::assertMatchesRegularExpression('/\A[0-9a-f-]{36}\z/', (string) $sent?->getMessageId());

        // Mesma chave, mesmo corpo: a API devolve o delivery original em vez de mandar de novo.
        $again = Mail::to($tenant['to'])->send($mail);
        self::assertSame($sent?->getMessageId(), $again?->getMessageId());
    }

    /** @return array{apiKey: string, from: string, to: string} */
    private static function fromEnv(): array
    {
        $apiKey = getenv('PINGA_API_KEY');
        $from = getenv('PINGA_SMOKE_FROM');
        $to = getenv('PINGA_SMOKE_TO');
        if (!$apiKey || !$from || !$to) {
            throw new \RuntimeException('Sem PINGA_SMOKE_PROVISION=1, defina PINGA_API_KEY, PINGA_SMOKE_FROM e PINGA_SMOKE_TO.');
        }

        return ['apiKey' => $apiKey, 'from' => $from, 'to' => $to];
    }

    /** @return array{apiKey: string, from: string, to: string} */
    private static function provision(string $url): array
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            throw new \RuntimeException("PINGA_SMOKE_PROVISION só roda contra loopback, não contra {$host}");
        }
        $runId = self::$runId;
        $response = (new Client(['http_errors' => false]))->post("{$url}/internal/test/organizations", [
            'json' => ['name' => "SDK Laravel smoke {$runId}", 'slug' => "sdk-laravel-smoke-{$runId}", 'plan' => 'growth'],
        ]);
        if ($response->getStatusCode() !== 201) {
            throw new \RuntimeException('Provisionamento falhou: ' . $response->getStatusCode());
        }
        $body = json_decode((string) $response->getBody(), true);

        return [
            'apiKey' => $body['api_key']['plaintext'],
            'from' => $body['org']['default_sender_email'],
            'to' => "sdk-laravel-smoke-{$runId}@example.com",
        ];
    }
}
