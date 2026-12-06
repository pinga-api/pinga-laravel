<?php

declare(strict_types=1);

namespace Pinga\Laravel\Tests\Unit;

final class AppMailerConfigTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('mail.mailers.pinga', ['transport' => 'pinga', 'extra' => true]);
    }

    public function test_mailer_declarado_pela_aplicacao_e_respeitado(): void
    {
        self::assertSame(['transport' => 'pinga', 'extra' => true], config('mail.mailers.pinga'));
    }
}
