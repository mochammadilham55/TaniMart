<?php

namespace Tests\Feature\Belanja;

use App\Models\Cart;
use App\Models\Category;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class QrisMidtransTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'SB-Mid-server-test';
    private const BASE = 'api.sandbox.midtrans.com';

    private Category $cat;
    private User $buyer;
    private User $farmer;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tanimart.shipping_cost' => 10000,
            'midtrans.server_key' => self::KEY,
            'midtrans.is_production' => false,
            'midtrans.qris_expiry_minutes' => 15,
        ]);
        $this->cat = Category::create(['name' => 'Sayur', 'slug' => 'sayur']);
        $this->buyer = $this->user('pembeli', 'b@t.test');
        $this->farmer = $this->user('petani', 'f@t.test');
        $this->product = Product::create(['user_id' => $this->farmer->id, 'category_id' => $this->cat->id,
            'name' => 'Bayam', 'slug' => 'bayam', 'price' => 5000, 'stock' => 10, 'unit' => 'kg', 'is_active' => true]);
    }

    private function user(string $role, string $email): User
    {
        return User::create(['name' => ucfirst($role).$email, 'email' => $email, 'password' => 'password', 'role' => $role, 'is_active' => true]);
    }

    private function chargeOk(): array
    {
        return [
            'status_code' => '201',
            'status_message' => 'QRIS transaction is created',
            'transaction_status' => 'pending',
            'qr_string' => '00020101021226680016ID.CO.QRIS.WWW',
            'actions' => [['name' => 'generate-qr-code', 'method' => 'GET', 'url' => 'https://api.sandbox.midtrans.com/v2/qris/abc123/qr-code']],
        ];
    }

    private function statusBody(string $status, string $amount = '25000.00'): array
    {
        return ['status_code' => '200', 'transaction_status' => $status, 'gross_amount' => $amount, 'fraud_status' => 'accept'];
    }

    private function fakeMidtrans(?array $status = null, ?array $charge = null): void
    {
        Http::fake([
            self::BASE.'/v2/charge' => Http::response($charge ?? $this->chargeOk(), 200),
            self::BASE.'/v2/*/status' => Http::response($status ?? $this->statusBody('pending'), 200),
            self::BASE.'/v2/*/cancel' => Http::response(['status_code' => '200'], 200),
        ]);
    }

    private function checkoutQris(int $qty = 3)
    {
        Cart::create(['user_id' => $this->buyer->id, 'product_id' => $this->product->id, 'quantity' => $qty]);

        return $this->actingAs($this->buyer)->post('/pembeli/checkout', [
            'shipping_address' => 'Jl. Mawar No. 5, Bandung', 'method' => 'qris',
        ]);
    }

    private function signature(string $orderId, string $code, string $gross): string
    {
        return hash('sha512', $orderId.$code.$gross.self::KEY);
    }

    public function test_qris_option_hidden_and_rejected_without_server_key(): void
    {
        config(['midtrans.server_key' => null]);
        Cart::create(['user_id' => $this->buyer->id, 'product_id' => $this->product->id, 'quantity' => 1]);

        $this->actingAs($this->buyer)->get('/pembeli/checkout')->assertOk()->assertDontSee('QRIS (Midtrans)');
        $this->post('/pembeli/checkout', ['shipping_address' => 'Jl. Mawar No. 5, Bandung', 'method' => 'qris'])
            ->assertSessionHasErrors('method');
        $this->assertSame(0, Order::count());
    }

    public function test_checkout_page_offers_qris_when_configured(): void
    {
        Cart::create(['user_id' => $this->buyer->id, 'product_id' => $this->product->id, 'quantity' => 1]);

        $this->actingAs($this->buyer)->get('/pembeli/checkout')->assertOk()->assertSee('QRIS (Midtrans)');
    }

    public function test_checkout_with_qris_creates_order_and_requests_qr_code(): void
    {
        $this->fakeMidtrans();

        $this->checkoutQris()->assertRedirect();

        $order = Order::first();
        $payment = $order->payment;

        $this->assertSame('pending', $order->status);
        $this->assertSame('qris', $payment->method);
        $this->assertSame('menunggu', $payment->status);
        $this->assertEquals(25000, $payment->amount);
        $this->assertStringStartsWith('TANIMART-'.$order->id.'-', $payment->gateway_order_id);
        $this->assertSame('https://api.sandbox.midtrans.com/v2/qris/abc123/qr-code', $payment->qr_url);
        $this->assertTrue($payment->expires_at->isFuture());
        $this->assertSame(7, $this->product->fresh()->stock);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v2/charge')
            && $r['payment_type'] === 'qris'
            && $r['transaction_details']['gross_amount'] === 25000
            && $r['transaction_details']['order_id'] === $payment->gateway_order_id
            && $r->hasHeader('Authorization', 'Basic '.base64_encode(self::KEY.':')));

        $this->get("/pembeli/pesanan/{$order->id}")->assertOk()
            ->assertSee('Pindai QRIS untuk membayar')->assertSee($payment->qr_url, false);
    }

    public function test_failed_charge_keeps_order_and_qr_can_be_created_again(): void
    {
        Http::fake([
            self::BASE.'/v2/charge' => Http::sequence()
                ->push(['status_code' => '500', 'status_message' => 'Internal error'], 500)
                ->push($this->chargeOk(), 200),
        ]);

        $this->checkoutQris()->assertRedirect()->assertSessionHas('warning');

        $order = Order::first();
        $this->assertNull($order->payment->qr_url);
        $this->get("/pembeli/pesanan/{$order->id}")->assertOk()->assertSee('QRIS belum dibuat')->assertSee('Buat QRIS');

        $this->post("/pembeli/pesanan/{$order->id}/qris")->assertSessionHas('success');
        $this->assertNotNull($order->payment->fresh()->qr_url);
    }

    public function test_status_check_confirms_payment_when_settled(): void
    {
        $this->fakeMidtrans($this->statusBody('settlement'));
        $this->checkoutQris();
        $order = Order::first();

        $this->getJson("/pembeli/pesanan/{$order->id}/qris/status")
            ->assertOk()->assertJson(['status' => 'dikonfirmasi', 'paid' => true, 'expired' => false]);

        $payment = $order->payment->fresh();
        $this->assertSame('dikonfirmasi', $payment->status);
        $this->assertNotNull($payment->confirmed_at);
    }

    public function test_status_check_keeps_waiting_while_pending(): void
    {
        $this->fakeMidtrans($this->statusBody('pending'));
        $this->checkoutQris();
        $order = Order::first();

        $this->getJson("/pembeli/pesanan/{$order->id}/qris/status")
            ->assertOk()->assertJson(['status' => 'menunggu', 'paid' => false, 'expired' => false]);
    }

    public function test_expired_qr_is_rejected_and_can_be_regenerated(): void
    {
        $this->fakeMidtrans($this->statusBody('expire'));
        $this->checkoutQris();
        $order = Order::first();
        $oldId = $order->payment->gateway_order_id;

        $this->getJson("/pembeli/pesanan/{$order->id}/qris/status")
            ->assertOk()->assertJson(['status' => 'ditolak', 'paid' => false, 'expired' => true]);

        $this->get("/pembeli/pesanan/{$order->id}")->assertSee('QRIS sudah kedaluwarsa')->assertSee('Buat QRIS Baru');

        $this->post("/pembeli/pesanan/{$order->id}/qris")->assertSessionHas('success');

        $payment = $order->payment->fresh();
        $this->assertSame('menunggu', $payment->status);
        $this->assertNotSame($oldId, $payment->gateway_order_id);
        $this->assertTrue($payment->expires_at->isFuture());
    }

    public function test_active_qr_is_not_created_twice(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $order = Order::first();
        $id = $order->payment->gateway_order_id;

        $this->post("/pembeli/pesanan/{$order->id}/qris")->assertSessionHas('success');

        $this->assertSame($id, $order->payment->fresh()->gateway_order_id);
        Http::assertSentCount(1);
    }

    public function test_webhook_with_valid_signature_confirms_payment(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $payment = Order::first()->payment;

        $this->postJson('/midtrans/notification', [
            'order_id' => $payment->gateway_order_id,
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'transaction_status' => 'settlement',
            'fraud_status' => 'accept',
            'signature_key' => $this->signature($payment->gateway_order_id, '200', '25000.00'),
        ])->assertOk();

        $this->assertSame('dikonfirmasi', $payment->fresh()->status);
    }

    public function test_webhook_with_invalid_signature_is_rejected(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $payment = Order::first()->payment;

        $this->postJson('/midtrans/notification', [
            'order_id' => $payment->gateway_order_id,
            'status_code' => '200',
            'gross_amount' => '25000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'palsu',
        ])->assertForbidden();

        $this->assertSame('menunggu', $payment->fresh()->status);
    }

    public function test_webhook_with_wrong_amount_does_not_confirm(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $payment = Order::first()->payment;

        $this->postJson('/midtrans/notification', [
            'order_id' => $payment->gateway_order_id,
            'status_code' => '200',
            'gross_amount' => '1000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->signature($payment->gateway_order_id, '200', '1000.00'),
        ])->assertOk();

        $this->assertSame('menunggu', $payment->fresh()->status);
    }

    public function test_webhook_for_unknown_order_is_acknowledged(): void
    {
        $this->postJson('/midtrans/notification', [
            'order_id' => 'TANIMART-999-x',
            'status_code' => '200',
            'gross_amount' => '1000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $this->signature('TANIMART-999-x', '200', '1000.00'),
        ])->assertOk();
    }

    public function test_farmer_can_confirm_order_only_after_qris_is_paid(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $order = Order::first();

        $this->actingAs($this->farmer)->patch("/petani/pesanan/{$order->id}/konfirmasi")->assertSessionHas('error');
        $this->assertSame('pending', $order->fresh()->status);

        $order->payment->update(['status' => 'dikonfirmasi', 'confirmed_at' => now()]);

        $this->patch("/petani/pesanan/{$order->id}/konfirmasi")->assertSessionHas('success');
        $this->assertSame('diproses', $order->fresh()->status);
    }

    public function test_farmer_cannot_confirm_or_reject_qris_payment_manually(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $payment = Order::first()->payment;

        $this->actingAs($this->farmer)->patch("/petani/pembayaran/{$payment->id}/konfirmasi")->assertSessionHas('error');
        $this->patch("/petani/pembayaran/{$payment->id}/tolak")->assertSessionHas('error');
        $this->assertSame('menunggu', $payment->fresh()->status);
    }

    public function test_cancelling_unpaid_qris_order_restores_stock_and_cancels_at_midtrans(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $order = Order::first();
        $gatewayId = $order->payment->gateway_order_id;

        $this->patch("/pembeli/pesanan/{$order->id}/batal")->assertSessionHas('success');

        $this->assertSame('dibatalkan', $order->fresh()->status);
        $this->assertSame('ditolak', $order->payment->fresh()->status);
        $this->assertSame(10, $this->product->fresh()->stock);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), "/v2/{$gatewayId}/cancel"));
    }

    public function test_paid_qris_order_cannot_be_cancelled_by_buyer(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $order = Order::first();
        $order->payment->update(['status' => 'dikonfirmasi', 'confirmed_at' => now()]);

        $this->patch("/pembeli/pesanan/{$order->id}/batal")->assertSessionHas('error');

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(7, $this->product->fresh()->stock);
    }

    public function test_farmer_rejecting_unpaid_qris_order_cancels_at_midtrans(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $order = Order::first();
        $gatewayId = $order->payment->gateway_order_id;

        $this->actingAs($this->farmer)->patch("/petani/pesanan/{$order->id}/tolak")->assertSessionHas('success');

        $this->assertSame('dibatalkan', $order->fresh()->status);
        $this->assertSame('ditolak', $order->payment->fresh()->status);
        $this->assertSame(10, $this->product->fresh()->stock);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), "/v2/{$gatewayId}/cancel"));
    }

    public function test_other_buyer_cannot_use_qris_endpoints(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $order = Order::first();
        $other = $this->user('pembeli', 'x@t.test');

        $this->actingAs($other)->post("/pembeli/pesanan/{$order->id}/qris")->assertNotFound();
        $this->getJson("/pembeli/pesanan/{$order->id}/qris/status")->assertNotFound();
    }

    public function test_status_endpoint_is_not_available_for_non_qris_payment(): void
    {
        Cart::create(['user_id' => $this->buyer->id, 'product_id' => $this->product->id, 'quantity' => 1]);
        $this->actingAs($this->buyer)->post('/pembeli/checkout', ['shipping_address' => 'Jl. Mawar No. 5, Bandung', 'method' => 'cod']);
        $order = Order::first();

        $this->getJson("/pembeli/pesanan/{$order->id}/qris/status")->assertNotFound();
        $this->post("/pembeli/pesanan/{$order->id}/qris")->assertSessionHas('error');
    }

    public function test_payment_labels_show_qris(): void
    {
        $this->fakeMidtrans();
        $this->checkoutQris();
        $order = Order::first();

        $this->get('/pembeli/pesanan')->assertOk()->assertSee('QRIS');
        $this->actingAs($this->farmer)->get('/petani/pembayaran')->assertOk()->assertSee('Otomatis saat pembeli membayar');
        $this->get("/petani/pesanan/{$order->id}")->assertOk()->assertSee('Menunggu pembeli membayar lewat QRIS');
    }
}
