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
$failures = [];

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
            $m->invoke($instance);
            if ($expected = $instance->getExpectedException()) {
                throw new \RuntimeException("Expected exception '$expected' was not thrown.");
            }
            $passed++;
            echo "  \033[32m✔\033[0m {$testName}\n";
        } catch (\Throwable $e) {
            $expected = $instance->getExpectedException();
            if ($expected && ($e instanceof $expected || is_subclass_of($e, $expected))) {
                $passed++;
                echo "  \033[32m✔\033[0m {$testName} (caught expected " . basename(str_replace('\\', '/', get_class($e))) . ")\n";
            } else {
                $failed++;
                echo "  \033[31m✘\033[0m {$testName} - " . $e->getMessage() . "\n";
                $failures[] = "{$testName}: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine();
            }
        }
    }
}

echo "\n------------------------------------------\n";
echo "Tests: {$total}, Passed: {$passed}, Failed: {$failed}\n";

if ($failed > 0) {
    echo "\nFailures:\n";
    foreach ($failures as $f) {
        echo " - {$f}\n";
    }
    exit(1);
}

echo "\033[32mALL TESTS PASSED SUCCESSFULLY!\033[0m\n\n";
exit(0);
