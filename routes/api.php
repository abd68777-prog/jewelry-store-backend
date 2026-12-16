<?php

use App\Http\Controllers\Api\V1\AddressController;
use App\Http\Controllers\Api\V1\Admin;
use App\Http\Controllers\Api\V1\BootstrapController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\ClerkWebhookController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MarketController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\StripeWebhookController;
use App\Http\Controllers\Api\V1\WishlistController;
use App\Http\Middleware\ResolveMarket;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->name('v1.')->group(function () {
    Route::post('/webhooks/clerk', ClerkWebhookController::class)->name('webhooks.clerk')->withoutMiddleware('throttle:api');
    Route::post('/webhooks/stripe', StripeWebhookController::class)->name('webhooks.stripe')->withoutMiddleware('throttle:api');

    // Must answer while the database is down, so it skips the middleware that reads it.
    Route::get('/health', HealthController::class)->name('health')->withoutMiddleware(['throttle:api', ResolveMarket::class]);

    /*
    | Storefront (customers and guests)
    */
    Route::prefix('store')->name('store.')->group(function () {
        Route::get('/bootstrap', BootstrapController::class)->name('bootstrap');
        Route::get('/markets', [MarketController::class, 'index'])->name('markets.index');
        Route::get('/home', [CatalogController::class, 'home'])->name('home');
        Route::get('/categories', [CatalogController::class, 'categories'])->name('categories.index');
        Route::get('/categories/{slug}', [CatalogController::class, 'category'])->name('categories.show');
        Route::get('/collections', [CatalogController::class, 'collections'])->name('collections.index');
        Route::get('/collections/{slug}', [CatalogController::class, 'collection'])->name('collections.show');
        Route::get('/products', [ProductController::class, 'index'])->name('products.index')->middleware('throttle:search');
        Route::get('/products/{slug}', [ProductController::class, 'show'])->name('products.show');
        Route::get('/search/suggestions', SearchController::class)->name('search.suggestions')->middleware('throttle:search');

        Route::get('/cart', [CartController::class, 'show'])->name('cart.show');
        Route::post('/cart/items', [CartController::class, 'addItem'])->name('cart.items.store');
        Route::patch('/cart/items/{item}', [CartController::class, 'updateItem'])->name('cart.items.update')->whereNumber('item');
        Route::delete('/cart/items/{item}', [CartController::class, 'removeItem'])->name('cart.items.destroy')->whereNumber('item');
        Route::post('/cart/coupon', [CartController::class, 'applyCoupon'])->name('cart.coupon.store');
        Route::delete('/cart/coupon', [CartController::class, 'removeCoupon'])->name('cart.coupon.destroy');
        Route::post('/checkout/quote', [CheckoutController::class, 'quote'])->name('checkout.quote');

        Route::middleware('auth:clerk')->group(function () {
            Route::get('/me', [ProfileController::class, 'show'])->name('me.show');
            Route::patch('/me', [ProfileController::class, 'update'])->name('me.update');

            Route::post('/checkout', [CheckoutController::class, 'store'])->name('checkout.store');
            Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
            Route::get('/orders/{number}', [OrderController::class, 'show'])->name('orders.show');
            Route::post('/orders/{number}/cancel', [OrderController::class, 'cancel'])->name('orders.cancel');
            Route::get('/orders/{number}/receipt', [OrderController::class, 'receipt'])->name('orders.receipt.show');
            Route::post('/orders/{number}/receipt', [OrderController::class, 'uploadReceipt'])->name('orders.receipt.store')->middleware('throttle:uploads');

            Route::get('/addresses', [AddressController::class, 'index'])->name('addresses.index');
            Route::post('/addresses', [AddressController::class, 'store'])->name('addresses.store');
            Route::patch('/addresses/{address}', [AddressController::class, 'update'])->name('addresses.update');
            Route::delete('/addresses/{address}', [AddressController::class, 'destroy'])->name('addresses.destroy');

            Route::get('/wishlist', [WishlistController::class, 'index'])->name('wishlist.index');
            Route::post('/wishlist', [WishlistController::class, 'store'])->name('wishlist.store');
            Route::delete('/wishlist/{product}', [WishlistController::class, 'destroy'])->name('wishlist.destroy')->whereNumber('product');
            Route::post('/wishlist/{product}/move-to-cart', [WishlistController::class, 'moveToCart'])->name('wishlist.move-to-cart')->whereNumber('product');
        });
    });

    /*
    | Dashboard (admin and staff). Each route requires a permission of the SRS §6.2 matrix;
    | the admin passes every check (Gate::before).
    */
    Route::prefix('admin')->name('admin.')->middleware(['auth:clerk', 'dashboard'])->group(function () {
        Route::get('/me', [Admin\AccessController::class, 'me'])->name('me');
        Route::get('/permission-matrix', [Admin\AccessController::class, 'matrix'])->name('permission-matrix')->can('users.manage');

        Route::middleware('can:users.manage')->group(function () {
            Route::get('/staff', [Admin\StaffController::class, 'index'])->name('staff.index');
            Route::post('/staff', [Admin\StaffController::class, 'store'])->name('staff.store');
            Route::patch('/staff/{staff}', [Admin\StaffController::class, 'update'])->name('staff.update');
            Route::delete('/staff/{staff}', [Admin\StaffController::class, 'destroy'])->name('staff.destroy');
        });

        Route::middleware('can:settings.manage')->group(function () {
            Route::get('/settings', [Admin\SettingController::class, 'show'])->name('settings.show');
            Route::patch('/settings', [Admin\SettingController::class, 'update'])->name('settings.update');
            Route::get('/currencies', [Admin\CurrencyController::class, 'index'])->name('currencies.index');
            Route::patch('/currencies/{currency}', [Admin\CurrencyController::class, 'update'])->name('currencies.update');
        });

        Route::get('/markets', [Admin\MarketController::class, 'index'])->name('markets.index')->can('shipping.view');
        Route::patch('/markets/{market}', [Admin\MarketController::class, 'update'])->name('markets.update');
        Route::get('/regions', [Admin\RegionController::class, 'index'])->name('regions.index')->can('shipping.view');
        Route::patch('/regions/{region}', [Admin\RegionController::class, 'update'])->name('regions.update')->can('shipping.edit');

        Route::get('/coupons', [Admin\CouponController::class, 'index'])->name('coupons.index')->can('shipping.view');
        Route::get('/coupons/{coupon}', [Admin\CouponController::class, 'show'])->name('coupons.show')->can('shipping.view');
        Route::middleware('can:shipping.edit')->group(function () {
            Route::post('/coupons', [Admin\CouponController::class, 'store'])->name('coupons.store');
            Route::patch('/coupons/{coupon}', [Admin\CouponController::class, 'update'])->name('coupons.update');
            Route::delete('/coupons/{coupon}', [Admin\CouponController::class, 'destroy'])->name('coupons.destroy');
        });

        Route::prefix('orders')->name('orders.')->group(function () {
            Route::get('/', [Admin\OrderController::class, 'index'])->name('index')->can('orders.view');
            Route::get('/{order:number}', [Admin\OrderController::class, 'show'])->name('show')->can('orders.view');
            Route::middleware('can:orders.update-status')->group(function () {
                Route::patch('/{order:number}/status', [Admin\OrderController::class, 'updateStatus'])->name('status.update');
                Route::post('/{order:number}/cancellation/decline', [Admin\OrderController::class, 'declineCancellation'])->name('cancellation.decline');
                Route::patch('/{order:number}/tracking', [Admin\OrderController::class, 'updateTracking'])->name('tracking.update');
                Route::post('/{order:number}/notes', [Admin\OrderController::class, 'storeNote'])->name('notes.store');
                Route::post('/{order:number}/returns', [Admin\OrderController::class, 'storeReturn'])->name('returns.store');
                Route::post('/{order:number}/refunds', [Admin\OrderController::class, 'storeRefund'])->name('refunds.store');
            });
        });

        Route::middleware('can:receipts.review')->prefix('receipts')->name('receipts.')->group(function () {
            Route::get('/', [Admin\ReceiptController::class, 'index'])->name('index');
            Route::get('/{receipt}', [Admin\ReceiptController::class, 'show'])->name('show')->whereNumber('receipt');
            Route::get('/{receipt}/file', [Admin\ReceiptController::class, 'file'])->name('file')->whereNumber('receipt');
            Route::post('/{receipt}/approve', [Admin\ReceiptController::class, 'approve'])->name('approve')->whereNumber('receipt');
            Route::post('/{receipt}/reject', [Admin\ReceiptController::class, 'reject'])->name('reject')->whereNumber('receipt');
        });

        Route::middleware('can:catalog.view')->group(function () {
            Route::get('/categories', [Admin\CategoryController::class, 'index'])->name('categories.index');
            Route::get('/collections', [Admin\CollectionController::class, 'index'])->name('collections.index');
            Route::get('/collections/{collection}', [Admin\CollectionController::class, 'show'])->name('collections.show');
            Route::get('/option-values', [Admin\OptionValueController::class, 'index'])->name('option-values.index');
            Route::get('/products', [Admin\ProductController::class, 'index'])->name('products.index');
            Route::get('/products/{product}', [Admin\ProductController::class, 'show'])->name('products.show');
        });

        Route::middleware('can:catalog.edit')->group(function () {
            Route::post('/categories', [Admin\CategoryController::class, 'store'])->name('categories.store');
            Route::patch('/categories/{category}', [Admin\CategoryController::class, 'update'])->name('categories.update');
            Route::delete('/categories/{category}', [Admin\CategoryController::class, 'destroy'])->name('categories.destroy');

            Route::post('/collections', [Admin\CollectionController::class, 'store'])->name('collections.store');
            Route::patch('/collections/{collection}', [Admin\CollectionController::class, 'update'])->name('collections.update');
            Route::put('/collections/{collection}/products', [Admin\CollectionController::class, 'syncProducts'])->name('collections.products.sync');
            Route::delete('/collections/{collection}', [Admin\CollectionController::class, 'destroy'])->name('collections.destroy');

            Route::post('/products', [Admin\ProductController::class, 'store'])->name('products.store');
            Route::post('/products/bulk', [Admin\ProductController::class, 'bulk'])->name('products.bulk');
            Route::get('/products/import/template', [Admin\ProductController::class, 'importTemplate'])->name('products.import.template');
            Route::post('/products/import', [Admin\ProductController::class, 'import'])->name('products.import')->middleware('throttle:uploads');
            Route::patch('/products/{product}', [Admin\ProductController::class, 'update'])->name('products.update');
            Route::delete('/products/{product}', [Admin\ProductController::class, 'destroy'])->name('products.destroy');
            Route::post('/products/{product}/duplicate', [Admin\ProductController::class, 'duplicate'])->name('products.duplicate');

            Route::scopeBindings()->group(function () {
                Route::post('/products/{product}/variants', [Admin\ProductVariantController::class, 'generate'])->name('products.variants.generate');
                Route::patch('/products/{product}/variants/{variant}', [Admin\ProductVariantController::class, 'update'])->name('products.variants.update');
                Route::delete('/products/{product}/variants/{variant}', [Admin\ProductVariantController::class, 'destroy'])->name('products.variants.destroy');

                Route::post('/products/{product}/images', [Admin\ProductImageController::class, 'store'])->name('products.images.store')->middleware('throttle:uploads');
                Route::put('/products/{product}/images/order', [Admin\ProductImageController::class, 'reorder'])->name('products.images.reorder');
                Route::patch('/products/{product}/images/{image}', [Admin\ProductImageController::class, 'update'])->name('products.images.update');
                Route::delete('/products/{product}/images/{image}', [Admin\ProductImageController::class, 'destroy'])->name('products.images.destroy');
            });
        });

        Route::middleware('can:inventory.view')->prefix('inventory')->name('inventory.')->group(function () {
            Route::get('/movements', [Admin\InventoryController::class, 'movements'])->name('movements');
            Route::get('/low-stock', [Admin\InventoryController::class, 'lowStock'])->name('low-stock');
            Route::get('/export', [Admin\InventoryController::class, 'export'])->name('export');
        });

        Route::middleware('can:inventory.adjust')->prefix('inventory')->name('inventory.')->group(function () {
            Route::post('/adjustments', [Admin\InventoryController::class, 'adjust'])->name('adjust');
            Route::post('/transfers', [Admin\InventoryController::class, 'transfer'])->name('transfer');
        });

        Route::middleware('can:settings.manage')->group(function () {
            Route::post('/option-values', [Admin\OptionValueController::class, 'store'])->name('option-values.store');
            Route::patch('/option-values/{optionValue}', [Admin\OptionValueController::class, 'update'])->name('option-values.update');
            Route::delete('/option-values/{optionValue}', [Admin\OptionValueController::class, 'destroy'])->name('option-values.destroy');
        });
    });
});
