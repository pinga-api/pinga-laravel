<?php

declare(strict_types=1);

namespace Pinga\Laravel\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Mail;
use Pinga\Laravel\Tests\Unit\Fixtures\ReciboMail;
use Symfony\Component\Mailer\Exception\TransportException;

final class TransportTest extends TestCase
{
    public function test_mailable_existente_e_entregue_pela_pinga(): void
    {
        $this->fakeApi(self::accepted());

        $sent = Mail::to('ana@cliente.test', 'Ana')->send(new ReciboMail(textHeaders: ['X-Pedido' => '123']));

        self::assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.test/v1/emails', (string) $request->getUri());
        self::assertSame('Bearer ' . self::API_KEY, $request->getHeaderLine('Authorization'));
        self::assertStringStartsWith('pinga-php/', $request->getHeaderLine('User-Agent'));

        $body = $this->sentBody();
        self::assertSame(['address' => 'loja@acme.test', 'name' => 'Loja Acme'], $body['from']);
        self::assertSame(['address' => 'ana@cliente.test', 'name' => 'Ana'], $body['to']);
        self::assertSame('Pedido 123 confirmado', $body['subject']);
        self::assertSame('<p>Pedido <b>123</b> confirmado</p>', $body['html']);
        self::assertStringContainsString('Olá, Ana. Seu pedido 123 foi confirmado.', $body['text']);
        self::assertSame('123', $body['headers']['X-Pedido']);
        self::assertSame('"Suporte" <suporte@acme.test>', $body['headers']['Reply-To']);
        foreach (array_keys($body['headers']) as $name) {
            self::assertNotContains(strtolower($name), ['message-id', 'date', 'mime-version', 'from', 'to', 'subject', 'idempotency-key']);
        }
        // O delivery_id vira o Message-ID do SentMessage, visível no evento MessageSent.
        self::assertSame('7b0c8c33-2f37-4a6b-9a8e-6b1f0c1d2e3f', $sent?->getMessageId());
    }

    public function test_idempotency_key_do_mailable_vira_a_chave_e_nao_e_repassado(): void
    {
        $this->fakeApi(self::accepted());

        Mail::to('ana@cliente.test')->send(new ReciboMail(textHeaders: ['Idempotency-Key' => 'pedido-123-recibo']));

        $request = $this->history[0]['request'];
        self::assertSame('pedido-123-recibo', $request->getHeaderLine('Idempotency-Key'));
        self::assertSame(['Reply-To'], array_keys($this->sentBody()['headers']), 'Idempotency-Key não pode ir como header do email');
    }

    public function test_sem_header_a_chave_deriva_do_message_id_e_e_estavel(): void
    {
        $this->fakeApi(self::accepted(), self::accepted());

        Mail::to('ana@cliente.test')->send(new ReciboMail(messageId: 'pedido-123@acme.test'));
        Mail::to('ana@cliente.test')->send(new ReciboMail(messageId: 'pedido-123@acme.test'));

        $first = $this->history[0]['request']->getHeaderLine('Idempotency-Key');
        self::assertSame('msgid-' . hash('sha256', 'pedido-123@acme.test'), $first);
        self::assertSame($first, $this->history[1]['request']->getHeaderLine('Idempotency-Key'));
    }

    public function test_sem_message_id_explicito_mensagens_diferentes_tem_chaves_diferentes(): void
    {
        $this->fakeApi(self::accepted(), self::accepted());

        Mail::to('ana@cliente.test')->send(new ReciboMail());
        Mail::to('ana@cliente.test')->send(new ReciboMail());

        $first = $this->history[0]['request']->getHeaderLine('Idempotency-Key');
        self::assertMatchesRegularExpression('/\Amsgid-[0-9a-f]{64}\z/', $first);
        self::assertNotSame($first, $this->history[1]['request']->getHeaderLine('Idempotency-Key'));
    }

    public function test_retentativa_reusa_a_mesma_chave(): void
    {
        $this->fakeApi(new Response(503), new Response(429, ['Retry-After' => '0']), self::accepted());

        Mail::to('ana@cliente.test')->send(new ReciboMail());

        self::assertCount(3, $this->history);
        $keys = array_map(static fn (array $h): string => $h['request']->getHeaderLine('Idempotency-Key'), $this->history);
        self::assertCount(1, array_unique($keys));
    }

    public function test_x_pinga_category_vira_category(): void
    {
        $this->fakeApi(self::accepted());

        Mail::to('ana@cliente.test')->send(new ReciboMail(textHeaders: ['X-Pinga-Category' => 'recibos']));

        self::assertSame('recibos', $this->sentBody()['category']);
        self::assertSame(['Reply-To'], array_keys($this->sentBody()['headers']));
    }

    public function test_cc_e_recusado_sem_chamar_a_api(): void
    {
        $this->fakeApi();

        try {
            Mail::to('ana@cliente.test')->send(new ReciboMail(copias: ['chefe@cliente.test']));
            self::fail('esperava TransportException');
        } catch (TransportException $e) {
            self::assertStringContainsString('Cc', $e->getMessage());
        }
        self::assertCount(0, $this->history);
    }

    public function test_bcc_e_varios_destinatarios_sao_recusados(): void
    {
        $this->fakeApi();

        try {
            Mail::to(['a@cliente.test', 'b@cliente.test'])->bcc('c@cliente.test')->send(new ReciboMail());
            self::fail('esperava TransportException');
        } catch (TransportException $e) {
            self::assertStringContainsString('mais de um destinatário', $e->getMessage());
            self::assertStringContainsString('Bcc', $e->getMessage());
        }
        self::assertCount(0, $this->history);
    }

    public function test_anexo_e_recusado(): void
    {
        $this->fakeApi();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('anexos');
        Mail::to('ana@cliente.test')->send(new ReciboMail(withAttachment: true));
    }

    public function test_idempotency_key_longa_demais_e_recusada(): void
    {
        $this->fakeApi();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Idempotency-Key');
        Mail::to('ana@cliente.test')->send(new ReciboMail(textHeaders: ['Idempotency-Key' => str_repeat('k', 256)]));
    }

    public function test_erro_da_api_vira_transport_exception_sem_a_api_key(): void
    {
        $this->fakeApi(new Response(422, ['Content-Type' => 'application/problem+json'], json_encode([
            'type' => 'https://pinga.api.br/errors/validation',
            'title' => 'Validation failed',
            'detail' => 'Headers cannot set addressing fields.',
            'trace_id' => 'abc',
        ])));

        try {
            Mail::to('ana@cliente.test')->send(new ReciboMail(textHeaders: ['List-Unsubscribe' => '<https://x.test>']));
            self::fail('esperava TransportException');
        } catch (TransportException $e) {
            self::assertStringContainsString('422', $e->getMessage());
            self::assertStringContainsString('Headers cannot set addressing fields.', $e->getMessage());
            self::assertStringNotContainsString(self::API_KEY, $e->getMessage());
            self::assertInstanceOf(\Pinga\Exception\PingaException::class, $e->getPrevious());
            self::assertSame('https://pinga.api.br/errors/validation', $e->getPrevious()->type);
        }
        self::assertCount(1, $this->history, '422 não é retentado');
    }

    public function test_transport_exception_nunca_leva_a_api_key(): void
    {
        // A API ecoando a chave no detail é o pior caso; erro de rede também passa por aqui.
        $this->fakeApi(
            new Response(401, ['Content-Type' => 'application/problem+json'], json_encode(['type' => 'about:blank', 'title' => 'Unauthorized', 'detail' => 'chave recusada'])),
        );

        try {
            Mail::to('ana@cliente.test')->send(new ReciboMail());
            self::fail('esperava TransportException');
        } catch (TransportException $e) {
            for ($t = $e; $t !== null; $t = $t->getPrevious()) {
                self::assertStringNotContainsString(self::API_KEY, $t->getMessage());
                if ($t instanceof TransportException) {
                    self::assertStringNotContainsString(self::API_KEY, $t->getDebug());
                }
            }
        }
    }
}
