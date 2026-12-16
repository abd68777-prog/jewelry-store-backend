<?php

use App\Models\Cart;
use Illuminate\Support\Facades\Schedule;

/*
| Guest carts expire after 30 days of inactivity (FR-CART-04).
*/
Schedule::command('model:prune', ['--model' => [Cart::class]])->daily()->withoutOverlapping();
