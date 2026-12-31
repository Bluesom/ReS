<?php

return [
    'currency' => env('HOTEL_CURRENCY', 'IDR'),
    'tax_rate' => (float) env('HOTEL_TAX_RATE', 10),
    'deposit_rate' => (float) env('HOTEL_DEPOSIT_RATE', 30),
    'payment_due_days_before_check_in' => (int) env('HOTEL_PAYMENT_DUE_DAYS', 1),
    'cancellation_deadline_days_before_check_in' => (int) env('HOTEL_CANCELLATION_DEADLINE_DAYS', 2),
    'timezone' => env('HOTEL_TIMEZONE', 'Asia/Jakarta'),
    'invoice_prefix' => env('HOTEL_INVOICE_PREFIX', 'RES'),
];
