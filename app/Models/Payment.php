<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'shipment_batch',
        'invoice_number',
        'shipment_confirmation_id',
        'midtrans_transaction_id',
        'payment_method',
        'amount',
        'quantity_billed',
        'payment_status',
        'notes',
        'transaction_time',
        'due_date',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'shipment_batch' => 'integer',
            'amount' => 'decimal:2',
            'quantity_billed' => 'decimal:2',
            'transaction_time' => 'datetime',
            'due_date' => 'date',
            'paid_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function shipmentConfirmation(): BelongsTo
    {
        return $this->belongsTo(ShipmentConfirmation::class);
    }

    public function isPaid(): bool
    {
        return in_array(strtoupper((string) $this->payment_status), ['PAID', 'SETTLEMENT', 'CAPTURE', 'SUCCESS', 'LUNAS']);
    }

    /**
     * Kembalikan nomor invoice unik; ganti format lama berbasis prefix timestamp UUIDv7 jika masih tersimpan.
     */
    public function resolvedInvoiceNumber(): string
    {
        $orderId = (string) ($this->order_id ?? $this->id);
        $batch = (int) ($this->shipment_batch ?? 1);
        $legacyPrefix = 'INV/'.strtoupper(substr($orderId, 0, 8)).'/B'.$batch;

        if ($this->invoice_number && strtoupper((string) $this->invoice_number) !== $legacyPrefix) {
            return (string) $this->invoice_number;
        }

        return 'INV/'.Order::shortCode($orderId).'/B'.$batch;
    }

    /**
     * Kembalikan kode pesanan unik dengan tahun pembuatan.
     */
    public function resolvedOrderCode(): string
    {
        $year = $this->created_at ? $this->created_at->format('Y') : date('Y');
        $orderId = (string) ($this->order_id ?? $this->id);

        return 'ORD-'.$year.'-'.Order::shortCode($orderId, 6);
    }
}
