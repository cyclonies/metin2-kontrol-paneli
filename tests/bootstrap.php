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
    eval('
        namespace PHPUnit\Framework;
        class AssertionFailedError extends \RuntimeException {}
        class SkippedTestError extends \RuntimeException {}
        class BlockedTestError extends \RuntimeException {}

        abstract class TestCase {
            private ?string $expectedException = null;
            public function expectException(string $exception): void {
                $this->expectedException = $exception;
            }
            public function getExpectedException(): ?string {
                return $this->expectedException;
            }
            public static function markTestSkipped(string $message = ""): void {
                throw new SkippedTestError($message ?: "Test skipped / Atlandı");
            }
            public static function markTestBlocked(string $message = ""): void {
                throw new BlockedTestError($message ?: "Test blocked / Engellendi");
            }
            public static function requireExtension(string $ext): void {
                if (!extension_loaded($ext)) {
                    self::markTestSkipped("Gerekli PHP eklentisi eksik: " . $ext);
                }
            }
            public static function requireClass(string $className): void {
                if (!class_exists($className)) {
                    self::markTestSkipped("Gerekli sınıf bulunamadı: " . $className);
                }
            }
            public static function requireEnvironment(string $key, string $desc = ""): void {
                if (empty(getenv($key))) {
                    self::markTestSkipped("Gerekli ortam değişkeni eksik: " . $key . ($desc ? " (" . $desc . ")" : ""));
                }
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
            public static function assertNotEquals(mixed $expected, mixed $actual, string $message = ""): void {
                if ($expected == $actual) throw new AssertionFailedError($message ?: "Failed inequality assertion");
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
            public static function assertEmpty(mixed $actual, string $message = ""): void {
                if (!empty($actual)) throw new AssertionFailedError($message ?: "Value is not empty");
            }
            public static function assertContains(mixed $needle, array $haystack, string $message = ""): void {
                if (!in_array($needle, $haystack, true)) throw new AssertionFailedError($message ?: "Array does not contain expected element");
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
            public static function assertGreaterThan(int|float $expected, int|float $actual, string $message = ""): void {
                if (!($actual > $expected)) throw new AssertionFailedError($message ?: "Failed asserting that $actual is greater than $expected");
            }
            public static function assertGreaterThanOrEqual(int|float $expected, int|float $actual, string $message = ""): void {
                if (!($actual >= $expected)) throw new AssertionFailedError($message ?: "Failed asserting that $actual is greater than or equal to $expected");
            }
            public static function assertIsArray(mixed $actual, string $message = ""): void {
                if (!is_array($actual)) throw new AssertionFailedError($message ?: "Failed asserting that value is an array");
            }
            public static function assertIsString(mixed $actual, string $message = ""): void {
                if (!is_string($actual)) throw new AssertionFailedError($message ?: "Failed asserting that value is a string");
            }
        }
    ');
}
