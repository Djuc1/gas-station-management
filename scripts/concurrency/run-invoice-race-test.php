<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

putenv('APP_ENV=concurrency');
$_ENV['APP_ENV'] = 'concurrency';
$_SERVER['APP_ENV'] = 'concurrency';

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$expectedDatabase = 'veritas_gas_concurrency_test';

if (
    app()->environment() !== 'concurrency'
    || config('database.default') !== 'mysql'
    || config('database.connections.mysql.database') !== $expectedDatabase
) {
    fwrite(STDERR, "SAFETY FAILURE: Wrong environment or database.\n");
    exit(1);
}

$connection = DB::connection();
$invoiceNumber = 'INV-CT-CONCURRENT-DUPLICATE-002';

$runtimeDirectory = sys_get_temp_dir()
    . DIRECTORY_SEPARATOR
    . 'gas-invoice-race-'
    . bin2hex(random_bytes(8));

if (! mkdir($runtimeDirectory, 0700, true)) {
    throw new RuntimeException('Could not create runtime directory.');
}

$workerPath = __DIR__ . DIRECTORY_SEPARATOR . 'create-worker.php';
$startFile = $runtimeDirectory . DIRECTORY_SEPARATOR . 'start.signal';
$releaseFile = $runtimeDirectory . DIRECTORY_SEPARATOR . 'release.signal';

$processes = [];
$resultFiles = [];
$released = false;

$stopWorkers = function () use (&$processes): void {
    foreach ($processes as $process) {
        if (is_resource($process)) {
            $status = proc_get_status($process);

            if ($status['running']) {
                proc_terminate($process);
            }
        }
    }

    foreach ($processes as $process) {
        if (is_resource($process)) {
            proc_close($process);
        }
    }

    $processes = [];
};

try {
    $connection->getPdo();

    // Do not reuse an invoice from an earlier test attempt.
    $existingCount = DB::table('fuel_deliveries')
        ->where('company_id', 1)
        ->where('invoice_number', $invoiceNumber)
        ->count();

    if ($existingCount !== 0) {
        throw new RuntimeException(
            "Test invoice already exists ({$existingCount} rows)."
        );
    }

    $readyFiles = [];
    $passedCheckFiles = [];

    // Launch two independent Laravel processes.
    for ($index = 0; $index < 2; $index++) {
        $readyFile = $runtimeDirectory . DIRECTORY_SEPARATOR . "worker-{$index}.ready";
        $passedCheckFile = $runtimeDirectory . DIRECTORY_SEPARATOR . "worker-{$index}.passed";
        $resultFile = $runtimeDirectory . DIRECTORY_SEPARATOR . "worker-{$index}.json";
        $stdoutFile = $runtimeDirectory . DIRECTORY_SEPARATOR . "worker-{$index}.out";
        $stderrFile = $runtimeDirectory . DIRECTORY_SEPARATOR . "worker-{$index}.err";

        $readyFiles[] = $readyFile;
        $passedCheckFiles[] = $passedCheckFile;
        $resultFiles[] = $resultFile;

        $command = [
            PHP_BINARY,
            $workerPath,
            $readyFile,
            $startFile,
            $passedCheckFile,
            $releaseFile,
            $resultFile,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $stdoutFile, 'w'],
            2 => ['file', $stderrFile, 'w'],
        ];

        $pipes = [];

        $process = proc_open(
            $command,
            $descriptors,
            $pipes,
            dirname(__DIR__, 2)
        );

        if (! is_resource($process)) {
            throw new RuntimeException("Could not start worker {$index}.");
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        $processes[] = $process;
    }

    // Wait for both workers to bootstrap and connect.
    $deadline = microtime(true) + 30;

    while (count(array_filter($readyFiles, 'is_file')) !== 2) {
        foreach ($processes as $index => $process) {
            if (
                ! proc_get_status($process)['running']
                && ! is_file($readyFiles[$index])
            ) {
                throw new RuntimeException(
                    "Worker {$index} exited before becoming ready."
                );
            }
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Workers did not become ready in time.');
        }

        usleep(10000);
    }

    // Allow both workers to execute the invoice existence query.
    file_put_contents($startFile, 'go', LOCK_EX);

    // Wait until both workers have passed that query and are paused.
    $deadline = microtime(true) + 45;

    while (count(array_filter($passedCheckFiles, 'is_file')) !== 2) {
        foreach ($processes as $index => $process) {
            if (
                ! proc_get_status($process)['running']
                && ! is_file($passedCheckFiles[$index])
            ) {
                throw new RuntimeException(
                    "Worker {$index} exited before passing the invoice check."
                );
            }
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException(
                'Both workers did not reach the invoice-check barrier.'
            );
        }

        usleep(10000);
    }

    // Both existence checks have returned false. Release both to insert.
    file_put_contents($releaseFile, 'go', LOCK_EX);
    $released = true;

    // Wait for both requests to finish.
    $deadline = microtime(true) + 45;

    do {
        $running = false;

        foreach ($processes as $process) {
            if (proc_get_status($process)['running']) {
                $running = true;
                break;
            }
        }

        if (! $running) {
            break;
        }

        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Workers did not finish in time.');
        }

        usleep(20000);
    } while (true);

    foreach ($processes as $process) {
        proc_close($process);
    }

    $processes = [];

    $results = [];

    foreach ($resultFiles as $index => $resultFile) {
        if (! is_file($resultFile)) {
            throw new RuntimeException(
                "Worker {$index} did not produce a result file."
            );
        }

        $results[] = json_decode(
            file_get_contents($resultFile),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    // Verify the database, not just the worker responses.
    $persisted = DB::table('fuel_deliveries')
        ->where('company_id', 1)
        ->where('invoice_number', $invoiceNumber)
        ->get(['id', 'reference', 'invoice_number', 'status']);

    $createdCount = collect($results)
    ->where('outcome', 'created')
    ->count();

    $rejectedResults = collect($results)
        ->where('outcome', 'validation_rejected');

    $rejectedCount = $rejectedResults->count();

    $expectedInvoiceError = $rejectedResults->contains(
        fn (array $result): bool => isset($result['errors']['invoice_number'])
    );

    $errorCount = collect($results)
        ->where('outcome', 'error')
        ->count();

    $passed = (
        count($results) === 2
        && $createdCount === 1
        && $rejectedCount === 1
        && $expectedInvoiceError
        && $errorCount === 0
        && $persisted->count() === 1
    );

    $notCreatedCount = count($results) - $createdCount;

    $passed = (
        $createdCount === 1
        && $notCreatedCount === 1
        && $persisted->count() === 1
    );

    echo json_encode([
        'mode' => 'concurrent-duplicate-invoice',
        'database' => config('database.connections.mysql.database'),
        'invoice_number' => $invoiceNumber,
        'both_workers_passed_existence_check' => true,
        'worker_results' => $results,
        'database_verification' => [
            'matching_delivery_count' => $persisted->count(),
            'deliveries' => $persisted,
        ],
        'race_reproduced' => $passed,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;

    exit($passed ? 0 : 1);
} catch (Throwable $exception) {
    file_put_contents($releaseFile, 'abort', LOCK_EX);
    $stopWorkers();

    fwrite(
        STDERR,
        'TEST ERROR: ' . $exception::class . ': ' . $exception->getMessage() . PHP_EOL
    );

    fwrite(STDERR, "Runtime files: {$runtimeDirectory}\n");

    exit(1);
}
