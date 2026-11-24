<?php

use App\Models\User;
use App\Services\FuelDeliveryService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

[$script, $readyFile, $startFile, $passedCheckFile, $releaseFile, $resultFile] = $argv
    + [null, null, null, null, null, null];

function writeResult(string $path, array $result): void
{
    file_put_contents(
        $path,
        json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        LOCK_EX
    );
}

function waitForFile(string $path, int $timeoutSeconds = 45): void
{
    $deadline = microtime(true) + $timeoutSeconds;

    while (! file_exists($path)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException("Timed out waiting for coordination file: {$path}");
        }

        usleep(10000);
    }
}

try {
    if (! $readyFile || ! $startFile || ! $passedCheckFile || ! $releaseFile || ! $resultFile) {
        throw new InvalidArgumentException('Missing worker arguments.');
    }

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
        throw new RuntimeException('Worker database safety check failed.');
    }

    DB::connection()->getPdo();

    $manager = User::findOrFail(1);

    if ($manager->status !== 'active') {
        throw new RuntimeException('Concurrency test manager is not active.');
    }

    file_put_contents($readyFile, 'ready', LOCK_EX);
    waitForFile($startFile);

    $pausedAtInvoiceCheck = false;

    DB::listen(function (QueryExecuted $query) use (
        &$pausedAtInvoiceCheck,
        $passedCheckFile,
        $releaseFile
    ): void {
        if ($pausedAtInvoiceCheck) {
            return;
        }

        $sql = strtolower(ltrim($query->sql));

        $isInvoiceExistenceCheck =
            str_starts_with($sql, 'select exists')
            && str_contains($sql, 'fuel_deliveries')
            && str_contains($sql, 'company_id')
            && str_contains($sql, 'invoice_number');

        if (! $isInvoiceExistenceCheck) {
            return;
        }

        $pausedAtInvoiceCheck = true;

        file_put_contents($passedCheckFile, 'passed', LOCK_EX);

        // Hold this request here until both workers have passed the same check.
        waitForFile($releaseFile);
    });

    $invoiceNumber = 'INV-CT-CONCURRENT-DUPLICATE-002';

    $delivery = app(FuelDeliveryService::class)->createPending([
        'station_id' => 1,
        'supplier_id' => 1,
        'storage_tank_id' => 1,
        'fuel_product_id' => 1,
        'invoice_number' => $invoiceNumber,
        'quantity_litres' => '10.000',
        'unit_price' => '1000.00',
        'delivered_at' => now()->toDateTimeString(),
        'notes' => 'Concurrent duplicate invoice test',
    ], $manager);

    if (! $pausedAtInvoiceCheck) {
        throw new RuntimeException('The invoice existence query was not intercepted.');
    }

    writeResult($resultFile, [
        'outcome' => 'created',
        'delivery_id' => $delivery->id,
        'invoice_number' => $delivery->invoice_number,
        'database' => config('database.connections.mysql.database'),
    ]);

    exit(0);
} catch (ValidationException $exception) {
    writeResult($resultFile, [
        'outcome' => 'validation_rejected',
        'errors' => $exception->errors(),
        'database' => config('database.connections.mysql.database') ?? null,
    ]);

    exit(0);
} catch (Throwable $exception) {
    $result = [
        'outcome' => 'error',
        'exception' => get_class($exception),
        'message' => $exception->getMessage(),
        'database' => config('database.connections.mysql.database') ?? null,
    ];

    if (property_exists($exception, 'errorInfo')) {
        $result['error_info'] = $exception->errorInfo;
    }

    if ($exception instanceof PDOException) {
        $result['pdo_error_info'] = $exception->errorInfo;
    }

    writeResult($resultFile, $result);

    fwrite(STDERR, $exception::class . ': ' . $exception->getMessage() . PHP_EOL);

    exit(1);
}
