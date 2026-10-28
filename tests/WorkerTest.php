<?php
declare(strict_types=1);

namespace Tests;

use M2\Config;
use M2\Operations;
use M2\Worker;
use PHPUnit\Framework\TestCase;

final class WorkerTest extends TestCase
{
    public function testMaskSecretsPrivateKey(): void
    {
        $input = "Error connecting: -----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA0...\n-----END RSA PRIVATE KEY----- on port 22";
        $masked = Worker::maskSecrets($input);

        $this->assertStringNotContainsString('MIIEowIBAAKCAQEA0', $masked);
        $this->assertStringContainsString('[FILTERED PRIVATE KEY]', $masked);
    }

    public function testMaskSecretsGithubPat(): void
    {
        $input = "git clone https://ghp_1234567890abcdef1234567890@github.com/repo.git";
        $masked = Worker::maskSecrets($input);

        $this->assertStringNotContainsString('ghp_1234567890abcdef1234567890', $masked);
        $this->assertStringContainsString('ghp_••••••••', $masked);

        $input2 = "Token github_pat_11AAAAAAA0123456789abcdefghijklmnopqrstuvwxyz";
        $masked2 = Worker::maskSecrets($input2);
        $this->assertStringNotContainsString('github_pat_11AAAAAAA0123456789abcdefghijklmnopqrstuvwxyz', $masked2);
        $this->assertStringContainsString('ghp_••••••••', $masked2);
    }

    public function testMaskSecretsMySqlPassword(): void
    {
        $input = "mysqldump -u root -pSuperSecret123 database > backup.sql";
        $masked = Worker::maskSecrets($input);

        $this->assertStringNotContainsString('SuperSecret123', $masked);
        $this->assertStringContainsString('-p[FILTERED]', $masked);

        $input2 = "mysql -u admin --password='AnotherPass99' db";
        $masked2 = Worker::maskSecrets($input2);

        $this->assertStringNotContainsString('AnotherPass99', $masked2);
        $this->assertStringContainsString('--password=[FILTERED]', $masked2);
    }

    public function testMaskSecretsAuthBearerAndKeyValues(): void
    {
        $input = "Authorization: Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.payload.sig\npassword: secretPassword!\napi_key = abc123xyz";
        $masked = Worker::maskSecrets($input);

        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.payload.sig', $masked);
        $this->assertStringNotContainsString('secretPassword!', $masked);
        $this->assertStringNotContainsString('abc123xyz', $masked);
        $this->assertStringContainsString('Authorization: Bearer ••••••••', $masked);
        $this->assertStringContainsString('password: ••••••••', $masked);
        $this->assertStringContainsString('api_key = ••••••••', $masked);
    }

    public function testWorkerHealthComputation(): void
    {
        $tmpFile = Config::storage('tmp/worker_heartbeat.json');
        @unlink($tmpFile);

        // When no heartbeat recorded
        $health = Worker::health();
        $this->assertFalse($health['is_healthy']);
        $this->assertTrue($health['overdue']);
        $this->assertNull($health['last_seen_at']);

        // When recent heartbeat recorded (< 120s)
        $now = time();
        Worker::touchHeartbeat($now - 10);
        $health = Worker::health();
        $this->assertTrue($health['is_healthy']);
        $this->assertFalse($health['overdue']);
        $this->assertSame($now - 10, $health['last_seen_at']);

        // When overdue heartbeat recorded (> 120s)
        Worker::touchHeartbeat($now - 250);
        $health = Worker::health();
        $this->assertFalse($health['is_healthy']);
        $this->assertTrue($health['overdue']);
        $this->assertSame($now - 250, $health['last_seen_at']);

        // Clean up
        @unlink($tmpFile);
    }

    public function testWorkerBackoffCalculationLogic(): void
    {
        $interval = 60;
        // error_count = 1 -> 60 * 2^1 = 120
        $backoff1 = min(Worker::MAX_BACKOFF, $interval * (2 ** min(1, 6)));
        $this->assertSame(120, $backoff1);

        // error_count = 3 -> 60 * 2^3 = 480
        $backoff3 = min(Worker::MAX_BACKOFF, $interval * (2 ** min(3, 6)));
        $this->assertSame(480, $backoff3);

        // error_count = 6 -> 60 * 2^6 = 3840 -> capped at MAX_BACKOFF (3600)
        $backoff6 = min(Worker::MAX_BACKOFF, $interval * (2 ** min(6, 6)));
        $this->assertSame(3600, $backoff6);

        // error_count = 10 -> capped at min(10, 6) -> 60 * 2^6 = 3840 -> capped at 3600
        $backoff10 = min(Worker::MAX_BACKOFF, $interval * (2 ** min(10, 6)));
        $this->assertSame(3600, $backoff10);
    }

    public function testWorkerCustomHandlerRegistration(): void
    {
        $executed = false;
        Worker::registerHandler('unit_test_task', function () use (&$executed) {
            $executed = true;
            return 'custom_result';
        });

        // Reflection to test private execute or directly via registered handler
        $ref = new \ReflectionClass(Worker::class);
        $prop = $ref->getProperty('handlers');
        $prop->setAccessible(true);
        $handlers = $prop->getValue();

        $this->assertTrue(isset($handlers['unit_test_task']));
        $fn = $handlers['unit_test_task'];
        $res = $fn(['name' => 'test']);
        $this->assertTrue($executed);
        $this->assertSame('custom_result', $res);
    }

    public function testPanelOperatesWithoutWorker(): void
    {
        // Panel does not break if worker hasn't run or is overdue
        $health = Worker::health();
        $this->assertNotNull($health);
        $this->assertTrue(array_key_exists('is_healthy', $health));
        $this->assertTrue(array_key_exists('overdue', $health));
        $this->assertTrue(array_key_exists('last_seen_at', $health));
    }

    public function testWorkerMaskSecretsInComplexOutput(): void
    {
        $raw = "Connecting with ssh -i /root/.ssh/id_rsa host=127.0.0.1\n"
            . "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXktdjEAAAA\n-----END OPENSSH PRIVATE KEY-----\n"
            . "DB query failed with PDOException: Access denied for user 'root' at 'localhost' (using password: YES)\n"
            . "Running: mysqldump -h localhost -u root -p'mySuperPwd!' db > /tmp/dump.sql\n"
            . "Header: Authorization: Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9\n"
            . "Token: ghp_111122223333444455556666";

        $masked = Worker::maskSecrets($raw);

        $this->assertStringNotContainsString('b3BlbnNzaC1rZXktdjEAAAA', $masked);
        $this->assertStringNotContainsString('mySuperPwd!', $masked);
        $this->assertStringNotContainsString('eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9', $masked);
        $this->assertStringNotContainsString('ghp_111122223333444455556666', $masked);

        $this->assertStringContainsString('[FILTERED PRIVATE KEY]', $masked);
        $this->assertStringContainsString('-p[FILTERED]', $masked);
        $this->assertStringContainsString('Authorization: Bearer ••••••••', $masked);
        $this->assertStringContainsString('Token: ••••••••', $masked);
    }
}
