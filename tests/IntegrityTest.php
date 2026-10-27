<?php
declare(strict_types=1);

namespace Tests;

use M2\Brand;
use M2\Integrity;
use PHPUnit\Framework\TestCase;

final class IntegrityTest extends TestCase
{
    public function testGenerateManifestProducesValidStructure(): void
    {
        $manifest = Integrity::generateManifest();

        $this->assertEquals(Brand::VERSION, $manifest['version']);
        $this->assertNotEmpty($manifest['generated_at']);
        $this->assertTrue(is_array($manifest['files']));
        $this->assertTrue(count($manifest['files']) > 20);

        // Core files must be present
        $this->assertTrue(isset($manifest['files']['app/src/Db.php']));
        $this->assertTrue(isset($manifest['files']['app/src/Updater.php']));
        $this->assertTrue(isset($manifest['files']['app/bootstrap.php']));
        $this->assertTrue(isset($manifest['files']['index.php']));

        // Every hash must be 64-char hex SHA-256
        foreach ($manifest['files'] as $path => $hash) {
            $this->assertEquals(64, strlen($hash), "Hash for {$path} should be 64 chars");
            $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $hash);
        }
    }

    public function testIntegrityCheckValidatesCurrentFiles(): void
    {
        $check = Integrity::check();
        $this->assertTrue($check['ok'], 'Integrity check should be ok with fresh manifest');
        $this->assertEquals('valid', $check['status']);
        $this->assertCount(0, $check['modified']);
        $this->assertCount(0, $check['missing']);
    }

    public function testIntegrityCheckDetectsTamperedFile(): void
    {
        $manifestPath = dirname(__DIR__) . '/app/manifest.json';
        $originalContent = file_get_contents($manifestPath);

        try {
            // Fake a hash for Db.php
            $data = json_decode($originalContent, true);
            $data['files']['app/src/Db.php'] = str_repeat('a', 64);
            file_put_contents($manifestPath, json_encode($data));

            $check = Integrity::check();
            $this->assertFalse($check['ok']);
            $this->assertEquals('tampered', $check['status']);
            $this->assertStringContainsString('app/src/Db.php', implode(',', $check['modified']));
        } finally {
            file_put_contents($manifestPath, $originalContent);
        }
    }

    public function testIntegrityCheckDetectsMissingFile(): void
    {
        $manifestPath = dirname(__DIR__) . '/app/manifest.json';
        $originalContent = file_get_contents($manifestPath);

        try {
            // Add a non-existent file
            $data = json_decode($originalContent, true);
            $data['files']['app/src/NonExistentTestFile123.php'] = str_repeat('b', 64);
            file_put_contents($manifestPath, json_encode($data));

            $check = Integrity::check();
            $this->assertFalse($check['ok']);
            $this->assertEquals('tampered', $check['status']);
            $this->assertStringContainsString('app/src/NonExistentTestFile123.php', implode(',', $check['missing']));
        } finally {
            file_put_contents($manifestPath, $originalContent);
        }
    }
}
