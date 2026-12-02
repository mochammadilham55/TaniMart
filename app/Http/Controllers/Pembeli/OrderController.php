<?php

namespace App\Http\Controllers\Pembeli;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\MidtransQris;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $orders = auth()->user()->orders()
            ->status($request->query('status'))
            ->with(['items.product', 'payment'])
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('pembeli.orders.index', ['orders' => $orders]);
    }

    public function show(Order $order)
    {
        $this->authorizeOwner($order);

        $order->load(['items.product.farmer', 'payment']);

        return view('pembeli.orders.show', ['order' => $order]);
    }

    public function uploadProof(Request $request, Order $order): RedirectResponse
    {
        $this->authorizeOwner($order);
        $payment = $order->payment;

        if (! $payment || $payment->method !== 'transfer'
            || $order->status !== Order::STATUS_PENDING
            || $payment->status === Payment::STATUS_DIKONFIRMASI) {
            return back()->with('error', 'Bukti pembayaran tidak dapat diunggah untuk pesanan ini.');
        }

        $request->validate([
            'proof_image' => ['required', 'image', 'mimes:jpg,jpeg,png', 'max:2048'],
        ], [
            'proof_image.required' => 'Pilih file bukti pembayaran.',
            'proof_image.image' => 'File harus berupa gambar.',
            'proof_image.mimes' => 'Format yang diizinkan: JPG atau PNG.',
            'proof_image.max' => 'Ukuran file maksimal 2 MB.',
        ]);

        if ($payment->proof_image) {
            Storage::disk('public')->delete($payment->proof_image);
        }

        $payment->update([
            'proof_image' => $request->file('proof_image')->store('payment-proofs', 'public'),
            'status' => Payment::STATUS_MENUNGGU,
        ]);

        return back()->with('success', 'Bukti pembayaran terkirim. Menunggu konfirmasi petani.');
    }

    public function cancel(Order $order): RedirectResponse
    {
        $this->authorizeOwner($order);

        if ($order->status !== Order::STATUS_PENDING) {
            return back()->with('error', 'Hanya pesanan berstatus Pending yang dapat dibatalkan.');
        }

        if ($order->payment?->isQris() && $order->payment->status === Payment::STATUS_DIKONFIRMASI) {
            return back()->with('error', 'Pesanan sudah dibayar lewat QRIS dan tidak dapat dibatalkan sendiri. Hubungi petani.');
        }

        DB::transaction(function () use ($order) {
            foreach ($order->items()->with('product')->get() as $item) {
                $item->product->increment('stock', $item->quantity);
            }
            $order->update(['status' => Order::STATUS_DIBATALKAN]);

            $payment = $order->payment;
            if ($payment && ($payment->method === Payment::METHOD_COD
                || ($payment->isQris() && $payment->status !== Payment::STATUS_DIKONFIRMASI))) {
                $payment->update(['status' => Payment::STATUS_DITOLAK]);
            }
        });

        if ($order->payment?->isQris()) {
            app(MidtransQris::class)->cancel($order->payment);
        }

        return back()->with('success', 'Pesanan dibatalkan.');
    }

    public function qris(Order $order, MidtransQris $gateway): RedirectResponse
    {
        $this->authorizeOwner($order);

        $payment = $order->payment;

        if (! $payment?->isQris() || $order->status !== Order::STATUS_PENDING || $payment->status === Payment::STATUS_DIKONFIRMASI) {
            return back()->with('error', 'QRIS tidak dapat dibuat untuk pesanan ini.');
        }

        if (! MidtransQris::enabled()) {
            return back()->with('error', 'Pembayaran QRIS belum diaktifkan.');
        }

        if ($payment->hasActiveQr()) {
            return back()->with('success', 'QRIS Anda masih berlaku. Silakan pindai untuk membayar.');
        }

        try {
            $gateway->charge($payment);
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', 'QRIS gagal dibuat. Coba lagi beberapa saat.');
        }

        return back()->with('success', 'QRIS dibuat. Silakan pindai untuk membayar.');
    }

    public function qrisStatus(Order $order, MidtransQris $gateway): JsonResponse
    {
        $this->authorizeOwner($order);

        $payment = $order->payment;
        abort_unless($payment?->isQris(), 404);

        if ($payment->status === Payment::STATUS_MENUNGGU && $payment->gateway_order_id) {
            try {
                $payment = $gateway->syncStatus($payment);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'status' => $payment->status,
            'paid' => $payment->status === Payment::STATUS_DIKONFIRMASI,
            'expired' => $payment->status === Payment::STATUS_DITOLAK || $payment->expires_at?->isPast() === true,
        ]);
    }

    public function complete(Order $order): RedirectResponse
    {
        $this->authorizeOwner($order);

        if ($order->status !== Order::STATUS_DIKIRIM) {
            return back()->with('error', 'Pesanan belum dalam status Dikirim.');
        }

        $order->markCompleted();

        return back()->with('success', 'Terima kasih! Pesanan ditandai selesai.');
    }

    private function authorizeOwner(Order $order): void
    {
        abort_unless($order->user_id === auth()->id(), 404);
    }
}
