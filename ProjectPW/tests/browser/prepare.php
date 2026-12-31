<?php

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! app()->environment('testing')) {
    throw new RuntimeException('Browser test preparation is restricted to the testing environment.');
}

$database = Illuminate\Support\Facades\DB::connection()->getDatabaseName();
if (! preg_match('/(?:^|_)(?:test|testing)(?:_|$)/i', $database)) {
    throw new RuntimeException('Browser tests require an isolated database with a test suffix.');
}

Illuminate\Support\Facades\Artisan::call('migrate:fresh', ['--force' => true]);

$admin = App\Models\User::query()->create([
    'source_id' => 'ADM-E2E',
    'role' => 'admin',
    'name' => 'Browser Test Admin',
    'email' => 'browser-admin@example.test',
    'password' => Illuminate\Support\Facades\Hash::make('BrowserPass1!'),
    'password_scheme' => 'laravel',
]);
$admin->adminProfile()->create(['admin_number' => 'ADM-E2E']);

$roomType = App\Models\RoomType::query()->create([
    'source_id' => 'RT-E2E',
    'name' => 'Browser Test Room',
    'description' => 'A room for automated browser tests.',
    'rate_per_night' => 150,
    'capacity' => 2,
    'bed_type' => 'Queen',
    'smoking_allowed' => false,
    'sofa' => false,
    'amenities' => [],
    'meal_plan' => 'No meals',
]);

App\Models\Room::query()->create([
    'source_id' => 'R-E2E',
    'room_number' => 'E2E',
    'room_type_id' => $roomType->id,
    'floor' => 1,
    'status' => 'available',
]);
