<?php

use App\Enums\AdminRole;
use App\Enums\AdminStatus;
use App\Exceptions\BusinessException;
use App\Models\Admin;
use App\Models\CustomerAddress;
use App\Models\DeliveryCoverageRequest;
use App\Models\DeliveryZone;
use App\Models\Setting;
use App\Models\User;
use App\Services\CoverageRequestService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Run only against an explicitly configured disposable MySQL database ending in _test.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::getDriverName() !== 'mysql' || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Configure a disposable MySQL database whose name ends in _test.');
}

if (($argv[1] ?? '') === 'worker') {
    try {
        echo "READY\n";
        flush();
        if ($argv[2] === 'submit') {
            [$request, $created] = app(CoverageRequestService::class)->submit(User::findOrFail($argv[3]), (int) $argv[4], 1, null, null);
            echo json_encode(['id' => $request->id, 'created' => $created]);
        } else {
            app(CoverageRequestService::class)->decide(Admin::findOrFail($argv[3]), (int) $argv[4], 'approved');
            echo json_encode(['result' => 'approved']);
        }
    } catch (BusinessException $exception) {
        echo json_encode(['result' => 'conflict', 'status' => $exception->statusCode()]);
    }
    exit;
}

function ensure(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function startWorker(string $action, int $firstId, int $secondId): array
{
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $action, (string) $firstId, (string) $secondId], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($process)) {
        throw new RuntimeException('Could not start worker.');
    }
    stream_set_timeout($pipes[1], 10);
    ensure(trim((string) fgets($pipes[1])) === 'READY', 'Worker did not reach the operation.');

    return [$process, $pipes];
}

function finishWorker($process, array $pipes): array
{
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    ensure(proc_close($process) === 0, 'Worker failed: '.$errors);

    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

$token = bin2hex(random_bytes(6));
$user = User::factory()->create(['phone' => '03'.substr((string) random_int(100000000, 999999999), 0, 9)]);
$admin = Admin::create(['name' => 'Test reviewer', 'email' => $token.'@example.test', 'password' => 'password', 'role' => AdminRole::Admin, 'status' => AdminStatus::Active]);
$address = CustomerAddress::create(['user_id' => $user->id, 'name' => 'Shop', 'phone' => '03001234567', 'address' => 'Test road', 'is_default' => true]);
$address->forceFill(['latitude' => 31.3, 'longitude' => 73.4, 'gps_accuracy_m' => 10, 'location_revision' => 1])->save();
DeliveryZone::create(['code' => 'concurrency-'.$token, 'name' => 'Test zone', 'status' => 'active', 'reviewed_at' => now(), 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [[[[73, 31], [73.1, 31], [73.1, 31.1], [73, 31.1], [73, 31]]]]]]);
Setting::query()->updateOrCreate(['key' => 'delivery_coverage_ready'], ['value' => '1', 'type' => 'boolean']);

DB::beginTransaction();
CustomerAddress::whereKey($address->id)->lockForUpdate()->firstOrFail();
[$worker, $pipes] = startWorker('submit', $user->id, $address->id);
usleep(500000);
ensure(proc_get_status($worker)['running'], 'Submission worker should wait for the address lock.');
[$first, $created] = app(CoverageRequestService::class)->submit($user, $address->id, 1, null, null);
ensure($created, 'First request was not created.');
DB::commit();
$second = finishWorker($worker, $pipes);
ensure($second['id'] === $first->id && $second['created'] === false, 'Concurrent submissions did not return the same request.');
ensure(DeliveryCoverageRequest::where('customer_address_id', $address->id)->count() === 1, 'Concurrent submissions created duplicates.');
echo "Concurrent submission: passed\n";

DB::beginTransaction();
$locked = CustomerAddress::whereKey($address->id)->lockForUpdate()->firstOrFail();
[$worker, $pipes] = startWorker('decide', $admin->id, $first->id);
usleep(500000);
ensure(proc_get_status($worker)['running'], 'Review worker should wait for the address lock.');
$locked->location_revision = 2;
$locked->save();
DB::commit();
$decision = finishWorker($worker, $pipes);
ensure(($decision['result'] ?? null) === 'conflict' && $decision['status'] === 409, 'Review of changed location should conflict.');
ensure($first->fresh()->status === 'pending', 'Stale request was unexpectedly approved.');
echo "Concurrent location change and review: passed\n";

[$next, $created] = app(CoverageRequestService::class)->submit($user, $address->id, 2, null, null);
ensure($created, 'Second revision request was not created.');
DB::beginTransaction();
CustomerAddress::whereKey($address->id)->lockForUpdate()->firstOrFail();
[$worker, $pipes] = startWorker('decide', $admin->id, $next->id);
usleep(500000);
ensure(proc_get_status($worker)['running'], 'Competing review should wait for the address lock.');
app(CoverageRequestService::class)->decide($admin, $next->id, 'rejected', 'Test rejection');
DB::commit();
$decision = finishWorker($worker, $pipes);
ensure(($decision['result'] ?? null) === 'conflict' && $decision['status'] === 409, 'Competing decision should conflict.');
ensure($next->fresh()->status === 'rejected', 'The first decision was overwritten.');
echo "Concurrent competing reviews: passed\n";
