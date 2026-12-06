<?php

declare(strict_types=1);

namespace Pinga\Laravel\Tests\Unit\Fixtures;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/** Um Mailable comum, escrito sem saber da Pinga. */
class ReciboMail extends Mailable
{
    /**
     * @param array<string, string> $textHeaders
     * @param list<string> $copias
     */
    public function __construct(
        public string $pedido = '123',
        public array $textHeaders = [],
        public ?string $messageId = null,
        public array $copias = [],
        public bool $withAttachment = false,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address('loja@acme.test', 'Loja Acme'),
            replyTo: [new Address('suporte@acme.test', 'Suporte')],
            subject: "Pedido {$this->pedido} confirmado",
            cc: $this->copias,
        );
    }

    public function content(): Content
    {
        return new Content(
            htmlString: "<p>Pedido <b>{$this->pedido}</b> confirmado</p>",
            text: 'recibo-texto',
            with: ['nome' => 'Ana', 'pedido' => $this->pedido],
        );
    }

    public function headers(): Headers
    {
        return new Headers(messageId: $this->messageId, text: $this->textHeaders);
    }

    public function attachments(): array
    {
        return $this->withAttachment ? [Attachment::fromData(fn () => 'conteúdo', 'nota.txt')] : [];
    }
}
