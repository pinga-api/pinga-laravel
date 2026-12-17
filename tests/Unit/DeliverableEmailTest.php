<?php

declare(strict_types=1);

namespace Pinga\Laravel\Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Validator;
use Pinga\EmailValidation;
use Pinga\Laravel\Facades\Pinga as PingaFacade;
use Pinga\Laravel\Rules\DeliverableEmail;
use Psr\Log\AbstractLogger;

final class DeliverableEmailTest extends TestCase
{
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->setLocale('pt_BR');
        $logs = &$this->logs;
        $this->app->instance(\Psr\Log\LoggerInterface::class, new class ($logs) extends AbstractLogger {
            /** @param list<array{level: mixed, message: string, context: array<mixed>}> $logs */
            public function __construct(private array &$logs)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logs[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
            }
        });
    }

    public function test_deliverable_passa_e_chama_o_endpoint_de_validacao(): void
    {
        $this->fakeApi(self::validationResponse('ana@cliente.test', 'deliverable'));

        $validator = $this->validate('ana@cliente.test');

        self::assertTrue($validator->passes());
        self::assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.test/v1/emails/validate', (string) $request->getUri());
        self::assertSame(['email' => 'ana@cliente.test'], $this->sentBody());
    }

    public function test_undeliverable_falha_com_mensagem_traduzida(): void
    {
        $this->fakeApi(self::validationResponse('ana@sem-mx.test', 'undeliverable', 'undeliverable_domain'));

        $validator = $this->validate('ana@sem-mx.test');

        self::assertTrue($validator->fails());
        self::assertSame(
            'O campo email não é um endereço de e-mail que recebe mensagens. Confira e tente de novo.',
            $validator->errors()->first('email'),
        );
    }

    public function test_undeliverable_com_sugestao_mostra_a_sugestao(): void
    {
        $this->fakeApi(self::validationResponse('ana@gmial.com', 'undeliverable', 'likely_typo', 'ana@gmail.com'));

        $validator = $this->validate('ana@gmial.com');

        self::assertSame(
            'O campo email não é um endereço de e-mail que recebe mensagens. Você quis dizer ana@gmail.com?',
            $validator->errors()->first('email'),
        );
    }

    public function test_mensagem_em_ingles(): void
    {
        $this->app->setLocale('en');
        $this->fakeApi(self::validationResponse('ana@gmial.com', 'undeliverable', 'likely_typo', 'ana@gmail.com'));

        self::assertSame(
            'The email is not an email address that can receive messages. Did you mean ana@gmail.com?',
            $this->validate('ana@gmial.com')->errors()->first('email'),
        );
    }

    public function test_unknown_passa(): void
    {
        $this->fakeApi(self::validationResponse('ana@cliente.test', 'unknown'));

        self::assertTrue($this->validate('ana@cliente.test')->passes());
        self::assertCount(1, $this->history);
    }

    public function test_vazio_e_nao_texto_passam_sem_chamar_a_api(): void
    {
        $this->fakeApi();

        foreach (['', '   ', null, 123, ['ana@cliente.test']] as $value) {
            self::assertTrue(Validator::make(['email' => $value], ['email' => [new DeliverableEmail()]])->passes());
        }
        self::assertCount(0, $this->history);
    }

    public function test_erro_da_api_passa_e_loga_so_o_dominio(): void
    {
        $this->fakeApi(new Response(503, ['Content-Type' => 'application/problem+json'], json_encode([
            'type' => 'about:blank',
            'title' => 'Service Unavailable',
            'trace_id' => 'trace-123',
        ])));

        self::assertTrue($this->validate('Ana.Silva@Cliente.test')->passes());

        self::assertCount(1, $this->logs);
        self::assertSame('warning', $this->logs[0]['level']);
        self::assertSame('cliente.test', $this->logs[0]['context']['domain']);
        self::assertSame(503, $this->logs[0]['context']['status']);
        self::assertSame('trace-123', $this->logs[0]['context']['trace_id']);
        $dump = strtolower(json_encode($this->logs, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('ana.silva', $dump);
        self::assertStringNotContainsString(strtolower(self::API_KEY), $dump);
    }

    public function test_erro_de_rede_com_fail_on_error_falha(): void
    {
        $this->fakeApi(new ConnectException('timeout', new Request('POST', 'https://api.test/v1/emails/validate')));

        $validator = Validator::make(
            ['email' => 'ana@cliente.test'],
            ['email' => [(new DeliverableEmail())->failOnError()]],
        );

        self::assertTrue($validator->fails());
        self::assertSame(
            'Não foi possível confirmar o e-mail do campo email agora. Tente de novo em instantes.',
            $validator->errors()->first('email'),
        );
        self::assertCount(1, $this->logs);
        self::assertCount(1, $this->history, 'validação não é retentada');
    }

    public function test_fail_on_error_pela_config_e_metodo_vence_a_config(): void
    {
        $this->app['config']->set('pinga.deliverable_email.fail_on_error', true);
        $this->fakeApi(new Response(500), new Response(500));

        self::assertTrue($this->validate('ana@cliente.test')->fails());
        self::assertTrue(Validator::make(
            ['email' => 'ana@cliente.test'],
            ['email' => [(new DeliverableEmail())->failOnError(false)]],
        )->passes());
    }

    public function test_timeout_da_regra_vem_da_config(): void
    {
        $this->app['config']->set('pinga.deliverable_email.timeout', 2.5);
        $this->fakeApi(self::validationResponse('ana@cliente.test', 'deliverable'));

        $this->validate('ana@cliente.test')->passes();

        self::assertSame(2.5, $this->mock->getLastOptions()['timeout']);
    }

    public function test_facade_expoe_validate(): void
    {
        $this->fakeApi(self::validationResponse('ana@gmial.com', 'undeliverable', 'likely_typo', 'ana@gmail.com'));

        $validation = PingaFacade::emails()->validate('ana@gmial.com');

        self::assertInstanceOf(EmailValidation::class, $validation);
        self::assertTrue($validation->isUndeliverable());
        self::assertSame(EmailValidation::REASON_LIKELY_TYPO, $validation->reason);
        self::assertSame('ana@gmail.com', $validation->suggestion);
    }

    private function validate(string $email): \Illuminate\Validation\Validator
    {
        return Validator::make(['email' => $email], ['email' => ['required', 'email', new DeliverableEmail()]]);
    }

    private static function validationResponse(string $email, string $result, ?string $reason = null, ?string $suggestion = null): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'email' => $email,
            'result' => $result,
            'reason' => $reason,
            'suggestion' => $suggestion,
        ]));
    }
}
