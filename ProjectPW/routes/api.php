<?php

use App\Http\Controllers\Api\HotelApiController;
use App\Http\Controllers\Api\ProgramApiController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/metadata/countries', [HotelApiController::class, 'countries']);
Route::get('/metadata/room-types', [HotelApiController::class, 'roomTypeMetadata']);
Route::get('/availability', [HotelApiController::class, 'availability'])->middleware('throttle:30,1');
Route::get('/offers', [HotelApiController::class, 'offers'])->middleware('jwt:optional');

Route::post('/auth/login', [HotelApiController::class, 'login'])->middleware('throttle:10,1');
Route::post('/login', [HotelApiController::class, 'login'])->middleware('throttle:10,1');
Route::post('/auth/register', [HotelApiController::class, 'register'])->middleware('throttle:5,1');
Route::post('/auth/reset-password', [HotelApiController::class, 'resetPassword'])->middleware('throttle:5,1');
Route::middleware('jwt')->get('/user', function (Request $request) {
    return $request->user();
});

Route::middleware(['jwt', 'role:guest'])->group(function () {
    Route::get('/auth/guest-session', [HotelApiController::class, 'guestSession']);
    Route::get('/auth/guest-profile', [HotelApiController::class, 'guestProfile']);
    Route::match(['put', 'patch'], '/auth/guest-profile', [HotelApiController::class, 'updateGuestProfile']);
    Route::post('/auth/guest-bookings', [HotelApiController::class, 'guestBookings']);
    Route::patch('/auth/guest-bookings/{id}', [HotelApiController::class, 'updateGuestBooking']);
    Route::delete('/auth/guest-bookings/{id}', [HotelApiController::class, 'cancelGuestBooking']);
    Route::get('/auth/guest-bookings/{id}/invoice', [HotelApiController::class, 'guestBookingInvoice']);
    Route::post('/auth/logout', [HotelApiController::class, 'logout']);
});

Route::middleware(['jwt', 'role:admin'])->group(function () {
    Route::get('/auth/admin-session', [HotelApiController::class, 'adminSession']);
    Route::post('/auth/admin-logout', [HotelApiController::class, 'logout']);

    // JSON Server exposed collection reads to the dashboard; keep those same
    // source-facing IDs and routes while backing them with Eloquent.
    Route::get('/bookings', [HotelApiController::class, 'bookings']);
    Route::match(['put', 'patch'], '/bookings/{id}', [HotelApiController::class, 'updateBooking']);
    Route::post('/bookings/{id}/refunds', [HotelApiController::class, 'recordBookingRefund']);
    Route::get('/rooms', [HotelApiController::class, 'rooms']);
    Route::post('/rooms', [HotelApiController::class, 'createRoom']);
    Route::match(['put', 'patch'], '/rooms/{id}', [HotelApiController::class, 'updateRoom']);
    Route::delete('/rooms/{id}', [HotelApiController::class, 'deleteRoom']);
    Route::get('/roomTypes', [HotelApiController::class, 'roomTypes']);
    Route::post('/roomTypes', [HotelApiController::class, 'createRoomType']);
    Route::match(['put', 'patch'], '/roomTypes/{id}', [HotelApiController::class, 'updateRoomType']);
    Route::delete('/roomTypes/{id}', [HotelApiController::class, 'deleteRoomType']);
    Route::get('/guests', [HotelApiController::class, 'guests']);
    Route::post('/guests', [HotelApiController::class, 'createGuest']);
    Route::match(['put', 'patch'], '/guests/{id}', [HotelApiController::class, 'updateGuest']);
    Route::delete('/guests/{id}', [HotelApiController::class, 'deleteGuest']);
    Route::post('/offers', [HotelApiController::class, 'createOffer']);
    Route::match(['put', 'patch'], '/offers/{id}', [HotelApiController::class, 'updateOffer']);
    Route::delete('/offers/{id}', [HotelApiController::class, 'deleteOffer']);
    Route::post('/uploads/image', [HotelApiController::class, 'uploadImage']);

});

Route::middleware(['jwt', 'role:admin'])->group(function () {
    Route::get('/programs', [ProgramApiController::class, 'index']);
    Route::post('/programs', [ProgramApiController::class, 'store']);
    Route::match(['put', 'patch'], '/programs/{program}', [ProgramApiController::class, 'update']);
    Route::delete('/programs/{program}', [ProgramApiController::class, 'destroy']);
});
