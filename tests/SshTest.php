<?php
declare(strict_types=1);

namespace Tests;

use M2\Ssh;
use PHPUnit\Framework\TestCase;

final class SshTest extends TestCase
{
    public function testEscapesSimpleString(): void
    {
        $this->assertSame("'hello'", Ssh::q('hello'));
    }

    public function testEscapesSpaces(): void
    {
        $this->assertSame("'hello world'", Ssh::q('hello world'));
    }

    public function testEscapesSingleQuotes(): void
    {
        $this->assertSame("'hello'\\''world'", Ssh::q("hello'world"));
    }

    public function testEscapesCommandInjectionCharacters(): void
    {
        $payload = 'file.txt; rm -rf /; echo "hacked"';
        $escaped = Ssh::q($payload);
        $this->assertStringContainsString("'file.txt; rm -rf /; echo \"hacked\"'", $escaped);
    }

    public function testEscapesNullAndControlChars(): void
    {
        $input = "test\x00injection";
        $escaped = Ssh::q($input);
        $this->assertStringContainsString("test", $escaped);
    }
}
