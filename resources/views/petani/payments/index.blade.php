@extends('layouts.app')

@section('title', 'Pembayaran')
@section('heading', 'Pembayaran')

@section('content')
    <div class="d-flex flex-wrap gap-2 mb-4">
        <a href="{{ route('petani.payments.index') }}" @class(['filter-pill', 'active' => ! request('status')])>Semua</a>
        @foreach (['menunggu', 'dikonfirmasi', 'ditolak'] as $s)
            <a href="{{ route('petani.payments.index', ['status' => $s]) }}" @class(['filter-pill', 'active' => request('status') === $s])>{{ ucfirst($s) }}</a>
        @endforeach
    </div>

    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead>
                    <tr><th>Pesanan</th><th>Jumlah</th><th>Metode</th><th>Bukti</th><th>Status</th><th class="text-end">Aksi</th></tr>
                </thead>
                <tbody>
                    @forelse ($payments as $p)
                        <tr>
                            <td class="fw-medium"><a href="{{ route('petani.orders.show', $p->order_id) }}" class="text-decoration-none">#{{ $p->order_id }}</a>
                                <span class="d-block small fw-normal text-secondary">{{ $p->order->buyer->name }}</span></td>
                            <td>Rp {{ number_format($p->amount, 0, ',', '.') }}</td>
                            <td>{{ $p->methodLabel() }}</td>
                            <td>
                                @if ($p->proof_image)
                                    <a href="{{ asset('storage/'.$p->proof_image) }}" target="_blank" rel="noopener">Lihat bukti</a>
                                @else <span class="text-secondary">-</span> @endif
                            </td>
                            <td><x-badge :status="$p->status" /></td>
                            <td>
                                @if ($p->method === 'cod' || $p->isQris())
                                    @if ($p->status === 'menunggu')
                                        <span class="small text-secondary d-block text-end">{{ $p->isQris() ? 'Otomatis saat pembeli membayar' : 'Otomatis saat pesanan diterima' }}</span>
                                    @endif
                                @elseif ($p->status === 'menunggu' && $p->order->status === 'pending' && $p->proof_image)
                                    <div class="d-flex justify-content-end gap-2">
                                        <form method="POST" action="{{ route('petani.payments.confirm', $p->id) }}">@csrf @method('PATCH')
                                            <button class="btn btn-primary btn-sm fw-semibold">Konfirmasi</button></form>
                                        <form method="POST" action="{{ route('petani.payments.reject', $p->id) }}">@csrf @method('PATCH')
                                            <button class="btn btn-outline-danger btn-sm fw-semibold">Tolak</button></form>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-5 text-center text-secondary">{{ request('status') ? 'Tidak ada pembayaran berstatus '.request('status').'.' : 'Belum ada pembayaran. Pembayaran muncul setelah pembeli checkout produk Anda.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="mt-4">{{ $payments->links() }}</div>
@endsection
