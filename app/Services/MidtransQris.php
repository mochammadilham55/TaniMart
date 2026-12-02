<?php

namespace App\Services;

use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MidtransQris
{
    public static function enabled(): bool
    {
        return filled(config('midtrans.server_key'));
    }

    public function charge(Payment $payment): Payment
    {
        if (! self::enabled()) {
            throw new RuntimeException('Midtrans belum dikonfigurasi (MIDTRANS_SERVER_KEY kosong).');
        }

        if ($payment->gateway_order_id && $payment->status === Payment::STATUS_MENUNGGU) {
            $this->cancel($payment);
        }

        $minutes = max(1, (int) config('midtrans.qris_expiry_minutes'));
        $gatewayOrderId = 'TANIMART-'.$payment->order_id.'-'.now()->format('ymdHis').Str::lower(Str::random(3));

        $response = $this->client()->post('/v2/charge', [
            'payment_type' => 'qris',
            'transaction_details' => [
                'order_id' => $gatewayOrderId,
                'gross_amount' => $this->amount($payment),
            ],
            'qris' => ['acquirer' => 'gopay'],
            'custom_expiry' => ['expiry_duration' => $minutes, 'unit' => 'minute'],
        ]);

        $data = $response->json() ?? [];

        if (! in_array((string) ($data['status_code'] ?? ''), ['200', '201'], true)) {
            throw new RuntimeException('Midtrans menolak permintaan QRIS: '.($data['status_message'] ?? 'HTTP '.$response->status()));
        }

        $action = collect($data['actions'] ?? [])->firstWhere('name', 'generate-qr-code');

        $payment->update([
            'gateway_order_id' => $gatewayOrderId,
            'qr_url' => $action['url'] ?? null,
            'qr_string' => $data['qr_string'] ?? null,
            'expires_at' => now()->addMinutes($minutes),
            'status' => Payment::STATUS_MENUNGGU,
            'confirmed_at' => null,
        ]);

        return $payment;
    }

    public function syncStatus(Payment $payment): Payment
    {
        if (! self::enabled() || ! $payment->gateway_order_id) {
            return $payment;
        }

        $data = $this->client()->get("/v2/{$payment->gateway_order_id}/status")->json() ?? [];

        if (($data['status_code'] ?? null) === '404') {
            return $payment;
        }

        return $this->apply($payment, $data);
    }

    public function applyNotification(array $data): bool
    {
        $expected = hash('sha512',
            ($data['order_id'] ?? '').($data['status_code'] ?? '').($data['gross_amount'] ?? '').config('midtrans.server_key'));

        if (! self::enabled() || ! hash_equals($expected, (string) ($data['signature_key'] ?? ''))) {
            return false;
        }

        $payment = Payment::where('gateway_order_id', (string) ($data['order_id'] ?? ''))->first();

        if ($payment) {
            $this->apply($payment, $data);
        }

        return true;
    }

    public function cancel(Payment $payment): void
    {
        if (! self::enabled() || ! $payment->gateway_order_id) {
            return;
        }

        try {
            $this->client()->post("/v2/{$payment->gateway_order_id}/cancel");
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function apply(Payment $payment, array $data): Payment
    {
        $status = $data['transaction_status'] ?? null;
        $fraud = $data['fraud_status'] ?? 'accept';

        $paid = $status === 'settlement' || ($status === 'capture' && $fraud === 'accept');
        $failed = in_array($status, ['deny', 'cancel', 'expire', 'failure'], true);

        if ($paid && $payment->status !== Payment::STATUS_DIKONFIRMASI) {
            if (isset($data['gross_amount']) && (int) round((float) $data['gross_amount']) !== $this->amount($payment)) {
                Log::warning('Nominal Midtrans tidak sesuai dengan tagihan.', ['payment_id' => $payment->id]);

                return $payment;
            }

            $payment->update(['status' => Payment::STATUS_DIKONFIRMASI, 'confirmed_at' => now()]);
        } elseif ($failed && $payment->status === Payment::STATUS_MENUNGGU) {
            $payment->update(['status' => Payment::STATUS_DITOLAK, 'confirmed_at' => null]);
        }

        return $payment;
    }

    private function amount(Payment $payment): int
    {
        return (int) round((float) $payment->amount);
    }

    private function client(): PendingRequest
    {
        $base = config('midtrans.is_production') ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';

        return Http::baseUrl($base)
            ->withBasicAuth((string) config('midtrans.server_key'), '')
            ->acceptJson()
            ->asJson()
            ->timeout(15);
    }
}
