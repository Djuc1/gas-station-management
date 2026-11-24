<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if ($argc !== 2 || ! in_array($argv[1], ['same-delivery', 'tank-capacity'], true)) {
    fwrite(STDERR, "Usage: php run-concurrency-test.php same-delivery|tank-capacity\n");
    exit(1);
}

$mode = $argv[1];

putenv('APP_ENV=concurrency');
$_ENV['APP_ENV'] = 'concurrency';
$_SERVER['APP_ENV'] = 'concurrency';

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';

$app->make(Kernel::class)->bootstrap();

$expectedDatabase = 'veritas_gas_concurrency_test';

if (
    app()->environment() !== 'concurrency'
    || config('database.connections.mysql.database') !== $expectedDatabase
    || config('database.default') !== 'mysql'
) {
    fwrite(STDERR, "SAFETY FAILURE: Wrong application environment or database.\n");
    exit(1);
}

$connection = DB::connection();

$workerIds = $mode === 'same-delivery' ? [1, 1] : [2, 3];
$lockTable = $mode === 'same-delivery' ? 'fuel_deliveries' : 'storage_tanks';
$lockId = $mode === 'same-delivery' ? 1 : 2;

$runtimeDirectory = sys_get_temp_dir()
    . DIRECTORY_SEPARATOR
    . 'gas-concurrency-'
    . bin2hex(random_bytes(8));

if (! mkdir($runtimeDirectory, 0700, true)) {
    throw new RuntimeException('Could not create the runtime directory.');
}

$processes = [];
$streams = [];
$released = false;

$stopWorkers = function () use (&$processes, &$streams): void {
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

    foreach ($streams as $stream) {
        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    $processes = [];
    $streams = [];
};

try {
    $connection->getPdo();
    $connection->beginTransaction();

    // Hold the row that both approval workers must acquire.
    $lockedRow = $connection->table($lockTable)
        ->where('id', $lockId)
        ->lockForUpdate()
        ->first();

    if (! $lockedRow) {
        throw new RuntimeException('Could not acquire the intended test lock.');
    }

    $transaction = $connection->selectOne(
        'SELECT trx_id FROM information_schema.INNODB_TRX
         WHERE trx_mysql_thread_id = CONNECTION_ID()'
    );

    if (! $transaction || ! $transaction->trx_id) {
        throw new RuntimeException('Could not identify the blocking transaction.');
    }

    $blockingTransactionId = $transaction->trx_id;

    $workerPath = __DIR__ . DIRECTORY_SEPARATOR . 'approve-worker.php';
    $readyFiles = [];
    $resultFiles = [];
    $startFile = $runtimeDirectory . DIRECTORY_SEPARATOR . 'start.signal';

    // Start two genuinely independent PHP processes.
    foreach ($workerIds as $index => $deliveryId) {
        $readyFile = $runtimeDirectory . DIRECTORY_SEPARATOR . "worker-{$index}.ready";
        $resultFile = $runtimeDirectory . DIRECTORY_SEPARATOR . "worker-{$index}.json";
        $stdoutFile = $runtimeDirectory . DIRECTORY_SEPARATOR . "worker-{$index}.out";
        $stderrFile = $runtimeDirectory . DIRECTORY_SEPARATOR . "worker-{$index}.err";

        $readyFiles[] = $readyFile;
        $resultFiles[] = $resultFile;

        $command = [
            PHP_BINARY,
            $workerPath,
            (string) $deliveryId,
            $readyFile,
            $startFile,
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

    // Wait until both workers have bootstrapped and connected.
    $readyDeadline = microtime(true) + 20;

    while (count(array_filter($readyFiles, 'is_file')) !== 2) {
        foreach ($processes as $index => $process) {
            $status = proc_get_status($process);

            if (! $status['running'] && ! is_file($readyFiles[$index])) {
                throw new RuntimeException(
                    "Worker {$index} exited before becoming ready."
                );
            }
        }

        if (microtime(true) >= $readyDeadline) {
            throw new RuntimeException('Workers did not become ready in time.');
        }

        usleep(10000);
    }

    // Both workers may now attempt their real approval operation.
    file_put_contents($startFile, 'go', LOCK_EX);

    // Wait until MariaDB confirms that both workers are blocked
    // by this coordinator's transaction.
    $waitDeadline = microtime(true) + 20;
    $observedWaits = 0;

    do {
        $wait = $connection->selectOne(
            'SELECT COUNT(*) AS total
             FROM information_schema.INNODB_LOCK_WAITS
             WHERE blocking_trx_id = ?',
            [$blockingTransactionId]
        );

        $observedWaits = (int) ($wait->total ?? 0);

        if ($observedWaits >= 2) {
            break;
        }

        if (microtime(true) >= $waitDeadline) {
            throw new RuntimeException(
                "Expected two lock waits, but observed {$observedWaits}."
            );
        }

        usleep(20000);
    } while (true);

    // The test has now established actual lock contention.
    $connection->commit();
    $released = true;

    // Wait for both approval operations to finish.
    $completionDeadline = microtime(true) + 30;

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

        if (microtime(true) >= $completionDeadline) {
            throw new RuntimeException('Approval workers did not finish in time.');
        }

        usleep(20000);
    } while (true);

    foreach ($processes as $process) {
        proc_close($process);
    }

    $processes = [];

    foreach ($streams as $stream) {
        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    $streams = [];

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

    // Verify the persisted state, not just the worker responses.
    if ($mode === 'same-delivery') {
        $delivery = DB::table('fuel_deliveries')->where('id', 1)->first();
        $tank = DB::table('storage_tanks')->where('id', 1)->first();

        $movementCount = DB::table('fuel_stock_movements')
            ->where('fuel_delivery_id', 1)
            ->count();

        $passed = (
            collect($results)->where('outcome', 'approved')->count() === 1
            && collect($results)->where('outcome', 'rejected')->count() === 1
            && $delivery->status === 'approved'
            && $movementCount === 1
            && (float) $tank->current_quantity_litres === 950.0
        );

        $verification = [
            'delivery_status' => $delivery->status,
            'stock_movement_count' => $movementCount,
            'tank_stock_litres' => $tank->current_quantity_litres,
        ];
    } else {
        $deliveries = DB::table('fuel_deliveries')
            ->whereIn('id', [2, 3])
            ->orderBy('id')
            ->get(['id', 'status']);

        $movementCount = DB::table('fuel_stock_movements')
            ->whereIn('fuel_delivery_id', [2, 3])
            ->count();

        $tank = DB::table('storage_tanks')->where('id', 2)->first();

        $passed = (
            collect($results)->where('outcome', 'approved')->count() === 1
            && collect($results)->where('outcome', 'rejected')->count() === 1
            && $deliveries->where('status', 'approved')->count() === 1
            && $deliveries->where('status', 'pending')->count() === 1
            && $movementCount === 1
            && (float) $tank->current_quantity_litres === 975.0
        );

        $verification = [
            'delivery_statuses' => $deliveries,
            'stock_movement_count' => $movementCount,
            'tank_stock_litres' => $tank->current_quantity_litres,
        ];
    }

    echo json_encode([
        'mode' => $mode,
        'database' => $expectedDatabase,
        'blocking_transaction' => $blockingTransactionId,
        'confirmed_lock_waits' => $observedWaits,
        'worker_results' => $results,
        'database_verification' => $verification,
        'passed' => $passed,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;

    exit($passed ? 0 : 1);
} catch (Throwable $exception) {
    if (! $released && $connection->transactionLevel() > 0) {
        $connection->rollBack();
    }

    $stopWorkers();

    fwrite(STDERR, 'TEST ERROR: ' . $exception->getMessage() . PHP_EOL);
    fwrite(STDERR, 'Runtime files: ' . $runtimeDirectory . PHP_EOL);

    exit(1);
}
