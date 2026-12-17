<?php

declare(strict_types=1);

namespace Pinga\Laravel\Rules;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Validation\ValidationRule;
use Pinga\EmailValidation;
use Pinga\Exception\PingaException;
use Pinga\Laravel\PingaClient;
use Psr\Log\LoggerInterface;

/**
 * Recusa endereço que a Pinga sabe que não recebe email (`POST /v1/emails/validate`): sintaxe
 * inválida, erro de digitação provável no domínio ou domínio sem MX.
 *
 *     ['email' => ['required', 'email', new DeliverableEmail]]
 *
 * - `undeliverable` falha, com a sugestão da API na mensagem quando houver;
 * - `unknown` passa: a Pinga não conseguiu confirmar, e a política da própria API é deixar passar;
 * - valor vazio ou que não é texto passa: isso é trabalho de `required` e `email`;
 * - erro da API (rede, timeout, 4xx/5xx) passa e vira um `warning` no log, só com o domínio. Com
 *   `->failOnError()` (ou `pinga.deliverable_email.fail_on_error`), falha com mensagem própria.
 */
final class DeliverableEmail implements ValidationRule
{
    private ?bool $failOnError = null;

    /** Falha a validação quando a API não responde, em vez de deixar passar. */
    public function failOnError(bool $failOnError = true): self
    {
        $this->failOnError = $failOnError;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || trim($value) === '') {
            return;
        }

        $container = Container::getInstance();
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $container->make('config');

        try {
            $validation = $container->make(PingaClient::class)->emails()->validate($value, [
                'timeout' => (float) $config->get('pinga.deliverable_email.timeout', 5),
            ]);
        } catch (PingaException $e) {
            $container->make(LoggerInterface::class)->warning('Pinga: não foi possível validar o e-mail.', [
                'domain' => self::domainOf($value),
                'status' => $e->status,
                'type' => $e->type,
                'trace_id' => $e->traceId,
            ]);
            if ($this->failOnError ?? (bool) $config->get('pinga.deliverable_email.fail_on_error', false)) {
                $fail('pinga::validation.deliverable_email_unavailable')->translate();
            }

            return;
        }

        if ($validation->result !== EmailValidation::RESULT_UNDELIVERABLE) {
            return;
        }
        if ($validation->suggestion !== null) {
            $fail('pinga::validation.deliverable_email_suggestion')->translate(['suggestion' => $validation->suggestion]);

            return;
        }
        $fail('pinga::validation.deliverable_email')->translate();
    }

    /** Só o domínio vai para o log: o endereço completo é dado pessoal. */
    private static function domainOf(string $email): ?string
    {
        $at = strrpos($email, '@');

        return $at === false ? null : strtolower(substr($email, $at + 1));
    }
}
