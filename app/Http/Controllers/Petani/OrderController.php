<?php

namespace App\Http\Controllers\Petani;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\MidtransQris;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $orders = Order::forFarmer(auth()->id())
            ->status($request->query('status'))
            ->with(['buyer', 'payment', 'items.product'])
            ->latest()
            ->paginate(10)
            ->withQueryString();

        return view('petani.orders.index', ['orders' => $orders]);
    }

    public function show(int $id)
    {
        $order = $this->findOrder($id)->load(['buyer', 'items.product', 'payment']);

        return view('petani.orders.show', ['order' => $order]);
    }

    public function confirm(int $id): RedirectResponse
    {
        $order = $this->findOrder($id)->load('payment');

        if ($order->status !== Order::STATUS_PENDING) {
            return back()->with('error', 'Hanya pesanan Pending yang dapat dikonfirmasi.');
        }

        $payment = $order->payment;
        if ($payment?->method === Payment::METHOD_TRANSFER && $payment->status !== Payment::STATUS_DIKONFIRMASI) {
            return back()->with('error', 'Konfirmasi pembayaran transfer terlebih dahulu di menu Pembayaran.');
        }

        if ($payment?->isQris() && $payment->status !== Payment::STATUS_DIKONFIRMASI) {
            return back()->with('error', 'Pembeli belum membayar lewat QRIS. Pesanan bisa dikonfirmasi setelah pembayaran terkonfirmasi otomatis.');
        }

        $order->update(['status' => Order::STATUS_DIPROSES]);

        return back()->with('success', 'Pesanan dikonfirmasi dan siap dikemas.');
    }

    public function reject(int $id): RedirectResponse
    {
        $order = $this->findOrder($id);

        if ($order->status !== Order::STATUS_PENDING) {
            return back()->with('error', 'Hanya pesanan Pending yang dapat ditolak.');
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

        $payment = $order->payment;
        if ($payment?->isQris()) {
            if ($payment->status === Payment::STATUS_DIKONFIRMASI) {
                return back()->with('success', 'Pesanan ditolak dan stok dikembalikan. Pembeli sudah membayar lewat QRIS, lakukan pengembalian dana lewat dashboard Midtrans.');
            }

            app(MidtransQris::class)->cancel($payment);
        }

        return back()->with('success', 'Pesanan ditolak dan stok dikembalikan.');
    }

    private function findOrder(int $id): Order
    {
        return Order::forFarmer(auth()->id())->findOrFail($id);
    }
}
