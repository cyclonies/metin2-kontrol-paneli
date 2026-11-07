<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

$testFiles = glob(__DIR__ . '/*Test.php');
if (!$testFiles) {
    echo "No test files found.\n";
    exit(1);
}

$total = 0;
$passed = 0;
$failed = 0;
$skipped = 0;
$blocked = 0;

$failures = [];
$skippedList = [];
$blockedList = [];

echo "\n--- Running Kontrol Merkezi Unit Tests ---\n\n";

foreach ($testFiles as $file) {
    require_once $file;
    $className = 'Tests\\' . basename($file, '.php');
    if (!class_exists($className)) {
        continue;
    }

    $ref = new ReflectionClass($className);
    $methods = $ref->getMethods(ReflectionMethod::IS_PUBLIC);

    foreach ($methods as $m) {
        if (!str_starts_with($m->getName(), 'test')) {
            continue;
        }

        $total++;
        $instance = new $className();
        $testName = basename($file) . '::' . $m->getName();

        try {
            if (method_exists($instance, 'setUp')) {
                $instance->setUp();
            }
            $m->invoke($instance);
            if ($expected = $instance->getExpectedException()) {
                throw new \RuntimeException("Expected exception '$expected' was not thrown.");
            }
            $passed++;
            echo "  \033[32m✔ [PASS]\033[0m {$testName}\n";
        } catch (\PHPUnit\Framework\SkippedTestError $e) {
            $skipped++;
            echo "  \033[33m⊘ [ATLANDI/SKIP]\033[0m {$testName} - " . $e->getMessage() . "\n";
            $skippedList[] = "{$testName}: " . $e->getMessage();
        } catch (\PHPUnit\Framework\BlockedTestError $e) {
            $blocked++;
            echo "  \033[35m⛔ [BLOCKED]\033[0m {$testName} - " . $e->getMessage() . "\n";
            $blockedList[] = "{$testName}: " . $e->getMessage();
        } catch (\Throwable $e) {
            $expected = $instance->getExpectedException();
            if ($expected && ($e instanceof $expected || is_subclass_of($e, $expected))) {
                $passed++;
                echo "  \033[32m✔ [PASS]\033[0m {$testName} (caught expected " . basename(str_replace('\\', '/', get_class($e))) . ")\n";
            } else {
                $failed++;
                echo "  \033[31m✘ [FAIL]\033[0m {$testName} - " . $e->getMessage() . "\n";
                $failures[] = "{$testName}: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine();
            }
        } finally {
            if (method_exists($instance, 'tearDown')) {
                try {
                    $instance->tearDown();
                } catch (\Throwable) {}
            }
        }
    }
}

echo "\n------------------------------------------\n";
echo "Tests: {$total}, Passed: {$passed}, Failed: {$failed}, Skipped (Atlandı): {$skipped}, Blocked: {$blocked}\n";

if ($skipped > 0) {
    echo "\nSkipped Tests (Atlandı):\n";
    foreach ($skippedList as $s) {
        echo " - {$s}\n";
    }
}

if ($blocked > 0) {
    echo "\nBlocked Tests:\n";
    foreach ($blockedList as $b) {
        echo " - {$b}\n";
    }
}

if ($failed > 0) {
    echo "\nFailures:\n";
    foreach ($failures as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}

echo "\033[32mALL ELIGIBLE TESTS COMPLETED SUCCESSFULLY!\033[0m\n\n";
exit(0);
