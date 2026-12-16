<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\Market;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\Region;
use App\Models\StockLevel;
use App\Models\User;
use App\Notifications\NewReceiptUploaded;
use App\Notifications\ReceiptReminder;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Paying with Sham Cash: receipt upload, review, reminder and deadline (UC-04, UC-06, FR-SC-01..08, TS-08..12).
 */
class ShamCashPaymentTest extends TestCase
{
    use RefreshDatabase;

    private Market $syria;

    private ProductVariant $variant;

    private User $customer;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Notification::fake();
        app(StoreSettings::class)->update([
            'sham_cash.account_number' => '1234567890',
            'sham_cash.account_holder' => 'Store Owner',
            'sham_cash.instructions_ar' => 'حوّل المبلغ ثم ارفع الوصل.',
            'sham_cash.instructions_en' => 'Transfer, then upload the receipt.',
            'notifications.admin_email' => 'store@example.com',
        ]);

        $this->syria = Market::factory()->syria()->create();
        $region = Region::factory()->for($this->syria)->for(Currency::factory()->syp())->create(['code' => 'SY-DI']);
        $this->variant = ProductVariant::factory()->create();
        StockLevel::factory()->for($this->variant, 'variant')->for($this->syria)->create(['quantity' => 5]);

        $this->customer = $this->actingAsCustomer();
        $this->order = Order::factory()->shamCash()->for($this->customer)->for($this->syria)->for($region)->create([
            'currency' => 'SYP', 'currency_decimals' => 0, 'total' => 1300000, 'total_usd_cents' => 10000, 'expires_at' => now()->addHours(48),
        ]);
        OrderItem::factory()->for($this->order)->for($this->variant, 'variant')->create(['product_id' => $this->variant->product_id, 'quantity' => 2]);
        $this->order->refresh();
    }

    public function test_the_order_shows_where_to_transfer_in_the_requested_language(): void
    {
        $this->getJson($this->url(), ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.summary.total', 1300000)
            ->assertJsonPath('data.total_usd_cents', 10000)
            ->assertJsonPath('data.sham_cash', [
                'account_number' => '1234567890',
                'account_holder' => 'Store Owner',
                'instructions' => 'Transfer, then upload the receipt.',
                'is_available' => true,
            ])
            ->assertJsonPath('data.receipt', null);

        $this->stock()->forceFill(['quantity' => 1])->save();
        $this->getJson($this->url())->assertJsonPath('data.sham_cash.is_available', false);
    }

    public function test_a_receipt_sends_the_order_to_review_holds_stock_and_tells_the_store(): void
    {
        $this->upload(['transaction_number' => 'TX-55', 'note' => 'From my brother'])
            ->assertOk()
            ->assertJsonPath('data.status', 'pending_receipt_review')
            ->assertJsonPath('data.sham_cash', null)
            ->assertJsonPath('data.expires_at', null)
            ->assertJsonPath('data.receipt.status', 'under_review')
            ->assertJsonPath('data.receipt.transaction_number', 'TX-55');

        $this->assertStock(5, 2);
        $payment = Payment::sole();
        $this->assertSame([1300000, 'SYP', PaymentStatus::Unpaid], [$payment->amount, $payment->currency, $payment->status]);
        Storage::disk('local')->assertExists($payment->receipt_path);
        $this->assertStringNotContainsString('my-receipt', $payment->receipt_path);

        Notification::assertSentOnDemand(NewReceiptUploaded::class, fn (NewReceiptUploaded $notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === 'store@example.com'
            && str_contains((string) $notification->toMail($notifiable)->render(), $this->order->number));
    }

    public function test_a_file_over_5_mb_is_refused(): void
    {
        $this->upload(['receipt' => UploadedFile::fake()->image('receipt.jpg')->size(8192)])->assertUnprocessable()->assertJsonValidationErrors('receipt');

        $this->assertNothingUploaded();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedFiles(): array
    {
        return [
            'program' => ['receipt.exe', "MZ\x90\x00\x03"],
            'program named as an image' => ['receipt.jpg', "MZ\x90\x00\x03"],
            'web page named as an image' => ['receipt.png', '<html><script>alert(1)</script></html>'],
            'PDF named as a web page' => ['receipt.html', "%PDF-1.4\n%%EOF"],
        ];
    }

    #[DataProvider('refusedFiles')]
    public function test_other_files_are_refused_by_their_content_and_name(string $name, string $content): void
    {
        $this->upload(['receipt' => $this->realFile($name, $content)])->assertUnprocessable()->assertJsonValidationErrors('receipt');

        $this->assertNothingUploaded();
    }

    public function test_a_pdf_receipt_is_accepted(): void
    {
        $this->upload(['receipt' => $this->realFile('receipt.pdf', "%PDF-1.4\n%%EOF")])->assertOk();

        $this->get($this->url('/receipt'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_a_second_upload_is_refused_and_its_file_removed(): void
    {
        $this->upload()->assertOk();
        $this->upload()->assertConflict()->assertJsonPath('code', 'invalid_transition');

        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->assertStock(5, 2);
    }

    public function test_a_receipt_after_the_deadline_is_refused(): void
    {
        $this->travel(49)->hours();

        $this->upload()->assertConflict()->assertJsonPath('code', 'receipt_deadline_passed');
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_stripe_order_takes_no_receipt(): void
    {
        $this->order = Order::factory()->for($this->customer)->create(['expires_at' => now()->addHour()])->refresh();

        $this->upload()->assertConflict()->assertJsonPath('code', 'invalid_transition');
    }

    public function test_only_the_customer_and_reviewers_open_the_order_and_receipt(): void
    {
        $this->upload()->assertOk();
        $receipt = Payment::sole();

        $response = $this->get($this->url('/receipt'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        $this->actingAsCustomer();
        $this->getJson($this->url())->assertNotFound();
        $this->getJson($this->url('/receipt'))->assertNotFound();
        $this->upload()->assertNotFound();
        $this->getJson(route('v1.admin.receipts.file', $receipt->id))->assertForbidden();

        $this->actingAsStaff(['orders' => 'update_status']);
        $this->getJson(route('v1.admin.receipts.index'))->assertForbidden();
        $this->getJson(route('v1.admin.receipts.file', $receipt->id))->assertForbidden();
        $this->postJson(route('v1.admin.receipts.approve', $receipt->id))->assertForbidden();

        $this->actingAsStaff(['receipts' => 'review']);
        $this->get(route('v1.admin.receipts.file', $receipt->id))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_the_review_list_shows_waiting_receipts_oldest_first(): void
    {
        $this->upload()->assertOk();
        Payment::factory()->create(); // a Stripe payment

        $this->actingAsStaff(['receipts' => 'review']);
        $this->getJson(route('v1.admin.receipts.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.amount', 1300000)
            ->assertJsonPath('data.0.amount_usd_cents', 10000)
            ->assertJsonPath('data.0.is_stock_held', true)
            ->assertJsonPath('data.0.can_request_new_receipt', true)
            ->assertJsonPath('data.0.order.number', $this->order->number);
    }

    public function test_approving_confirms_the_order_once(): void
    {
        $this->upload()->assertOk();
        $reviewer = $this->actingAsStaff(['receipts' => 'review']);
        $receipt = Payment::sole();

        $this->postJson(route('v1.admin.receipts.approve', $receipt->id))
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.reviewer.id', $reviewer->id)
            ->assertJsonPath('data.order.status', 'confirmed');

        $this->postJson(route('v1.admin.receipts.reject', $receipt->id), ['reason' => 'Too late'])
            ->assertConflict()
            ->assertJsonPath('code', 'receipt_already_reviewed')
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('reviewer', $reviewer->name);

        $this->order->refresh();
        $this->assertSame([OrderStatus::Confirmed, PaymentStatus::Paid], [$this->order->status, $this->order->payment_status]);
        $this->assertNotNull($receipt->refresh()->paid_at);
        $this->assertStock(3, 0);
        $this->assertSame(1, AuditLog::where('action', 'receipt.approved')->count());
        $this->getJson(route('v1.admin.receipts.index'))->assertJsonCount(0, 'data');
    }

    public function test_rejecting_needs_a_reason_and_releases_the_pieces(): void
    {
        $this->upload()->assertOk();
        $this->actingAsAdmin();
        $url = route('v1.admin.receipts.reject', Payment::sole()->id);

        $this->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($url, ['reason' => 'The amount did not arrive.'])->assertOk()->assertJsonPath('data.order.status', 'rejected');

        $this->assertStock(5, 0);
        $this->assertSame(PaymentStatus::Failed, $this->order->refresh()->payment_status);

        $this->actingAs($this->customer, 'clerk');
        $this->getJson($this->url())->assertJsonPath('data.receipt.rejection_reason', 'The amount did not arrive.')->assertJsonPath('data.sham_cash', null);
        $this->upload()->assertConflict();
    }

    public function test_a_clearer_receipt_can_be_requested_once(): void
    {
        $this->order->update(['receipt_reminder_sent_at' => now()]);
        $this->upload()->assertOk();
        $admin = $this->actingAsAdmin();
        $this->postJson(route('v1.admin.receipts.reject', Payment::sole()->id), ['reason' => 'The image is not clear.', 'allow_reupload' => true])
            ->assertOk()
            ->assertJsonPath('data.order.status', 'pending_payment');

        $this->assertStock(5, 0);
        $this->order->refresh();
        $this->assertNull($this->order->receipt_reminder_sent_at);
        $this->assertEqualsWithDelta(48, now()->diffInHours($this->order->expires_at), 0.1);

        $this->actingAs($this->customer, 'clerk');
        $this->getJson($this->url())->assertJsonPath('data.receipt.status', 'rejected')->assertJsonPath('data.sham_cash.account_number', '1234567890');
        $this->upload()->assertOk()->assertJsonPath('data.receipt.status', 'under_review');

        $this->actingAs($admin, 'clerk');
        $second = Payment::latest('id')->first();
        $this->postJson(route('v1.admin.receipts.reject', $second->id), ['reason' => 'Still not clear.', 'allow_reupload' => true])
            ->assertConflict()
            ->assertJsonPath('code', 'receipt_reupload_used');
        $this->postJson(route('v1.admin.receipts.approve', $second->id))->assertOk();
        $this->assertStock(3, 0);
    }

    public function test_a_receipt_is_kept_when_the_pieces_were_sold_and_waits_for_stock(): void
    {
        $this->stock()->forceFill(['quantity' => 1])->save();
        $this->upload()->assertOk()->assertJsonPath('data.status', 'pending_receipt_review');
        $this->assertStock(1, 0);

        $this->actingAsAdmin();
        $receipt = Payment::sole();
        $this->getJson(route('v1.admin.receipts.show', $receipt->id))->assertOk()->assertJsonPath('data.is_stock_held', false);
        $this->postJson(route('v1.admin.receipts.approve', $receipt->id))->assertConflict()->assertJsonPath('code', 'insufficient_stock');
        $this->assertNull($receipt->refresh()->reviewed_at);

        $this->stock()->forceFill(['quantity' => 4])->save();
        $this->postJson(route('v1.admin.receipts.approve', $receipt->id))->assertOk();
        $this->assertStock(2, 0);
    }

    public function test_the_customer_is_reminded_once_then_the_order_is_cancelled(): void
    {
        $this->travel(35)->hours();
        $this->artisan('orders:remind-receipts')->assertSuccessful();
        Notification::assertNothingSent();

        $this->travel(2)->hours();
        $this->artisan('orders:remind-receipts')->assertSuccessful();
        $this->artisan('orders:remind-receipts')->assertSuccessful();
        Notification::assertSentOnDemandTimes(ReceiptReminder::class, 1);
        Notification::assertSentOnDemand(ReceiptReminder::class, function (ReceiptReminder $notification, array $channels, AnonymousNotifiable $notifiable): bool {
            $html = (string) $notification->toMail($notifiable)->render();

            return $notifiable->routes['mail'] === $this->order->customer_email
                && $notification->locale === 'ar'
                && str_contains($html, '1,300,000 SYP')
                && str_contains($html, '1234567890');
        });

        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::PendingPayment, $this->order->refresh()->status);

        $this->travel(12)->hours();
        $this->artisan('orders:cancel-unpaid')->assertSuccessful();
        $this->assertSame(OrderStatus::Cancelled, $this->order->refresh()->status);
        $this->assertStock(5, 0);
    }

    public function test_no_reminder_for_a_short_deadline_or_an_uploaded_receipt(): void
    {
        $this->order->update(['expires_at' => now()->addHours(6)]);
        $this->artisan('orders:remind-receipts')->assertSuccessful();

        $this->order->update(['expires_at' => now()->addHours(48)]);
        $reminder = new ReceiptReminder($this->order->refresh());
        $this->assertTrue($reminder->shouldSend(new AnonymousNotifiable, 'mail'));
        $this->upload()->assertOk();
        $this->travel(40)->hours();
        $this->artisan('orders:remind-receipts')->assertSuccessful();

        Notification::assertSentOnDemandTimes(ReceiptReminder::class, 0);
        $this->assertFalse((new ReceiptReminder($this->order->refresh()))->shouldSend(new AnonymousNotifiable, 'mail'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upload(array $data = []): TestResponse
    {
        return $this->post($this->url('/receipt'), $data + ['receipt' => UploadedFile::fake()->image('my-receipt.jpg')], ['Accept' => 'application/json']);
    }

    /**
     * Fake files report the type of their name; this one is checked by its content, like a real upload.
     */
    private function realFile(string $name, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'receipt');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, test: true);
    }

    private function assertNothingUploaded(): void
    {
        $this->assertSame(OrderStatus::PendingPayment, $this->order->refresh()->status);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function url(string $suffix = ''): string
    {
        return route('v1.store.orders.show', $this->order->number).$suffix;
    }

    private function stock(): StockLevel
    {
        return StockLevel::where('market_id', $this->syria->id)->sole();
    }

    private function assertStock(int $quantity, int $reserved): void
    {
        $this->assertSame([$quantity, $reserved], [$this->stock()->quantity, $this->stock()->reserved]);
    }
}
