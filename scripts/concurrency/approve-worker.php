<?php

declare(strict_types=1);

use App\Models\FuelDelivery;
use App\Models\User;
use App\Services\FuelDeliveryService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

if ($argc !== 5) {
    fwrite(STDERR, "Usage: php approve-worker.php DELIVERY_ID READY_FILE START_FILE RESULT_FILE\n");
    exit(1);
}

$deliveryId = filter_var($argv[1], FILTER_VALIDATE_INT);
$readyFile = $argv[2];
$startFile = $argv[3];
$resultFile = $argv[4];

if (! $deliveryId || $deliveryId < 1) {
    fwrite(STDERR, "Invalid delivery ID.\n");
    exit(1);
}

putenv('APP_ENV=concurrency');
$_ENV['APP_ENV'] = 'concurrency';
$_SERVER['APP_ENV'] = 'concurrency';

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';

$app->make(Kernel::class)->bootstrap();

function writeResult(string $path, array $result): void
{
    file_put_contents(
        $path,
        json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        LOCK_EX
    );
}

try {
    $expectedDatabase = 'veritas_gas_concurrency_test';
    $actualDatabase = config('database.connections.mysql.database');

    if (
        app()->environment() !== 'concurrency'
        || $actualDatabase !== $expectedDatabase
        || config('database.default') !== 'mysql'
    ) {
        throw new RuntimeException(
            'Safety check failed. Worker refused to run against database: '
            . (string) $actualDatabase
        );
    }

    DB::connection()->getPdo();

    $manager = User::query()->findOrFail(1);
    $delivery = FuelDelivery::query()->findOrFail($deliveryId);

    if ($manager->status !== 'active') {
        throw new RuntimeException('Test manager is not active.');
    }

    file_put_contents($readyFile, 'ready', LOCK_EX);

    $deadline = microtime(true) + 30;

    while (! is_file($startFile)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for the start signal.');
        }

        usleep(10000);
    }

    $approvedDelivery = app(FuelDeliveryService::class)->approve(
        $delivery,
        $manager
    );

    writeResult($resultFile, [
        'outcome' => 'approved',
        'delivery_id' => $approvedDelivery->id,
        'status' => $approvedDelivery->status,
        'stock_movement_id' => $approvedDelivery->stockMovement?->id,
        'database' => $actualDatabase,
    ]);
} catch (ValidationException $exception) {
    writeResult($resultFile, [
        'outcome' => 'rejected',
        'delivery_id' => $deliveryId,
        'errors' => $exception->errors(),
        'database' => config('database.connections.mysql.database'),
    ]);
} catch (Throwable $exception) {
    writeResult($resultFile, [
        'outcome' => 'error',
        'delivery_id' => $deliveryId,
        'exception' => get_class($exception),
        'message' => $exception->getMessage(),
        'database' => config('database.connections.mysql.database'),
    ]);

    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
