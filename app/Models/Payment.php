<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['order_id', 'amount', 'method', 'status', 'proof_image', 'confirmed_at', 'gateway_order_id', 'qr_url', 'qr_string', 'expires_at'])]
class Payment extends Model
{
    public const METHOD_TRANSFER = 'transfer';
    public const METHOD_COD = 'cod';
    public const METHOD_QRIS = 'qris';

    public const STATUS_MENUNGGU = 'menunggu';
    public const STATUS_DIKONFIRMASI = 'dikonfirmasi';
    public const STATUS_DITOLAK = 'ditolak';

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'confirmed_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function isQris(): bool
    {
        return $this->method === self::METHOD_QRIS;
    }

    public function hasActiveQr(): bool
    {
        return $this->isQris()
            && $this->status === self::STATUS_MENUNGGU
            && filled($this->qr_url)
            && $this->expires_at?->isFuture() === true;
    }

    public function methodLabel(bool $long = false): string
    {
        return match ($this->method) {
            self::METHOD_COD => $long ? 'Bayar di Tempat (COD)' : 'COD',
            self::METHOD_QRIS => $long ? 'QRIS (Midtrans)' : 'QRIS',
            default => $long ? 'Transfer Bank' : 'Transfer',
        };
    }
}
