<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\GuestProfile;
use App\Models\PaymentTransaction;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MySqlRoomConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Room allocation concurrency requires MySQL row locks.');
        }

        $database = DB::connection()->getDatabaseName();
        if (! preg_match('/(?:^|_)(?:test|testing)(?:_|$)/i', $database)) {
            throw new \RuntimeException('MySQL concurrency tests require an isolated database with a test suffix.');
        }

        Artisan::call('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql' && Schema::hasTable('bookings')) {
            $bookingIds = Booking::query()
                ->whereIn('source_id', ['B-CONCURRENCY-1', 'B-CONCURRENCY-2'])
                ->select('id');
            PaymentTransaction::query()->whereIn('booking_id', $bookingIds)->delete();
            Booking::query()->whereIn('source_id', ['B-CONCURRENCY-1', 'B-CONCURRENCY-2'])->delete();

            $userIds = User::query()
                ->whereIn('source_id', ['G-CONCURRENCY-1', 'G-CONCURRENCY-2'])
                ->select('id');
            GuestProfile::query()->whereIn('user_id', $userIds)->delete();
            User::query()->whereIn('source_id', ['G-CONCURRENCY-1', 'G-CONCURRENCY-2'])->delete();
            Room::query()->where('source_id', 'R-CONCURRENCY')->delete();
            RoomType::query()->where('source_id', 'RT-CONCURRENCY')->delete();
        }

        parent::tearDown();
    }

    public function test_overlapping_bookings_cannot_be_confirmed_for_the_same_room_concurrently(): void
    {
        $type = RoomType::query()->create([
            'source_id' => 'RT-CONCURRENCY',
            'name' => 'Concurrency Test Room',
            'rate_per_night' => 1000,
            'capacity' => 2,
        ]);
        Room::query()->create([
            'source_id' => 'R-CONCURRENCY',
            'room_number' => 'CONCURRENCY',
            'room_type_id' => $type->id,
            'floor' => 1,
            'status' => 'available',
        ]);

        $bookingIds = [];
        for ($index = 1; $index <= 2; $index++) {
            $user = User::query()->create([
                'source_id' => 'G-CONCURRENCY-'.$index,
                'role' => 'guest',
                'name' => 'Concurrency Guest '.$index,
                'email' => 'concurrency-'.$index.'@example.test',
                'password' => bcrypt('Password1'),
                'password_scheme' => 'laravel',
            ]);
            $profile = $user->guestProfile()->create([
                'guest_number' => 'G-CONCURRENCY-'.$index,
                'country' => 'Indonesia',
                'phone' => '+628123456789',
            ]);
            $booking = Booking::query()->create([
                'source_id' => 'B-CONCURRENCY-'.$index,
                'guest_profile_id' => $profile->id,
                'room_type_id' => $type->id,
                'check_in' => now()->addDays(5)->toDateString(),
                'check_out' => now()->addDays(7)->toDateString(),
                'guests' => 2,
                'status' => 'pending',
                'currency' => 'IDR',
                'total_amount' => 1000,
                'deposit_amount' => 300,
            ]);
            $booking->paymentTransactions()->create([
                'kind' => 'payment',
                'amount' => 300,
                'currency' => 'IDR',
                'method' => 'bank_transfer',
                'status' => 'recorded',
                'occurred_at' => now(),
            ]);
            $bookingIds[] = $booking->source_id;
        }

        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'res-room-lock-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $startFile = $directory.DIRECTORY_SEPARATOR.'start';
        $readyFiles = [
            $directory.DIRECTORY_SEPARATOR.'ready-1',
            $directory.DIRECTORY_SEPARATOR.'ready-2',
        ];
        $workerScript = <<<'PHP'
$root = getenv('RES_APP_ROOT');
$bookingId = getenv('RES_BOOKING_ID');
$ready = getenv('RES_READY_FILE');
$start = getenv('RES_START_FILE');
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
file_put_contents($ready, 'ready');
$deadline = microtime(true) + 10;
while (! file_exists($start) && microtime(true) < $deadline) {
    usleep(1000);
}
if (! file_exists($start)) {
    fwrite(STDERR, "Concurrency barrier timed out.\n");
    exit(2);
}
try {
    $booking = App\Models\Booking::query()->where('source_id', $bookingId)->firstOrFail();
    app(App\Services\HotelDomainService::class)->updateBooking($booking, [
        'status' => 'confirmed',
        'roomId' => 'R-CONCURRENCY',
    ]);
    echo "confirmed";
} catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
    if ($exception->getStatusCode() !== 409) {
        fwrite(STDERR, $exception->getMessage()."\n");
        exit(1);
    }
    echo "conflict";
}
PHP;
        $processes = [];

        try {
            foreach ($bookingIds as $index => $bookingId) {
                $process = new Process(
                    [PHP_BINARY, '-c', php_ini_loaded_file(), '-r', $workerScript],
                    base_path(),
                    [
                        'RES_APP_ROOT' => base_path(),
                        'RES_BOOKING_ID' => $bookingId,
                        'RES_READY_FILE' => $readyFiles[$index],
                        'RES_START_FILE' => $startFile,
                    ]
                );
                $process->start();
                $processes[] = $process;
            }

            $deadline = microtime(true) + 10;
            while ((! file_exists($readyFiles[0]) || ! file_exists($readyFiles[1])) && microtime(true) < $deadline) {
                usleep(10000);
            }
            $this->assertFileExists($readyFiles[0]);
            $this->assertFileExists($readyFiles[1]);
            touch($startFile);

            foreach ($processes as $process) {
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            }

            $outcomes = array_map(fn (Process $process) => $process->getOutput(), $processes);
            sort($outcomes);
            $this->assertSame(['confirmed', 'conflict'], $outcomes);
            $this->assertDatabaseCount('bookings', 2);
            $this->assertSame(
                1,
                Booking::query()->whereIn('status', ['confirmed', 'checked-in'])->count()
            );
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
            foreach (array_merge($readyFiles, [$startFile]) as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
            rmdir($directory);
        }
    }
}
