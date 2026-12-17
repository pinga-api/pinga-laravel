# pinga-laravel

Integração Laravel oficial da [Pinga](https://pinga.api.br), API de email transacional:

- **Transporte de email** (`MAIL_MAILER=pinga`): seus Mailables e `Mail::send` continuam iguais, só a entrega passa pela Pinga.
- **Regra de validação `DeliverableEmail`**: recusa no cadastro o endereço que não recebe email.
- **Facade `Pinga`** e injeção do cliente do SDK [`pinga-api/pinga-php`](https://github.com/pinga-api/pinga-php).
- Service provider com auto-discovery e config publicável.

Requer **PHP 8.2+** e **Laravel 12 ou 13** (as versões com suporte em dezembro de 2026; o Laravel 13 pede PHP 8.3+).

Segurança: veja a [postura pós-quântica da Pinga](https://docs.pinga.api.br/seguranca-pos-quantica).

## Instalação

```bash
composer require pinga-api/pinga-laravel
```

No `.env`:

```dotenv
MAIL_MAILER=pinga
PINGA_API_KEY=pg_live_...
MAIL_FROM_ADDRESS=no-reply@suaempresa.com.br   # remetente de um domínio verificado na Pinga
MAIL_FROM_NAME="Sua Empresa"
```

Pronto. Não precisa editar `config/mail.php`: o pacote registra o mailer `pinga` quando ele não existe lá.
Se quiser declarar explicitamente, use `'pinga' => ['transport' => 'pinga']` em `mailers`.

Opcional, para ajustar timeout, retentativas ou base URL:

```bash
php artisan vendor:publish --tag=pinga-config
```

| Variável | Padrão | Para quê |
|---|---|---|
| `PINGA_API_KEY` | — | Chave da API. Obrigatória no primeiro envio, não na subida da aplicação |
| `PINGA_BASE_URL` | `https://api.pinga.api.br` | Só para stack local ou de testes |
| `PINGA_TIMEOUT` | `30` | Segundos por tentativa |
| `PINGA_MAX_RETRIES` | `2` | Retentativas automáticas (429, 5xx, erro de rede) |
| `PINGA_DELIVERABLE_EMAIL_FAIL_ON_ERROR` | `false` | Regra `DeliverableEmail` falha quando a API não responde |
| `PINGA_DELIVERABLE_EMAIL_TIMEOUT` | `5` | Segundos da chamada de validação da regra |

Validação no primeiro uso: a chave precisa ser texto ASCII visível (sem espaço nem quebra de linha) e
`PINGA_BASE_URL` precisa ser `https://` (`http://` só em `localhost`, `127.0.0.1` ou `[::1]`), sem
credenciais, query ou fragmento. A mensagem de erro nunca mostra a chave.

> **`php artisan config:cache`** grava os valores do config, inclusive `PINGA_API_KEY`, em texto
> puro em `bootstrap/cache/config.php`. Trate esse arquivo como segredo: fora do controle de versão,
> fora de artefatos públicos e com permissão restrita no servidor.

## Primeiro envio

```php
use Illuminate\Support\Facades\Mail;

Mail::raw('Seu pedido 123 foi confirmado.', function ($message) {
    $message->to('ana@cliente.com.br', 'Ana')->subject('Pedido confirmado');
});

// ou um Mailable que você já tem:
Mail::to($pedido->cliente->email)->send(new PedidoConfirmado($pedido));
```

Filas (`->queue()`), eventos `MessageSent` e `Mail::fake()` funcionam como sempre. Depois do envio,
`SentMessage::getMessageId()` devolve o `delivery_id` da Pinga, para acompanhar a entrega com
`Pinga::deliveries()->get($id)`.

## Idempotência

Toda chamada leva uma `Idempotency-Key`, e as retentativas automáticas reusam a mesma: uma falha de
rede não vira email duplicado.

- **Recomendado:** defina a chave no Mailable, derivada do seu domínio. O header é usado como chave e **não** vai no email.

  ```php
  use Illuminate\Mail\Mailables\Headers;

  public function headers(): Headers
  {
      return new Headers(text: ['Idempotency-Key' => "pedido-{$this->pedido->id}-confirmacao"]);
  }
  ```

- **Sem o header**, a chave deriva do `Message-ID` da mensagem (`msgid-<sha256>`). O Laravel gera um
  `Message-ID` novo a cada tentativa de envio, então um job de fila que roda de novo gera outra chave.
  Para que a retentativa da fila também seja idempotente, use `Idempotency-Key` (ou um `messageId`
  fixo em `Headers`).

A API guarda a chave por 24 horas. Mesma chave com corpo diferente é recusada (422).

## O que o transporte manda

| Mailable / Symfony Email | `POST /v1/emails` |
|---|---|
| `from` (um endereço) | `from` |
| `to` (um destinatário) | `to` |
| `subject` | `subject` |
| HTML e texto | `html`, `text` |
| `replyTo` | header `Reply-To` |
| headers próprios (`X-...`) | `headers` (até 20) |
| header `X-Pinga-Category` | `category` (não vai no email) |
| header `Idempotency-Key` | header da requisição (não vai no email) |

### Não suportado

A API envia uma mensagem para **um** destinatário por chamada e não recebe anexos. O transporte recusa,
com `TransportException` e sem chamar a API (nada é descartado em silêncio):

- mais de um destinatário em `to`, e qualquer `cc` ou `bcc`: envie uma mensagem por destinatário;
- anexos, inclusive imagens embutidas (`embed`): use links para os arquivos;
- mais de um `from`.

Headers de endereçamento e identidade (`Sender`, `Return-Path`, `List-Unsubscribe`, `Resent-*`,
`X-SES-*`) são da Pinga: a API recusa com 422, que chega como `TransportException` com o detalhe.
O descadastro (`List-Unsubscribe`) é gerenciado pela Pinga.

## Erros

Falhas viram `Symfony\Component\Mailer\Exception\TransportException`, como em qualquer transporte do
Laravel. A causa original fica em `getPrevious()`: um `Pinga\Exception\PingaException` com `type`
(campo estável para lógica), `status`, `traceId`, `errors` e `variableErrors`. A API key nunca aparece
em mensagem de erro, log ou `dump()`.

## Validar e-mail no cadastro

A regra `DeliverableEmail` consulta `POST /v1/emails/validate`, com as mesmas regras que o envio
aplica (sintaxe, erro de digitação provável no domínio, domínio sem MX), sem enviar nem gravar nada:

```php
use Pinga\Laravel\Rules\DeliverableEmail;

$request->validate([
    'email' => ['required', 'email', new DeliverableEmail],
]);
```

| Resposta da API | Regra |
|---|---|
| `deliverable` | passa |
| `undeliverable` | falha; com sugestão, a mensagem diz "Você quis dizer ana@gmail.com?" |
| `unknown` (a Pinga não conseguiu confirmar) | passa, como o envio também faria |
| valor vazio ou que não é texto | passa sem chamar a API: deixe com `required` e `email` |
| erro da API (rede, timeout, 4xx/5xx) | passa e registra um `warning` no log, só com o domínio do endereço |

Para falhar quando a API não responde, use `(new DeliverableEmail)->failOnError()` ou
`PINGA_DELIVERABLE_EMAIL_FAIL_ON_ERROR=true`. A chamada tem timeout próprio,
`PINGA_DELIVERABLE_EMAIL_TIMEOUT` (padrão 5 segundos), e não é retentada.

As mensagens vêm em pt_BR e en (`pinga::validation.*`). Para mudar o texto:

```bash
php artisan vendor:publish --tag=pinga-lang
```

O resultado completo, sem a regra, sai da facade: `Pinga::emails()->validate('ana@gmial.com')`
devolve um `Pinga\EmailValidation` com `result`, `reason` e `suggestion`.

## Facade e o SDK completo

```php
use Pinga\Laravel\Facades\Pinga;

$resultado = Pinga::emails()->send([
    'template' => ['slug' => 'boas-vindas'],
    'recipient' => ['email' => 'ana@cliente.com.br', 'name' => 'Ana'],
    'variables' => ['nome' => 'Ana'],
], ['idempotency_key' => "cadastro-{$user->id}-boas-vindas"]);

foreach (Pinga::deliveries()->list(['status' => 'bounced']) as $delivery) {
    // paginação automática
}
```

`Pinga::client()` devolve o `Pinga\Pinga` do SDK, que também pode ser injetado pelo container.
Webhooks, templates, supressões e o resto: veja o README do
[`pinga-api/pinga-php`](https://github.com/pinga-api/pinga-php).

## Desenvolvimento

```bash
composer install
composer test    # testes unitários (Orchestra Testbench) e gate transporte × contrato
```

O gate (`tests/Unit/ContractTest.php`) confere que todo campo mandado pelo transporte existe em
`SendEmailRequest` no `openapi-public.json` do SDK. O workflow `contract-drift` roda o mesmo gate
todo dia útil contra o contrato publicado.

Smoke contra uma API de verdade, parametrizado por base URL (pulado sem `PINGA_SMOKE_BASE_URL`):

```bash
# stack de E2E local do monorepo (API em http://localhost:8080)
PINGA_SMOKE_BASE_URL=http://localhost:8080 PINGA_SMOKE_PROVISION=1 composer smoke
```

### Dependência do SDK

O pacote depende de `"pinga-api/pinga-php": "^0.2"` (a versão com `emails->validate()`), resolvido do Packagist. O workflow `release`
recusa release se a constraint voltar a apontar para um branch (`dev-*`).

## Licença

MIT
