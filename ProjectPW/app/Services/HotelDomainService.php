<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Offer;
use App\Models\PaymentTransaction;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

class HotelDomainService
{
    public function quoteAvailability(array $data): array
    {
        $checkIn = Carbon::createFromFormat('Y-m-d', $data['checkIn'], config('billing.timezone'))->startOfDay();
        $checkOut = Carbon::createFromFormat('Y-m-d', $data['checkOut'], config('billing.timezone'))->startOfDay();
        if ($checkIn->lt(now(config('billing.timezone'))->startOfDay()) || ! $checkOut->gt($checkIn)) {
            throw new HttpException(400, 'Choose valid stay dates, with departure after arrival and arrival no earlier than today.');
        }

        $roomType = RoomType::query()->where('source_id', $data['roomTypeId'])->first();
        if (! $roomType || $roomType->rate_per_night < 0) {
            throw new HttpException(400, 'Choose a valid room type.');
        }
        if ((int) $data['guests'] > $roomType->capacity) {
            throw new HttpException(400, "This room type accommodates up to {$roomType->capacity} guests.");
        }

        $availableRooms = Room::query()
            ->where('room_type_id', $roomType->id)
            ->where('status', 'available')
            ->whereDoesntHave('bookings', function ($query) use ($checkIn, $checkOut) {
                $query->whereIn('status', ['confirmed', 'checked-in'])
                    ->whereDate('check_in', '<', $checkOut->toDateString())
                    ->whereDate('check_out', '>', $checkIn->toDateString());
            })
            ->count();
        $baseAmount = $checkIn->diffInDays($checkOut) * (float) $roomType->rate_per_night;
        $amounts = $this->bookingAmounts($baseAmount, 0, (float) config('billing.tax_rate'));

        return [
            'available' => $availableRooms > 0,
            'roomsAvailable' => $availableRooms,
            'roomTypeId' => $roomType->source_id,
            'roomType' => $roomType->name,
            'checkIn' => $checkIn->toDateString(),
            'checkOut' => $checkOut->toDateString(),
            'nights' => $checkIn->diffInDays($checkOut),
            'currency' => config('billing.currency'),
            'subtotal' => $amounts['base_amount'],
            'taxRate' => $amounts['tax_rate'],
            'taxAmount' => $amounts['tax_amount'],
            'depositAmount' => $amounts['deposit_amount'],
            'totalAmount' => $amounts['total_amount'],
            'paymentDueAt' => $this->paymentDueAt($checkIn)->toISOString(),
            'cancellationDeadlineDays' => (int) config('billing.cancellation_deadline_days_before_check_in'),
        ];
    }

    public function createGuestBooking(User $user, array $data): array
    {
        $checkIn = Carbon::createFromFormat('Y-m-d', $data['checkIn'], config('billing.timezone'))->startOfDay();
        $checkOut = Carbon::createFromFormat('Y-m-d', $data['checkOut'], config('billing.timezone'))->startOfDay();
        if ($checkIn->lt(now(config('billing.timezone'))->startOfDay()) || ! $checkOut->gt($checkIn)) {
            throw new HttpException(400, 'Choose valid stay dates, with departure after arrival and arrival no earlier than today.');
        }

        $roomType = RoomType::query()->where('source_id', $data['roomTypeId'])->first();
        if (! $roomType || $roomType->rate_per_night < 0) {
            throw new HttpException(400, 'Choose a valid room type.');
        }
        if ((int) $data['guests'] > $roomType->capacity) {
            throw new HttpException(400, "This room type accommodates up to {$roomType->capacity} guests.");
        }

        $booking = DB::transaction(function () use ($user, $data, $checkIn, $checkOut, $roomType) {
            $guestProfile = $user->guestProfile()->lockForUpdate()->firstOrFail();
            if (! empty($data['idempotencyKey'])) {
                $existing = Booking::query()->where('guest_profile_id', $guestProfile->id)
                    ->where('idempotency_key', $data['idempotencyKey'])->first();
                if ($existing) {
                    if ($existing->idempotency_hash !== $data['idempotencyHash']) {
                        throw new HttpException(409, 'This idempotency key was already used for a different booking request.');
                    }

                    return [$existing, $roomType, false];
                }
            }
            $this->assertRoomTypeAvailable($roomType, $checkIn, $checkOut);
            $baseAmount = $checkIn->diffInDays($checkOut) * (float) $roomType->rate_per_night;
            $amounts = $this->bookingAmounts($baseAmount, 0, (float) config('billing.tax_rate'));
            $booking = Booking::query()->create([
                'source_id' => 'B-'.Str::uuid(),
                'guest_profile_id' => $guestProfile->id,
                'room_type_id' => $roomType->id,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'guests' => $data['guests'],
                'status' => 'pending',
                ...$amounts,
                'currency' => config('billing.currency'),
                'payment_due_at' => $this->paymentDueAt($checkIn),
                'invoice_number' => config('billing.invoice_prefix').'-'.now()->format('Ymd').'-'.Str::upper(Str::uuid()),
                'idempotency_key' => $data['idempotencyKey'] ?? null,
                'idempotency_hash' => $data['idempotencyHash'] ?? null,
                'requests' => $data['requests'] ?? '',
            ]);
            $user->guestProfile->increment('total_bookings');

            return [$booking, $roomType, true];
        });

        return $booking;
    }

    public function updateGuestBooking(Booking $booking, array $data): Booking
    {
        if ($booking->status !== 'pending') {
            throw new HttpException(409, 'Only pending booking requests can be edited.');
        }

        $checkIn = Carbon::createFromFormat('Y-m-d', $data['checkIn'], config('billing.timezone'))->startOfDay();
        $checkOut = Carbon::createFromFormat('Y-m-d', $data['checkOut'], config('billing.timezone'))->startOfDay();
        if ($checkIn->lt(now(config('billing.timezone'))->startOfDay()) || ! $checkOut->gt($checkIn)) {
            throw new HttpException(400, 'Choose valid stay dates, with departure after arrival and arrival no earlier than today.');
        }

        $roomType = RoomType::query()->where('source_id', $data['roomTypeId'])->first();
        if (! $roomType || $roomType->rate_per_night < 0) {
            throw new HttpException(400, 'Choose a valid room type.');
        }
        if ((int) $data['guests'] > $roomType->capacity) {
            throw new HttpException(400, "This room type accommodates up to {$roomType->capacity} guests.");
        }

        return DB::transaction(function () use ($booking, $data, $checkIn, $checkOut, $roomType) {
            $booking = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if ($booking->paymentTransactions()->exists()) {
                throw new HttpException(409, 'This booking has payment history and can no longer be edited. Contact the hotel for assistance.');
            }
            $this->assertRoomTypeAvailable($roomType, $checkIn, $checkOut, $booking->id);
            $baseAmount = $checkIn->diffInDays($checkOut) * (float) $roomType->rate_per_night;
            $amounts = $this->bookingAmounts($baseAmount, 0, (float) config('billing.tax_rate'));
            $booking->update([
                'room_type_id' => $roomType->id,
                'room_id' => null,
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'guests' => $data['guests'],
                'applied_offer' => null,
                ...$amounts,
                'currency' => config('billing.currency'),
                'payment_due_at' => $this->paymentDueAt($checkIn),
            ]);

            return $booking->fresh()->load('roomType');
        });
    }

    public function cancelGuestBooking(Booking $booking): Booking
    {
        return DB::transaction(function () use ($booking) {
            $booking = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $paidAmount = (float) $booking->paymentTransactions()
                ->where('kind', 'payment')->where('status', 'recorded')->sum('amount');
            $refundedAmount = (float) $booking->paymentTransactions()
                ->where('kind', 'refund')->where('status', 'recorded')->sum('amount');
            $hasRecordedMoney = $paidAmount > $refundedAmount;
            $checkIn = Carbon::parse($booking->check_in->format('Y-m-d'), config('billing.timezone'))->startOfDay();
            $cancellationDeadline = now(config('billing.timezone'))->startOfDay()
                ->addDays((int) config('billing.cancellation_deadline_days_before_check_in'));

            if ($booking->status === 'cancelled') {
                throw new HttpException(409, 'This booking has already been cancelled.');
            }
            if ($booking->status !== 'pending' && $booking->status !== 'confirmed') {
                throw new HttpException(409, 'Only pending or confirmed bookings can be cancelled.');
            }
            if ($booking->status === 'confirmed' && $checkIn->lt($cancellationDeadline)) {
                throw new HttpException(409, 'The free cancellation deadline has passed. Contact the hotel to ask about your booking.');
            }

            $booking->update(['status' => 'cancelled']);
            if ($hasRecordedMoney) {
                $refundDue = $paidAmount - $refundedAmount;
                $booking->paymentTransactions()->create([
                    'kind' => 'refund',
                    'amount' => $refundDue,
                    'currency' => $booking->currency,
                    'method' => null,
                    'status' => 'pending',
                    'occurred_at' => now('UTC'),
                    'metadata' => ['reason' => 'guest_cancellation_refund_request'],
                ]);
                $booking->update(['payment_status' => 'refund_pending']);
            }

            return $booking->fresh()->load(['guestProfile.user', 'roomType']);
        });
    }

    public function updateBooking(Booking $booking, array $data, ?User $actor = null): Booking
    {
        return DB::transaction(function () use ($booking, $data, $actor) {
            $booking = Booking::query()->whereKey($booking->id)->lockForUpdate()->first();
            $status = $data['status'] ?? $booking->status;
            if (array_key_exists('roomId', $data)) {
                $room = $data['roomId'] === null
                    ? null
                    : Room::query()->where('source_id', $data['roomId'])->lockForUpdate()->first();
                $roomId = $room?->id;
            } else {
                $roomId = $booking->room_id;
                $room = $roomId ? Room::query()->whereKey($roomId)->lockForUpdate()->first() : null;
            }
            if (array_key_exists('roomId', $data) && $data['roomId'] !== null && ! $room) {
                throw new HttpException(400, 'Choose a valid physical room.');
            }
            if ($room && (int) $room->room_type_id !== (int) $booking->room_type_id) {
                throw new HttpException(400, 'The assigned room must be a physical room of the requested room type.');
            }
            if ($room && $room->status === 'maintenance' &&
                ! in_array($status, ['pending', 'cancelled', 'checked-out'], true)) {
                throw new HttpException(400, 'A room under maintenance cannot be assigned to an active stay.');
            }
            if ($room && ! in_array($status, ['pending', 'cancelled', 'checked-out'], true)) {
                $conflict = Booking::query()->where('room_id', $room->id)->where('id', '<>', $booking->id)
                    ->whereIn('status', ['confirmed', 'checked-in'])
                    ->whereDate('check_in', '<', $booking->check_out)
                    ->whereDate('check_out', '>', $booking->check_in)->exists();
                if ($conflict) {
                    throw new HttpException(409, 'This room is already assigned to an overlapping confirmed stay.');
                }
            }
            if (in_array($status, ['confirmed', 'checked-in'], true) && ! $roomId) {
                throw new HttpException(400, 'Assign a physical room before confirming or checking a guest in.');
            }

            $applied = $booking->applied_offer;
            if (array_key_exists('offerId', $data)) {
                $applied = null;
                if ($data['offerId']) {
                    $snapshot = $booking->applied_offer;
                    $offer = Offer::query()->where('source_id', $data['offerId'])->first();
                    if ($snapshot && ($snapshot['id'] ?? null) === $data['offerId']) {
                        $applied = $snapshot;
                    } elseif (! $offer || ! $offer->active ||
                        $offer->start_date->format('Y-m-d') > $booking->check_in->format('Y-m-d') ||
                        $offer->end_date->format('Y-m-d') < $booking->check_out->format('Y-m-d')) {
                        throw new HttpException(400, 'Choose an active offer that covers the entire stay, or select no offer.');
                    } else {
                        $applied = [
                            'id' => $offer->source_id,
                            'title' => $offer->title,
                            'discountType' => $offer->discount_type,
                            'discountValue' => (float) $offer->discount_value,
                        ];
                    }
                }
            }
            $base = (float) ($booking->base_amount ?: $booking->total_amount);
            $discount = ! $applied ? 0 : (($applied['discountType'] ?? null) === 'percentage'
                ? $base * (float) $applied['discountValue'] / 100
                : min($base, (float) $applied['discountValue']));
            $changes = [
                'status' => $status,
                'room_id' => $roomId,
                'applied_offer' => $applied,
                ...$this->bookingAmounts($base, $discount, (float) $booking->tax_rate),
            ];
            if (array_key_exists('paymentStatus', $data)) {
                $paymentStatus = $data['paymentStatus'];
                if ($paymentStatus === 'paid') {
                    $paymentMethod = $data['paymentMethod'] ?? $booking->payment_method;
                    if (! $paymentMethod) {
                        throw new HttpException(400, 'Choose cash or bank transfer when recording a payment.');
                    }
                    $recorded = (float) $booking->paymentTransactions()
                        ->where('kind', 'payment')->where('status', 'recorded')->sum('amount');
                    $refunded = (float) $booking->paymentTransactions()
                        ->where('kind', 'refund')->where('status', 'recorded')->sum('amount');
                    $totalAmount = (float) ($changes['total_amount'] ?? $booking->total_amount);
                    $balance = max(0, $totalAmount - ($recorded - $refunded));
                    $paymentAmount = (float) ($data['paymentAmount'] ?? $balance);
                    if ($paymentAmount > 0) {
                        if ($booking->status === 'cancelled') {
                            throw new HttpException(409, 'Payments cannot be recorded for a cancelled booking.');
                        }
                        if ($paymentAmount > $balance) {
                            throw new HttpException(400, 'The payment amount cannot exceed the outstanding balance.');
                        }
                        $existingTransaction = ! empty($data['idempotencyKey'])
                            ? $booking->paymentTransactions()->where('idempotency_key', $data['idempotencyKey'])->first()
                            : null;
                        if ($existingTransaction) {
                            if ($existingTransaction->kind !== 'payment' ||
                                (float) $existingTransaction->amount !== $paymentAmount ||
                                $existingTransaction->method !== $paymentMethod) {
                                throw new HttpException(409, 'This idempotency key was already used for a different payment.');
                            }
                        } else {
                            $booking->paymentTransactions()->create([
                                'kind' => 'payment',
                                'amount' => $paymentAmount,
                                'currency' => $booking->currency,
                                'method' => $paymentMethod,
                                'status' => 'recorded',
                                'recorded_by' => $actor?->id,
                                'idempotency_key' => $data['idempotencyKey'] ?? null,
                                'occurred_at' => now('UTC'),
                            ]);
                            $recorded += $paymentAmount;
                        }
                        $changes['payment_method'] = $paymentMethod;
                        $changes['paid_at'] = $recorded - $refunded >= $totalAmount
                            ? now('UTC')
                            : null;
                        $changes['payment_status'] = $recorded - $refunded >= $totalAmount
                            ? 'paid'
                            : 'partial';
                    }
                } else {
                    $hasHistory = $booking->paymentTransactions()->exists();
                    if ($hasHistory) {
                        throw new HttpException(409, 'Payment history cannot be deleted. Record a refund transaction instead.');
                    }
                    $changes['payment_status'] = 'unpaid';
                    $changes['payment_method'] = null;
                    $changes['paid_at'] = null;
                }
            }
            if ($status === 'confirmed') {
                $paymentsRecorded = (float) $booking->paymentTransactions()
                    ->where('kind', 'payment')->where('status', 'recorded')->sum('amount');
                $refundsRecorded = (float) $booking->paymentTransactions()
                    ->where('kind', 'refund')->where('status', 'recorded')->sum('amount');
                if ($paymentsRecorded - $refundsRecorded < (float) ($changes['deposit_amount'] ?? $booking->deposit_amount)) {
                    throw new HttpException(409, 'Record the required deposit before confirming this booking.');
                }
            }
            $booking->update($changes);

            return $booking->fresh()->load(['guestProfile.user', 'roomType']);
        });
    }

    public function recordBookingRefund(Booking $booking, array $data, User $actor): Booking
    {
        return DB::transaction(function () use ($booking, $data, $actor) {
            $booking = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if ($booking->status !== 'cancelled') {
                throw new HttpException(409, 'A refund can only be recorded for a cancelled booking.');
            }

            if (! empty($data['idempotencyKey'])) {
                $existing = $booking->paymentTransactions()
                    ->where('idempotency_key', $data['idempotencyKey'])->first();
                if ($existing) {
                    if ($existing->kind !== 'refund' ||
                        (float) $existing->amount !== $this->roundCurrency((float) $data['amount']) ||
                        $existing->method !== $data['method']) {
                        throw new HttpException(409, 'This idempotency key was already used for a different transaction.');
                    }

                    return $booking->fresh()->load(['guestProfile.user', 'roomType', 'paymentTransactions']);
                }
            }

            $paidAmount = (float) $booking->paymentTransactions()
                ->where('kind', 'payment')->where('status', 'recorded')->sum('amount');
            $refundedAmount = (float) $booking->paymentTransactions()
                ->where('kind', 'refund')->where('status', 'recorded')->sum('amount');
            $refundPending = (float) $booking->paymentTransactions()
                ->where('kind', 'refund')->where('status', 'pending')->sum('amount');
            $refundable = min($paidAmount - $refundedAmount, $refundPending);
            $amount = $this->roundCurrency((float) $data['amount']);

            if ($amount <= 0 || $amount > $refundable) {
                throw new HttpException(400, 'Refund amount must not exceed the pending refund request.');
            }

            $booking->paymentTransactions()->create([
                'kind' => 'refund',
                'amount' => $amount,
                'currency' => $booking->currency,
                'method' => $data['method'],
                'status' => 'recorded',
                'provider_reference' => $data['providerReference'] ?? null,
                'recorded_by' => $actor->id,
                'idempotency_key' => $data['idempotencyKey'] ?? null,
                'occurred_at' => now('UTC'),
            ]);

            $refundedAmount += $amount;
            $booking->update([
                'payment_status' => $refundedAmount >= $paidAmount ? 'refunded' : 'refund_pending',
            ]);

            return $booking->fresh()->load(['guestProfile.user', 'roomType', 'paymentTransactions']);
        });
    }

    private function assertRoomTypeAvailable(
        RoomType $roomType,
        Carbon $checkIn,
        Carbon $checkOut,
        ?int $excludeBookingId = null
    ): void {
        $rooms = Room::query()
            ->where('room_type_id', $roomType->id)
            ->where('status', 'available')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $available = $rooms->contains(function (Room $room) use ($checkIn, $checkOut, $excludeBookingId) {
            return ! $room->bookings()->whereIn('status', ['confirmed', 'checked-in'])
                ->whereDate('check_in', '<', $checkOut->toDateString())
                ->whereDate('check_out', '>', $checkIn->toDateString())
                ->when($excludeBookingId, fn ($bookings) => $bookings->where('id', '<>', $excludeBookingId))
                ->exists();
        });

        if (! $available) {
            throw new HttpException(409, 'No rooms of this type are available for the selected dates.');
        }
    }

    private function bookingAmounts(float $baseAmount, float $discountAmount, float $taxRate): array
    {
        $base = $this->roundCurrency($baseAmount);
        $discount = $this->roundCurrency(min($base, max(0, $discountAmount)));
        $taxable = $this->roundCurrency(max(0, $base - $discount));
        $tax = $this->roundCurrency($taxable * $taxRate / 100);
        $total = $this->roundCurrency($taxable + $tax);

        return [
            'base_amount' => $base,
            'offer_discount_amount' => $discount,
            'tax_rate' => $taxRate,
            'tax_amount' => $tax,
            'deposit_amount' => $this->roundCurrency($total * (float) config('billing.deposit_rate') / 100),
            'total_amount' => $total,
        ];
    }

    private function paymentDueAt(Carbon $checkIn): Carbon
    {
        return Carbon::parse($checkIn->toDateString(), config('billing.timezone'))
            ->subDays((int) config('billing.payment_due_days_before_check_in'))
            ->endOfDay()
            ->utc();
    }

    private function roundCurrency(float $amount): float
    {
        return round($amount, 0, PHP_ROUND_HALF_UP);
    }
}
