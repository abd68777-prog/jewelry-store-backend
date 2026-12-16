<?php

use App\Models\Cart;
use App\Services\HealthChecker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
| Guest carts expire after 30 days of inactivity (FR-CART-04).
*/
Schedule::command('model:prune', ['--model' => [Cart::class]])->daily()->withoutOverlapping();

/*
| Heartbeat read by GET /api/v1/health to detect a stopped scheduler.
*/
Schedule::call(fn () => Cache::forever(HealthChecker::SCHEDULER_HEARTBEAT_KEY, now()->getTimestamp()))
    ->everyMinute()
    ->name('health-heartbeat');

/*
| Cancels orders nobody paid: Stripe when the webhook did not arrive (FR-PAY-07), Sham Cash without a receipt (FR-SC-07).
*/
Schedule::command('orders:cancel-unpaid')->everyMinute()->withoutOverlapping(10);

/*
| Reminds Syrian customers 12 hours before the receipt deadline (FR-SC-07).
*/
Schedule::command('orders:remind-receipts')->everyFiveMinutes()->withoutOverlapping(10);
