<?php

namespace Tests\Feature;

use App\Mail\BookingNotification;
use App\Models\Booking;
use App\Models\JwtToken;
use App\Models\Offer;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HotelApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => str_repeat('test-signing-key-', 3)]);
    }

    public function test_cors_preflight_allows_the_configured_frontend_origin(): void
    {
        config(['cors.allowed_origins' => [
            'http://localhost:165',
            'https://hotel.example.com',
        ]]);

        $response = $this->options('/api/rooms', [], [
            'Origin' => 'https://hotel.example.com',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'authorization,content-type',
        ]);

        $response->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'https://hotel.example.com');
        $allowedMethods = strtoupper($response->headers->get('Access-Control-Allow-Methods', ''));
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->assertStringContainsString($method, $allowedMethods);
        }
        $this->assertStringContainsString(
            'authorization',
            strtolower($response->headers->get('Access-Control-Allow-Headers', ''))
        );
        $this->assertStringContainsString(
            'content-type',
            strtolower($response->headers->get('Access-Control-Allow-Headers', ''))
        );

        $this->options('/api/rooms', [], [
            'Origin' => 'https://unlisted.example.com',
            'Access-Control-Request-Method' => 'POST',
        ])->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_admin_image_upload_uses_public_storage_and_returns_a_compatible_path(): void
    {
        Storage::fake('public');
        $token = $this->jwtToken($this->admin());

        $response = $this->call('POST', '/api/uploads/image', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'CONTENT_TYPE' => 'image/jpeg',
            'HTTP_ACCEPT' => 'application/json',
        ], "\xff\xd8\xff");

        $response->assertCreated();
        $imagePath = $response->json('imagePath');
        $this->assertStringStartsWith('./Storage/Assets/', $imagePath);
        Storage::disk('public')->assertExists('assets/'.basename($imagePath));
    }

    public function test_admin_routes_preserve_occupied_room_status_and_require_admin_authentication(): void
    {
        $type = $this->roomType();
        Room::query()->create([
            'source_id' => 'R-101',
            'room_number' => '101',
            'room_type_id' => $type->id,
            'floor' => 1,
            'status' => 'occupied',
        ]);
        $admin = $this->admin();
        $token = $this->jwtToken($admin);

        $this->getJson('/api/offers')->assertOk();
        $this->getJson('/api/rooms')->assertUnauthorized();
        $this->withToken($token)->getJson('/api/rooms')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'R-101')
            ->assertJsonPath('data.0.status', 'occupied')
            ->assertJsonPath('per_page', 25);
        $this->withToken($token)->getJson('/api/auth/admin-session')
            ->assertOk()
            ->assertJsonPath('adminNumber', 'ADM-001');
        $this->withToken($token)->getJson('/api/offers?admin=true')->assertOk();
    }

    public function test_admin_booking_room_and_guest_collections_are_paginated(): void
    {
        $type = $this->roomType();
        $guestOne = $this->guest('G-PAGE-1', 'page-one@example.test');
        $guestTwo = $this->guest('G-PAGE-2', 'page-two@example.test');
        $checkIn = now('UTC')->addDays(5)->toDateString();
        $checkOut = now('UTC')->addDays(7)->toDateString();

        foreach ([$guestOne, $guestTwo] as $index => $guest) {
            Booking::query()->create([
                'source_id' => 'B-PAGE-'.($index + 1),
                'guest_profile_id' => $guest->guestProfile->id,
                'room_type_id' => $type->id,
                'check_in' => $checkIn,
                'check_out' => $checkOut,
                'guests' => 2,
                'status' => 'pending',
                'base_amount' => 360,
                'total_amount' => 396,
            ]);
        }
        $this->availableRoom($type, 'R-PAGE-1');
        $this->availableRoom($type, 'R-PAGE-2');
        $token = $this->jwtToken($this->admin());

        foreach (['/api/bookings', '/api/rooms', '/api/guests'] as $endpoint) {
            $this->withToken($token)->getJson($endpoint.'?page=2&per_page=1')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('current_page', 2)
                ->assertJsonPath('last_page', 2)
                ->assertJsonPath('per_page', 1)
                ->assertJsonPath('total', 2);
        }

        $this->withToken($token)->getJson('/api/bookings?per_page=101')->assertStatus(400);
    }

    public function test_api_rejects_malformed_and_tampered_jwt_signatures(): void
    {
        $token = $this->jwtToken($this->admin());
        $parts = explode('.', $token);

        $this->assertCount(3, $parts);
        $this->withToken('not.a.jwt')->getJson('/api/auth/admin-session')->assertUnauthorized();
        $this->withToken($parts[0].'.'.$parts[1].'.'.str_repeat('A', strlen($parts[2])))
            ->getJson('/api/auth/admin-session')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Token is invalid.');
    }

    public function test_login_alias_returns_bearer_jwt_fields(): void
    {
        $admin = $this->admin();

        $response = $this->postJson('/api/login', [
            'email' => $admin->email,
            'password' => 'Password1',
        ])->assertOk()
            ->assertJsonPath('token_type', 'bearer');

        $token = $response->json('access_token');
        $this->assertIsString($token);
        $this->assertCount(3, explode('.', $token));
        $this->assertSame($token, $response->json('token'));
        $this->withToken($token)->getJson('/api/auth/admin-session')->assertOk();
    }

    public function test_login_alias_rejects_an_unknown_account_and_wrong_password(): void
    {
        $admin = $this->admin();

        $this->postJson('/api/login', [
            'email' => $admin->email,
            'password' => 'WrongPassword1',
        ])->assertUnauthorized();
        $this->postJson('/api/login', [
            'email' => 'missing@example.test',
            'password' => 'Password1',
        ])->assertUnauthorized();
    }

    public function test_program_crud_requires_a_valid_jwt(): void
    {
        $this->getJson('/api/programs')->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
        $this->withToken('invalid')->getJson('/api/programs')->assertUnauthorized()
            ->assertJsonPath('message', 'Token is invalid.');

        $guest = User::query()->create([
            'source_id' => 'G-PROGRAM-TEST',
            'role' => 'guest',
            'name' => 'Program Guest',
            'email' => 'program-guest@example.test',
            'password' => Hash::make('Password1'),
            'password_scheme' => 'laravel',
        ]);
        $guest->guestProfile()->create([
            'guest_number' => 'G-100',
            'country' => 'Indonesia',
            'phone' => '+628123456789',
        ]);
        $guestToken = $this->jwtToken($guest);
        $this->withToken($guestToken)->getJson('/api/programs')->assertUnauthorized()
            ->assertJsonPath('error', 'An administrator must log in to access this data.');
        $this->withToken($guestToken)->postJson('/api/programs', [
            'name' => 'Guest Program',
        ])->assertUnauthorized();

        $admin = $this->admin();
        $login = $this->postJson('/api/login', [
            'email' => $admin->email,
            'password' => 'Password1',
        ])->assertOk();
        $token = $login->json('access_token');
        $this->withToken($token)->getJson('/api/programs')->assertOk()
            ->assertJsonPath('data', []);

        $created = $this->withToken($token)->postJson('/api/programs', [
            'name' => 'Program A',
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Program A');
        $programId = $created->json('data.id');
        $this->assertDatabaseHas('programs', ['id' => $programId, 'name' => 'Program A']);

        $this->withToken($token)->getJson('/api/programs')->assertOk()
            ->assertJsonPath('data.0.id', $programId);
        $this->withToken($token)->putJson('/api/programs/'.$programId, [
            'name' => 'Program B',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Program B');
        $this->withToken($token)->patchJson('/api/programs/'.$programId, [
            'name' => 'Program C',
        ])->assertOk()
            ->assertJsonPath('data.name', 'Program C');
        $this->withToken($token)->deleteJson('/api/programs/'.$programId)->assertOk()
            ->assertJsonPath('message', 'Program deleted.');
        $this->assertDatabaseMissing('programs', ['id' => $programId]);
    }

    public function test_guest_can_create_a_pending_booking_with_source_compatible_shape(): void
    {
        Mail::fake();
        $type = $this->roomType();
        $this->availableRoom($type, 'R-100');
        $guest = User::query()->create([
            'source_id' => 'G-100',
            'role' => 'guest',
            'name' => 'Guest One',
            'email' => 'guest@example.test',
            'password' => Hash::make('Password1'),
            'password_scheme' => 'laravel',
        ]);
        $profile = $guest->guestProfile()->create([
            'guest_number' => 'G-100',
            'country' => 'Indonesia',
            'phone' => '+628123456789',
        ]);
        $token = $this->jwtToken($guest);
        $checkIn = now('UTC')->addDays(5)->toDateString();
        $checkOut = now('UTC')->addDays(7)->toDateString();

        $this->withToken($token)->postJson('/api/auth/guest-bookings', [
            'roomTypeId' => $type->source_id,
            'checkIn' => $checkIn,
            'checkOut' => $checkOut,
            'guests' => 2,
        ])->assertCreated()
            ->assertJsonPath('booking.status', 'pending')
            ->assertJsonPath('booking.roomType', 'Lake View Room')
            ->assertJsonPath('booking.currency', 'IDR')
            ->assertJsonPath('booking.baseAmount', 360)
            ->assertJsonPath('booking.taxRate', 10)
            ->assertJsonPath('booking.taxAmount', 36)
            ->assertJsonPath('booking.depositAmount', 119)
            ->assertJsonPath('booking.totalAmount', 396);

        $this->assertDatabaseHas('bookings', [
            'guest_profile_id' => $profile->id,
            'status' => 'pending',
            'room_id' => null,
            'currency' => 'IDR',
            'tax_amount' => 36,
        ]);
        Mail::assertQueued(BookingNotification::class);
    }

    public function test_availability_quote_includes_actual_inventory_and_tax_snapshot(): void
    {
        $type = $this->roomType();
        $this->availableRoom($type, 'R-QUOTE');
        $checkIn = now('UTC')->addDays(5)->toDateString();
        $checkOut = now('UTC')->addDays(7)->toDateString();

        $this->getJson('/api/availability?'.http_build_query([
            'roomTypeId' => $type->source_id,
            'checkIn' => $checkIn,
            'checkOut' => $checkOut,
            'guests' => 2,
        ]))->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('roomsAvailable', 1)
            ->assertJsonPath('nights', 2)
            ->assertJsonPath('subtotal', 360)
            ->assertJsonPath('taxAmount', 36)
            ->assertJsonPath('totalAmount', 396);
    }

    public function test_booking_creation_is_idempotent_for_a_retried_request(): void
    {
        Mail::fake();
        $type = $this->roomType();
        $this->availableRoom($type, 'R-IDEMP');
        $guest = $this->guest('G-IDEMP', 'idempotency@example.test');
        $token = $this->jwtToken($guest);
        $payload = [
            'roomTypeId' => $type->source_id,
            'checkIn' => now('UTC')->addDays(5)->toDateString(),
            'checkOut' => now('UTC')->addDays(7)->toDateString(),
            'guests' => 2,
        ];

        $first = $this->withToken($token)->withHeader('Idempotency-Key', 'booking-request-123')
            ->postJson('/api/auth/guest-bookings', $payload)->assertCreated();
        $retry = $this->withToken($token)->withHeader('Idempotency-Key', 'booking-request-123')
            ->postJson('/api/auth/guest-bookings', $payload)->assertOk();

        $this->assertSame($first->json('booking.id'), $retry->json('booking.id'));
        $this->assertDatabaseCount('bookings', 1);
        Mail::assertQueued(BookingNotification::class, 1);
    }

    public function test_guest_booking_requires_an_available_room_for_the_requested_dates(): void
    {
        $type = $this->roomType();
        $guest = $this->guest('G-AVAIL', 'availability@example.test');
        $token = $this->jwtToken($guest);
        $checkIn = now('UTC')->addDays(5)->toDateString();
        $checkOut = now('UTC')->addDays(7)->toDateString();

        $this->withToken($token)->postJson('/api/auth/guest-bookings', [
            'roomTypeId' => $type->source_id,
            'checkIn' => $checkIn,
            'checkOut' => $checkOut,
            'guests' => 2,
        ])->assertStatus(409)
            ->assertJsonPath('message', 'No rooms of this type are available for the selected dates.');

        $room = $this->availableRoom($type, 'R-AVAIL');
        $otherGuest = $this->guest('G-OTHER', 'other@example.test');
        Booking::query()->create([
            'source_id' => 'B-OVERLAP',
            'guest_profile_id' => $otherGuest->guestProfile->id,
            'room_type_id' => $type->id,
            'room_id' => $room->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guests' => 2,
            'status' => 'confirmed',
            'base_amount' => 360,
            'total_amount' => 360,
        ]);

        $this->withToken($token)->postJson('/api/auth/guest-bookings', [
            'roomTypeId' => $type->source_id,
            'checkIn' => $checkIn,
            'checkOut' => $checkOut,
            'guests' => 2,
        ])->assertStatus(409);

        $this->assertDatabaseMissing('bookings', [
            'guest_profile_id' => $guest->guestProfile->id,
            'check_in' => $checkIn,
        ]);
    }

    public function test_guest_can_edit_pending_booking_and_cancel_a_future_booking(): void
    {
        Mail::fake();
        $type = $this->roomType();
        $otherType = RoomType::query()->create([
            'source_id' => 'RT-02',
            'name' => 'Garden Room',
            'rate_per_night' => 200,
            'capacity' => 3,
        ]);
        $this->availableRoom($type, 'R-101');
        $this->availableRoom($otherType, 'R-102');
        $guest = $this->guest('G-EDIT', 'edit@example.test');
        $token = $this->jwtToken($guest);
        $checkIn = now('UTC')->addDays(5)->toDateString();
        $checkOut = now('UTC')->addDays(7)->toDateString();
        Booking::query()->create([
            'source_id' => 'B-EDIT',
            'guest_profile_id' => $guest->guestProfile->id,
            'room_type_id' => $type->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guests' => 2,
            'status' => 'pending',
            'base_amount' => 360,
            'total_amount' => 360,
        ]);

        $newCheckIn = now('UTC')->addDays(8)->toDateString();
        $newCheckOut = now('UTC')->addDays(11)->toDateString();
        $this->withToken($token)->patchJson('/api/auth/guest-bookings/B-EDIT', [
            'roomTypeId' => $otherType->source_id,
            'checkIn' => $newCheckIn,
            'checkOut' => $newCheckOut,
            'guests' => 3,
        ])->assertOk()
            ->assertJsonPath('booking.roomTypeId', $otherType->source_id)
            ->assertJsonPath('booking.totalAmount', 660)
            ->assertJsonPath('booking.paymentStatus', 'unpaid')
            ->assertJsonPath('booking.paymentMethod', null);

        $this->withToken($token)->deleteJson('/api/auth/guest-bookings/B-EDIT')
            ->assertOk()
            ->assertJsonPath('booking.status', 'cancelled');

        $this->assertDatabaseHas('bookings', [
            'source_id' => 'B-EDIT',
            'status' => 'cancelled',
            'check_in' => $newCheckIn,
            'check_out' => $newCheckOut,
        ]);

        $confirmedRoom = $this->availableRoom($type, 'R-CONF');
        Booking::query()->create([
            'source_id' => 'B-CONF',
            'guest_profile_id' => $guest->guestProfile->id,
            'room_type_id' => $type->id,
            'room_id' => $confirmedRoom->id,
            'check_in' => now('UTC')->addDays(14)->toDateString(),
            'check_out' => now('UTC')->addDays(16)->toDateString(),
            'guests' => 2,
            'status' => 'confirmed',
            'base_amount' => 360,
            'total_amount' => 360,
        ]);
        $this->withToken($token)->patchJson('/api/auth/guest-bookings/B-CONF', [
            'roomTypeId' => $type->source_id,
            'checkIn' => now('UTC')->addDays(15)->toDateString(),
            'checkOut' => now('UTC')->addDays(17)->toDateString(),
            'guests' => 2,
        ])->assertStatus(409);
        $this->withToken($token)->deleteJson('/api/auth/guest-bookings/B-CONF')
            ->assertOk()
            ->assertJsonPath('booking.status', 'cancelled');

        Mail::assertQueued(BookingNotification::class, 3);
    }

    public function test_guest_cannot_edit_another_guests_booking(): void
    {
        $guest = $this->guest('G-OWNER', 'owner@example.test');
        $otherGuest = $this->guest('G-NOT-OWNER', 'not-owner@example.test');
        $type = $this->roomType();
        Booking::query()->create([
            'source_id' => 'B-PRIVATE',
            'guest_profile_id' => $otherGuest->guestProfile->id,
            'room_type_id' => $type->id,
            'check_in' => now('UTC')->addDays(5)->toDateString(),
            'check_out' => now('UTC')->addDays(7)->toDateString(),
            'guests' => 2,
            'status' => 'pending',
            'base_amount' => 360,
            'total_amount' => 360,
        ]);

        $this->withToken($this->jwtToken($guest))
            ->deleteJson('/api/auth/guest-bookings/B-PRIVATE')
            ->assertNotFound();

        $this->assertDatabaseHas('bookings', ['source_id' => 'B-PRIVATE', 'status' => 'pending']);
    }

    public function test_guest_can_revise_or_cancel_a_pending_request_after_its_original_check_in_date(): void
    {
        Mail::fake();
        $type = $this->roomType();
        $this->availableRoom($type, 'R-PAST-PENDING');
        $guest = $this->guest('G-PAST-PENDING', 'past-pending@example.test');
        $token = $this->jwtToken($guest);
        $pastCheckIn = now('UTC')->subDays(3)->toDateString();
        $pastCheckOut = now('UTC')->subDays(1)->toDateString();

        Booking::query()->create([
            'source_id' => 'B-PAST-EDIT',
            'guest_profile_id' => $guest->guestProfile->id,
            'room_type_id' => $type->id,
            'check_in' => $pastCheckIn,
            'check_out' => $pastCheckOut,
            'guests' => 2,
            'status' => 'pending',
            'base_amount' => 360,
            'total_amount' => 360,
        ]);
        Booking::query()->create([
            'source_id' => 'B-PAST-CANCEL',
            'guest_profile_id' => $guest->guestProfile->id,
            'room_type_id' => $type->id,
            'check_in' => $pastCheckIn,
            'check_out' => $pastCheckOut,
            'guests' => 2,
            'status' => 'pending',
            'base_amount' => 360,
            'total_amount' => 360,
        ]);

        $this->withToken($token)->patchJson('/api/auth/guest-bookings/B-PAST-EDIT', [
            'roomTypeId' => $type->source_id,
            'checkIn' => now('UTC')->addDays(5)->toDateString(),
            'checkOut' => now('UTC')->addDays(7)->toDateString(),
            'guests' => 2,
        ])->assertOk()
            ->assertJsonPath('booking.status', 'pending');

        $this->withToken($token)->deleteJson('/api/auth/guest-bookings/B-PAST-CANCEL')
            ->assertOk()
            ->assertJsonPath('booking.status', 'cancelled');
    }

    public function test_admin_can_record_an_offline_payment_and_queue_a_mail_notice(): void
    {
        Mail::fake();
        $guest = $this->guest('G-PAY', 'payment@example.test');
        $type = $this->roomType();
        $room = $this->availableRoom($type, 'R-PAY');
        $booking = Booking::query()->create([
            'source_id' => 'B-PAY',
            'guest_profile_id' => $guest->guestProfile->id,
            'room_type_id' => $type->id,
            'room_id' => $room->id,
            'check_in' => now('UTC')->addDays(5)->toDateString(),
            'check_out' => now('UTC')->addDays(7)->toDateString(),
            'guests' => 2,
            'status' => 'confirmed',
            'base_amount' => 360,
            'total_amount' => 360,
        ]);
        $admin = $this->admin();
        $adminToken = $this->jwtToken($admin);

        $this->withToken($adminToken)->patchJson('/api/bookings/B-PAY', [
            'paymentStatus' => 'paid',
            'paymentMethod' => 'bank_transfer',
        ])->assertOk()
            ->assertJsonPath('paymentStatus', 'paid')
            ->assertJsonPath('paymentMethod', 'bank_transfer');

        $this->assertDatabaseHas('bookings', [
            'id' => $booking->id,
            'payment_status' => 'paid',
            'payment_method' => 'bank_transfer',
        ]);
        Mail::assertQueued(BookingNotification::class, function (BookingNotification $mail): bool {
            return $mail->tries === 3 && $mail->backoff === [60, 300];
        });
    }

    public function test_deposit_is_required_before_confirmation_and_refunds_are_ledger_events(): void
    {
        Mail::fake();
        $guest = $this->guest('G-LEDGER', 'ledger@example.test');
        $type = $this->roomType();
        $room = $this->availableRoom($type, 'R-LEDGER');
        $booking = Booking::query()->create([
            'source_id' => 'B-LEDGER',
            'guest_profile_id' => $guest->guestProfile->id,
            'room_type_id' => $type->id,
            'room_id' => $room->id,
            'check_in' => now('UTC')->addDays(5)->toDateString(),
            'check_out' => now('UTC')->addDays(7)->toDateString(),
            'guests' => 2,
            'status' => 'pending',
            'currency' => 'IDR',
            'base_amount' => 1000,
            'total_amount' => 1000,
            'deposit_amount' => 300,
        ]);
        $admin = $this->admin();
        $adminToken = $this->jwtToken($admin);

        $this->withToken($adminToken)->patchJson('/api/bookings/B-LEDGER', [
            'status' => 'confirmed',
            'roomId' => $room->source_id,
        ])->assertStatus(409);

        $this->withToken($adminToken)->patchJson('/api/bookings/B-LEDGER', [
            'paymentStatus' => 'paid',
            'paymentAmount' => 300,
            'paymentMethod' => 'bank_transfer',
        ], ['Idempotency-Key' => 'deposit-ledger-1'])->assertOk()
            ->assertJsonPath('paymentStatus', 'partial');
        $this->withToken($adminToken)->patchJson('/api/bookings/B-LEDGER', [
            'status' => 'confirmed',
            'roomId' => $room->source_id,
        ])->assertOk()
            ->assertJsonPath('status', 'confirmed');

        $this->withToken($this->jwtToken($guest))->deleteJson('/api/auth/guest-bookings/B-LEDGER')
            ->assertOk()
            ->assertJsonPath('booking.paymentStatus', 'refund_pending');
        $this->assertDatabaseHas('payment_transactions', [
            'booking_id' => $booking->id,
            'kind' => 'refund',
            'status' => 'pending',
            'amount' => 300,
        ]);

        $this->withToken($adminToken)->postJson('/api/bookings/B-LEDGER/refunds', [
            'amount' => 300,
            'method' => 'bank_transfer',
        ], ['Idempotency-Key' => 'refund-ledger-1'])->assertOk()
            ->assertJsonPath('paymentStatus', 'refunded');
        $this->assertDatabaseHas('payment_transactions', [
            'booking_id' => $booking->id,
            'kind' => 'refund',
            'status' => 'recorded',
            'amount' => 300,
            'recorded_by' => $admin->id,
        ]);
    }

    public function test_confirmed_booking_cannot_be_cancelled_after_the_h_minus_two_cutoff(): void
    {
        $guest = $this->guest('G-CUTOFF', 'cutoff@example.test');
        $type = $this->roomType();
        $room = $this->availableRoom($type, 'R-CUTOFF');
        Booking::query()->create([
            'source_id' => 'B-CUTOFF',
            'guest_profile_id' => $guest->guestProfile->id,
            'room_type_id' => $type->id,
            'room_id' => $room->id,
            'check_in' => now('UTC')->addDay()->toDateString(),
            'check_out' => now('UTC')->addDays(3)->toDateString(),
            'guests' => 2,
            'status' => 'confirmed',
            'base_amount' => 360,
            'total_amount' => 360,
        ]);

        $this->withToken($this->jwtToken($guest))->deleteJson('/api/auth/guest-bookings/B-CUTOFF')
            ->assertStatus(409)
            ->assertJsonPath('message', 'The free cancellation deadline has passed. Contact the hotel to ask about your booking.');
        $this->assertDatabaseHas('bookings', ['source_id' => 'B-CUTOFF', 'status' => 'confirmed']);
    }

    public function test_password_reset_revokes_every_token_for_the_account(): void
    {
        $admin = $this->admin();
        $token = $this->jwtToken($admin);
        $secondToken = $this->jwtToken($admin);

        $this->postJson('/api/auth/reset-password', [
            'email' => $admin->email,
            'password' => 'NewPassword2',
            'confirmPassword' => 'NewPassword2',
        ])->assertOk();

        $this->withToken($token)->getJson('/api/auth/admin-session')->assertUnauthorized();
        $this->withToken($secondToken)->getJson('/api/auth/admin-session')->assertUnauthorized();
        $this->assertSame(0, JwtToken::query()->where('user_id', $admin->id)->count());
    }

    public function test_registration_and_logout_use_same_origin_bearer_authentication(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'New Guest',
            'email' => 'new-guest@example.test',
            'countryCode' => 'US',
            'phoneCountryCode' => 'US',
            'phone' => '4155552671',
            'password' => 'Password1',
            'confirmPassword' => 'Password1',
        ])->assertCreated()
            ->assertJsonPath('email', 'new-guest@example.test');

        $login = $this->postJson('/api/auth/login', [
            'email' => 'NEW-GUEST@example.test',
            'password' => 'Password1',
        ])->assertOk()->assertJsonPath('role', 'guest');
        $token = $login->json('token');
        $this->assertCount(3, explode('.', $token));

        $this->withToken($token)->getJson('/api/auth/guest-session')
            ->assertOk()
            ->assertJsonPath('country', 'United States')
            ->assertJsonPath('phone', '+14155552671');
        $this->withToken($token)->postJson('/api/auth/logout')->assertNoContent();
        $this->withToken($token)->getJson('/api/auth/guest-session')->assertUnauthorized();
    }

    public function test_jwt_tokens_expire_after_two_hours(): void
    {
        $admin = $this->admin();
        $token = $this->jwtToken($admin);

        $this->travel(121)->minutes();
        $this->withToken($token)->getJson('/api/auth/admin-session')->assertUnauthorized();
        $this->travelBack();
    }

    public function test_successful_legacy_scrypt_login_rehashes_the_password(): void
    {
        $user = User::query()->create([
            'source_id' => 'ADM-LEGACY',
            'role' => 'admin',
            'name' => 'Legacy Administrator',
            'email' => 'legacy-admin@example.test',
            'password' => 'a1d38bb942c0c1411551f3a3f64ee38424b97b05702b314040b6cfbf2d5c0323f1c77645c8552b067a8b812e5297c1eb8af7b520b08c29f5fccdcb27343a1e32',
            'password_scheme' => 'scrypt',
            'legacy_password_salt' => '30313233343536373839616263646566',
        ]);
        $user->adminProfile()->create(['admin_number' => 'ADM-LEGACY']);

        $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'abc',
        ])->assertOk()->assertJsonPath('role', 'admin');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'password_scheme' => 'laravel',
            'legacy_password_salt' => null,
        ]);
        $this->assertTrue(Hash::check('abc', $user->fresh()->password));
    }

    public function test_admin_can_assign_a_room_and_apply_an_offer_without_changing_the_booking_contract(): void
    {
        $type = $this->roomType();
        $guest = User::query()->create([
            'source_id' => 'G-200',
            'role' => 'guest',
            'name' => 'Booking Guest',
            'email' => 'booking-guest@example.test',
            'password' => Hash::make('Password1'),
            'password_scheme' => 'laravel',
        ]);
        $profile = $guest->guestProfile()->create([
            'guest_number' => 'G-200',
            'country' => 'United States',
            'phone' => '+14155552671',
        ]);
        $room = Room::query()->create([
            'source_id' => 'R-101',
            'room_number' => '101',
            'room_type_id' => $type->id,
            'floor' => 1,
            'status' => 'available',
        ]);
        $checkIn = now('UTC')->addDays(10)->toDateString();
        $checkOut = now('UTC')->addDays(12)->toDateString();
        Booking::query()->create([
            'source_id' => 'B-200',
            'guest_profile_id' => $profile->id,
            'room_type_id' => $type->id,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'guests' => 2,
            'status' => 'pending',
            'base_amount' => 360,
            'total_amount' => 360,
        ]);
        Offer::query()->create([
            'source_id' => 'O-200',
            'title' => 'Stay discount',
            'description' => 'Test offer',
            'discount_type' => 'percentage',
            'discount_value' => 25,
            'start_date' => $checkIn,
            'end_date' => $checkOut,
            'active' => true,
        ]);
        $token = $this->jwtToken($this->admin());

        $this->withToken($token)->patchJson('/api/bookings/B-200', [
            'status' => 'confirmed',
            'roomId' => $room->source_id,
            'offerId' => 'O-200',
            'paymentStatus' => 'paid',
            'paymentMethod' => 'cash',
            'paymentAmount' => 81,
        ])->assertOk()
            ->assertJsonPath('status', 'confirmed')
            ->assertJsonPath('roomId', 'R-101')
            ->assertJsonPath('totalAmount', 270);

        $this->assertDatabaseHas('bookings', [
            'source_id' => 'B-200',
            'status' => 'confirmed',
            'room_id' => $room->id,
            'total_amount' => 270,
        ]);
    }

    public function test_admin_guest_update_and_delete_preserve_soft_deactivation_and_revoke_guest_tokens(): void
    {
        $guest = User::query()->create([
            'source_id' => 'G-300',
            'role' => 'guest',
            'name' => 'Guest to deactivate',
            'email' => 'deactivate@example.test',
            'password' => Hash::make('Password1'),
            'password_scheme' => 'laravel',
        ]);
        $guest->guestProfile()->create([
            'guest_number' => 'G-300',
            'country' => 'United States',
            'phone' => '+14155552671',
        ]);
        $guestToken = $this->jwtToken($guest);
        $adminToken = $this->jwtToken($this->admin());

        $this->withToken($adminToken)->patchJson('/api/guests/G-300', [
            'name' => 'Updated Guest',
            'email' => 'updated@example.test',
            'country' => 'Canada',
            'phone' => '+14165552671',
            'active' => false,
        ])->assertOk()
            ->assertJsonPath('name', 'Updated Guest')
            ->assertJsonPath('active', false);
        $this->withToken($guestToken)->getJson('/api/auth/guest-session')->assertUnauthorized();

        $this->withToken($adminToken)->deleteJson('/api/guests/G-300')
            ->assertOk()
            ->assertJsonPath('active', false);
        $this->assertDatabaseHas('guest_profiles', ['guest_number' => 'G-300', 'active' => 0]);
    }

    public function test_source_json_import_is_idempotent_and_keeps_occupied_room_status(): void
    {
        $source = [
            'guests' => [[
                'id' => 'G-IMPORT',
                'guestNumber' => 'G-001',
                'name' => 'Imported Guest',
                'email' => 'imported@example.test',
                'country' => 'United States',
                'phone' => '+14155552671',
                'createdAt' => '2025-01-02T03:04:05.000Z',
            ]],
            'guestCredentials' => [[
                'id' => 'G-IMPORT',
                'salt' => '30313233343536373839616263646566',
                'passwordHash' => str_repeat('a', 128),
            ]],
            'admins' => [[
                'id' => 'ADM-IMPORT',
                'adminNumber' => 'ADM-001',
                'email' => 'import-admin@example.test',
                'name' => 'Imported Admin',
            ]],
            'adminCredentials' => [[
                'id' => 'ADM-IMPORT',
                'salt' => '30313233343536373839616263646566',
                'passwordHash' => str_repeat('b', 128),
            ]],
            'roomTypes' => [[
                'id' => 'RT-IMPORT',
                'name' => 'Imported Room',
                'ratePerNight' => 180,
            ]],
            'rooms' => [[
                'id' => 'R-IMPORT',
                'roomNumber' => '101',
                'roomTypeId' => 'RT-IMPORT',
                'floor' => 1,
                'status' => 'occupied',
            ]],
            'bookings' => [],
            'offers' => [],
            'sequences' => ['guestNumber' => 1],
        ];
        $path = tempnam(sys_get_temp_dir(), 'res-import-');
        file_put_contents($path, json_encode($source, JSON_THROW_ON_ERROR));

        try {
            $this->artisan('app:import-legacy-json', ['source' => $path])->assertExitCode(0);
            $this->assertDatabaseHas('rooms', ['source_id' => 'R-IMPORT', 'status' => 'occupied']);
            $this->assertDatabaseHas('users', [
                'source_id' => 'G-IMPORT',
                'password_scheme' => 'scrypt',
                'legacy_password_salt' => '30313233343536373839616263646566',
            ]);
            $user = User::query()->where('source_id', 'G-IMPORT')->firstOrFail();
            $this->assertSame('2025-01-02 03:04:05', $user->created_at->format('Y-m-d H:i:s'));
            $user->update(['name' => 'Locally Edited Guest']);

            $this->artisan('app:import-legacy-json', ['source' => $path])->assertExitCode(0);
            $this->assertSame('Locally Edited Guest', $user->fresh()->name);
            $this->assertSame(1, User::query()->where('source_id', 'G-IMPORT')->count());
        } finally {
            @unlink($path);
        }
    }

    private function admin(): User
    {
        $admin = User::query()->create([
            'source_id' => 'ADM-100',
            'role' => 'admin',
            'name' => 'Hotel Administrator',
            'email' => 'admin@example.test',
            'password' => Hash::make('Password1'),
            'password_scheme' => 'laravel',
        ]);
        $admin->adminProfile()->create(['admin_number' => 'ADM-001']);

        return $admin;
    }

    private function guest(string $sourceId, string $email): User
    {
        $guest = User::query()->create([
            'source_id' => $sourceId,
            'role' => 'guest',
            'name' => 'Test Guest',
            'email' => $email,
            'password' => Hash::make('Password1'),
            'password_scheme' => 'laravel',
        ]);
        $guest->guestProfile()->create([
            'guest_number' => $sourceId,
            'country' => 'Indonesia',
            'phone' => '+628123456789',
        ]);

        return $guest;
    }

    private function availableRoom(RoomType $type, string $sourceId): Room
    {
        return Room::query()->create([
            'source_id' => $sourceId,
            'room_number' => substr($sourceId, -3),
            'room_type_id' => $type->id,
            'floor' => 1,
            'status' => 'available',
        ]);
    }

    private function jwtToken(User $user): string
    {
        return app(JwtService::class)->issue($user);
    }

    private function roomType(): RoomType
    {
        return RoomType::query()->create([
            'source_id' => 'RT-01',
            'name' => 'Lake View Room',
            'description' => '',
            'rate_per_night' => 180,
            'image_path' => '',
            'capacity' => 2,
            'bed_type' => 'Queen',
            'smoking_allowed' => false,
            'sofa' => false,
            'amenities' => [],
            'meal_plan' => 'No meals',
        ]);
    }
}
