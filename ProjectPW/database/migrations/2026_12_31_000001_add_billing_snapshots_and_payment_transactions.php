<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->char('currency', 3)->default('IDR');
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('deposit_amount', 12, 2)->default(0);
            $table->timestamp('payment_due_at')->nullable();
            $table->string('invoice_number', 64)->nullable()->unique();
            $table->string('idempotency_key', 100)->nullable();
            $table->string('idempotency_hash', 64)->nullable();
            $table->unique(['guest_profile_id', 'idempotency_key']);
        });

        DB::table('bookings')->orderBy('id')->chunkById(500, function ($bookings) {
            foreach ($bookings as $booking) {
                DB::table('bookings')->where('id', $booking->id)->update([
                    'currency' => 'USD',
                    'invoice_number' => 'RES-LEGACY-'.$booking->id,
                ]);
            }
        });

        Schema::create('payment_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->restrictOnDelete();
            $table->string('kind', 16);
            $table->decimal('amount', 12, 2);
            $table->char('currency', 3);
            $table->string('method', 24)->nullable();
            $table->string('status', 20);
            $table->string('provider_reference', 120)->nullable()->unique();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 100)->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['booking_id', 'kind', 'status']);
            $table->unique(['booking_id', 'idempotency_key']);
        });

        DB::table('bookings')->where('payment_status', 'paid')->orderBy('id')
            ->chunkById(500, function ($bookings) {
                foreach ($bookings as $booking) {
                    DB::table('payment_transactions')->insert([
                        'booking_id' => $booking->id,
                        'kind' => 'payment',
                        'amount' => $booking->total_amount,
                        'currency' => $booking->currency,
                        'method' => $booking->payment_method,
                        'status' => 'recorded',
                        'occurred_at' => $booking->paid_at ?? $booking->created_at,
                        'created_at' => $booking->created_at,
                        'updated_at' => $booking->updated_at,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_transactions');

        Schema::table('bookings', function (Blueprint $table) {
            $table->dropUnique(['invoice_number']);
            $table->dropColumn([
                'currency',
                'tax_rate',
                'tax_amount',
                'deposit_amount',
                'payment_due_at',
                'invoice_number',
                'idempotency_key',
                'idempotency_hash',
            ]);
        });
    }
};
