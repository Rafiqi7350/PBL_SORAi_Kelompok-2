<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id',
        'supplier_product_id',
        'quantity',
        'quantity_delivered',
        'quantity_remaining',
        'fulfillment_item_status',
        'unit_price',
        'subtotal',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
            'quantity_delivered' => 'decimal:2',
            'quantity_remaining' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function supplierProduct(): BelongsTo
    {
        return $this->belongsTo(SupplierProduct::class);
    }

    /**
     * Hitung subtotal item pesanan secara presisi (qty * unit_price).
     */
    public static function computeSubtotal(float|int|string $quantity, float|int|string $unitPrice): float
    {
        return round((float) $quantity * (float) $unitPrice, 2);
    }

    public function getCalculatedSubtotalAttribute(): float
    {
        return self::computeSubtotal($this->quantity ?? 0, $this->unit_price ?? 0);
    }
}
