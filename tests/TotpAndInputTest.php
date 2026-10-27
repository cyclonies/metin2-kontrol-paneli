<?php
declare(strict_types=1);

namespace Tests;

use M2\Http\ApiError;
use M2\Http\Input;
use M2\Totp;
use PHPUnit\Framework\TestCase;

final class TotpAndInputTest extends TestCase
{
    public function testTotpSecretAndGeneration(): void
    {
        $secret = Totp::newSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);

        $step = Totp::currentStep();
        $code = Totp::code($secret, $step);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        // Code verification succeeds for current step
        $verifiedStep = Totp::verify($secret, $code);
        $this->assertSame($step, $verifiedStep);

        // Replay protection: steps at or before lastStep should fail
        $this->assertNull(Totp::verify($secret, $code, $step));

        // Invalid code format should fail
        $this->assertNull(Totp::verify($secret, 'invalid'));
        $this->assertNull(Totp::verify($secret, '123'));
    }

    public function testInputStringValidation(): void
    {
        $input = new Input([
            'username' => ' admin_user ',
            'empty' => '',
            'toolong' => str_repeat('a', 300),
            'age' => 25,
            'is_active' => true,
        ]);

        $this->assertSame('admin_user', $input->str('username', 1, 30));
        $this->assertSame(25, $input->int('age'));
        $this->assertTrue($input->bool('is_active'));
    }

    public function testInputRejectsInvalidBounds(): void
    {
        $input = new Input([
            'username' => 'a',
            'too_long' => '12345678901',
        ]);

        $this->expectException(ApiError::class);
        $input->str('username', 3, 20);
    }
}
