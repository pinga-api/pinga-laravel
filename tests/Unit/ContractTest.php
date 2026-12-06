<?php

declare(strict_types=1);

namespace Pinga\Laravel\Tests\Unit;

/**
 * Gate do transporte × contrato: todo campo que o transporte manda em `POST /v1/emails` existe no
 * `SendEmailRequest` do `openapi-public.json`. Por padrão lê a cópia que vem com o SDK; com
 * PINGA_CONTRACT (caminho ou URL), lê o contrato publicado (workflow contract-drift).
 */
final class ContractTest extends TestCase
{
    /** Campos que o PingaTransport monta. Mudou o transporte, mude aqui. */
    private const TRANSPORT_FIELDS = ['from', 'to', 'subject', 'html', 'text', 'headers', 'category'];
    private const ADDRESS_FIELDS = ['address', 'name'];

    public function test_campos_do_transporte_existem_no_contrato(): void
    {
        $source = getenv('PINGA_CONTRACT') ?: dirname(__DIR__, 2) . '/vendor/pinga-api/pinga-php/openapi/openapi-public.json';
        $raw = @file_get_contents($source);
        self::assertIsString($raw, "Contrato ilegível: {$source}");
        $spec = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $op = $spec['paths']['/v1/emails']['post'] ?? null;
        self::assertIsArray($op, 'POST /v1/emails sumiu do contrato');
        self::assertSame('sendEmail', $op['operationId']);
        $headerParams = array_column(array_filter($op['parameters'] ?? [], static fn (array $p): bool => ($p['in'] ?? '') === 'header'), 'name');
        self::assertContains('Idempotency-Key', $headerParams);

        $schemas = $spec['components']['schemas'];
        $request = $schemas[self::refName($op['requestBody']['content']['application/json']['schema'])];
        foreach (self::TRANSPORT_FIELDS as $field) {
            self::assertArrayHasKey($field, $request['properties'], "SendEmailRequest não tem mais `{$field}`");
        }
        foreach (['from', 'to'] as $field) {
            $address = $schemas[self::refName($request['properties'][$field])]['properties'];
            foreach (self::ADDRESS_FIELDS as $sub) {
                self::assertArrayHasKey($sub, $address, "`{$field}.{$sub}` sumiu do contrato");
            }
        }
    }

    /** @param array<string, mixed> $schema */
    private static function refName(array $schema): string
    {
        $ref = $schema['$ref'] ?? null;
        foreach ($schema['oneOf'] ?? [] as $option) {
            $ref ??= $option['$ref'] ?? null;
        }
        self::assertIsString($ref);

        return substr($ref, strrpos($ref, '/') + 1);
    }
}
