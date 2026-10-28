<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';

\M2\Config::load(dirname(__DIR__) . '/app/config.php');

// Ensure all essential storage directories exist during tests
$storageBase = dirname(__DIR__) . '/storage';
foreach (['', '/tmp', '/logs', '/cache', '/sessions', '/avatars', '/backups'] as $sub) {
    $dir = $storageBase . $sub;
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
}

// Provide lightweight fallback when running without vendor-installed PHPUnit
if (!class_exists(\PHPUnit\Framework\TestCase::class)) {
    // Dynamic class alias or definition
    eval('
        namespace PHPUnit\Framework;
        class AssertionFailedError extends \RuntimeException {}
        abstract class TestCase {
            private ?string $expectedException = null;
            public function expectException(string $exception): void {
                $this->expectedException = $exception;
            }
            public function getExpectedException(): ?string {
                return $this->expectedException;
            }
            public static function assertTrue(mixed $condition, string $message = ""): void {
                if ($condition !== true) throw new AssertionFailedError($message ?: "Expected true");
            }
            public static function assertFalse(mixed $condition, string $message = ""): void {
                if ($condition !== false) throw new AssertionFailedError($message ?: "Expected false");
            }
            public static function assertEquals(mixed $expected, mixed $actual, string $message = ""): void {
                if ($expected != $actual) throw new AssertionFailedError($message ?: "Failed equality assertion");
            }
            public static function assertSame(mixed $expected, mixed $actual, string $message = ""): void {
                if ($expected !== $actual) throw new AssertionFailedError($message ?: "Failed identity assertion");
            }
            public static function assertNotSame(mixed $expected, mixed $actual, string $message = ""): void {
                if ($expected === $actual) throw new AssertionFailedError($message ?: "Failed non-identity assertion");
            }
            public static function assertNotEmpty(mixed $actual, string $message = ""): void {
                if (empty($actual)) throw new AssertionFailedError($message ?: "Value is empty");
            }
            public static function assertCount(int $expectedCount, \Countable|array $haystack, string $message = ""): void {
                if (count($haystack) !== $expectedCount) throw new AssertionFailedError($message ?: "Failed count assertion");
            }
            public static function assertArrayHasKey(string|int $key, array|\ArrayAccess $array, string $message = ""): void {
                if (!array_key_exists($key, (array) $array)) throw new AssertionFailedError($message ?: "Array does not have key \'$key\'");
            }
            public static function assertStringContainsString(string $needle, string $haystack, string $message = ""): void {
                if (!str_contains($haystack, $needle)) throw new AssertionFailedError($message ?: "String does not contain needle");
            }
            public static function assertStringNotContainsString(string $needle, string $haystack, string $message = ""): void {
                if (str_contains($haystack, $needle)) throw new AssertionFailedError($message ?: "String contains needle");
            }
            public static function assertMatchesRegularExpression(string $pattern, string $string, string $message = ""): void {
                if (!preg_match($pattern, $string)) throw new AssertionFailedError($message ?: "Pattern does not match");
            }
            public static function assertDoesNotMatchRegularExpression(string $pattern, string $string, string $message = ""): void {
                if (preg_match($pattern, $string)) throw new AssertionFailedError($message ?: "Pattern matches string");
            }
            public static function assertNotNull(mixed $actual, string $message = ""): void {
                if ($actual === null) throw new AssertionFailedError($message ?: "Value is null");
            }
            public static function assertNull(mixed $actual, string $message = ""): void {
                if ($actual !== null) throw new AssertionFailedError($message ?: "Value is not null");
            }
        }
    ');
}
