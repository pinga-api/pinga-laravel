<?php

declare(strict_types=1);

namespace Pinga\Laravel\Transport;

use Pinga\Exception\PingaException;
use Pinga\Pinga;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Transporte de email do Laravel (`MAIL_MAILER=pinga`): converte a mensagem do Symfony Mailer no
 * corpo de `POST /v1/emails` e envia pelo SDK, que cuida de autenticação, retentativa e erros.
 *
 * Idempotência: um header `Idempotency-Key` na mensagem vira a chave da chamada e não é repassado.
 * Sem ele, a chave deriva do `Message-ID`. As retentativas automáticas do SDK reusam a mesma chave.
 *
 * O que a API não aceita (mais de um destinatário, Cc, Bcc, anexos) é recusado com erro explícito,
 * nunca descartado em silêncio.
 */
final class PingaTransport extends AbstractTransport
{
    public const IDEMPOTENCY_HEADER = 'Idempotency-Key';
    public const CATEGORY_HEADER = 'X-Pinga-Category';
    private const MAX_KEY_LENGTH = 255;

    /** Headers que o próprio corpo da requisição já representa, ou que a Pinga define. */
    private const STRUCTURAL_HEADERS = [
        'from', 'sender', 'to', 'cc', 'bcc', 'reply-to', 'subject', 'date', 'message-id',
        'mime-version', 'content-type', 'content-transfer-encoding', 'return-path',
    ];

    private ?Pinga $client = null;

    /** @param Pinga|\Closure(): Pinga $client */
    public function __construct(private readonly Pinga|\Closure $clientOrFactory)
    {
        parent::__construct();
    }

    public function __toString(): string
    {
        return 'pinga';
    }

    protected function doSend(SentMessage $message): void
    {
        try {
            $email = MessageConverter::toEmail($message->getOriginalMessage());
        } catch (\Throwable $e) {
            throw new TransportException('Pinga: mensagem não suportada; envie um Mailable ou Symfony Email.', 0, $e);
        }

        [$payload, $idempotencyKey] = $this->buildPayload($email, $message);

        try {
            $result = $this->client()->emails->send($payload, ['idempotency_key' => $idempotencyKey]);
        } catch (PingaException $e) {
            // A mensagem do SDK nunca carrega a API key nem headers da requisição.
            throw new TransportException('Pinga: ' . $e->getMessage(), $e->status, $e);
        }

        if (isset($result['delivery_id']) && is_string($result['delivery_id'])) {
            $message->setMessageId($result['delivery_id']);
        }
        $message->appendDebug(sprintf("Pinga: delivery %s, status %s\n", $result['delivery_id'] ?? '?', $result['status'] ?? '?'));
    }

    /**
     * @internal Público para teste. Monta o corpo de `POST /v1/emails` e a chave de idempotência.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    public function buildPayload(Email $email, SentMessage $message): array
    {
        $unsupported = [];
        if (count($email->getTo()) > 1) {
            $unsupported[] = 'mais de um destinatário em To';
        }
        if ($email->getCc() !== []) {
            $unsupported[] = 'Cc';
        }
        if ($email->getBcc() !== []) {
            $unsupported[] = 'Bcc';
        }
        if ($email->getAttachments() !== []) {
            $unsupported[] = 'anexos (inclusive imagens embutidas)';
        }
        if (count($email->getFrom()) > 1) {
            $unsupported[] = 'mais de um remetente em From';
        }
        if ($unsupported !== []) {
            throw new TransportException('Pinga: a API não aceita ' . implode(', ', $unsupported) . '. Envie uma mensagem por destinatário.');
        }

        $recipients = $message->getEnvelope()->getRecipients();
        if (count($recipients) !== 1) {
            throw new TransportException('Pinga: a mensagem precisa de exatamente um destinatário.');
        }
        $to = $recipients[0];
        foreach ($email->getTo() as $address) {
            if (strcasecmp($address->getAddress(), $to->getAddress()) === 0) {
                $to = $address; // mantém o nome de exibição do header To
            }
        }
        $from = $email->getFrom()[0] ?? $message->getEnvelope()->getSender();

        $payload = [
            'from' => self::address($from),
            'to' => self::address($to),
            'subject' => $email->getSubject() ?? '',
        ];
        $html = self::body($email->getHtmlBody());
        $text = self::body($email->getTextBody());
        if ($html !== null) {
            $payload['html'] = $html;
        }
        if ($text !== null) {
            $payload['text'] = $text;
        }

        $headers = [];
        $idempotencyKey = null;
        foreach ($email->getHeaders()->all() as $header) {
            $name = $header->getName();
            $lower = strtolower($name);
            if ($lower === strtolower(self::IDEMPOTENCY_HEADER)) {
                $idempotencyKey = trim($header->getBodyAsString());
                continue;
            }
            if ($lower === strtolower(self::CATEGORY_HEADER)) {
                $payload['category'] = trim($header->getBodyAsString());
                continue;
            }
            if (in_array($lower, self::STRUCTURAL_HEADERS, true)) {
                continue;
            }
            $headers[$name] = $header->getBodyAsString();
        }
        if ($email->getReplyTo() !== []) {
            $headers['Reply-To'] = implode(', ', array_map(static fn (Address $a): string => $a->toString(), $email->getReplyTo()));
        }
        if ($headers !== []) {
            $payload['headers'] = $headers;
        }

        if ($idempotencyKey === null || $idempotencyKey === '') {
            $messageId = $email->getHeaders()->has('Message-ID')
                ? $email->getHeaders()->get('Message-ID')->getBodyAsString()
                : $message->getMessageId();
            $idempotencyKey = 'msgid-' . hash('sha256', trim($messageId, " <>"));
        } elseif (strlen($idempotencyKey) > self::MAX_KEY_LENGTH) {
            throw new TransportException('Pinga: o header Idempotency-Key passa de ' . self::MAX_KEY_LENGTH . ' caracteres.');
        }

        return [$payload, $idempotencyKey];
    }

    private function client(): Pinga
    {
        if ($this->client === null) {
            $this->client = $this->clientOrFactory instanceof Pinga ? $this->clientOrFactory : ($this->clientOrFactory)();
        }

        return $this->client;
    }

    /** @return array{address: string, name?: string} */
    private static function address(Address $address): array
    {
        $out = ['address' => $address->getAddress()];
        if ($address->getName() !== '') {
            $out['name'] = $address->getName();
        }

        return $out;
    }

    /** @param resource|string|null $body */
    private static function body(mixed $body): ?string
    {
        if (is_resource($body)) {
            $body = stream_get_contents($body);
        }

        return is_string($body) && $body !== '' ? $body : null;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['transport' => 'pinga'];
    }
}
