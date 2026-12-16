<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class SupplierProduct extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'supplier_id',
        'commodity_id',
        'price',
        'stock_capacity',
        'stock_status',
        'image_url',
        'description',
        'minimum_order',
        'is_halal_certified',
        'quality_grade',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'is_halal_certified' => 'boolean',
    ];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(SupplierProfile::class, 'supplier_id');
    }

    public function commodity(): BelongsTo
    {
        return $this->belongsTo(Commodity::class, 'commodity_id');
    }

    public function getEffectiveUnitAttribute(): string
    {
        return $this->commodity?->unit ?: 'kg';
    }

    public function getDisplayImageUrlAttribute(): ?string
    {
        $imageUrl = $this->image_url;

        if (empty($imageUrl) && ! empty($this->commodity?->photo)) {
            $imageUrl = '/storage/'.ltrim($this->commodity->photo, '/');
        }

        if (! empty($imageUrl)) {
            if (str_starts_with($imageUrl, 'http://') || str_starts_with($imageUrl, 'https://')) {
                return $imageUrl;
            }

            $relativePath = ltrim($imageUrl, '/');

            if (str_starts_with($relativePath, 'storage/')) {
                $storagePath = substr($relativePath, strlen('storage/'));
                if ($storagePath !== '' && Storage::disk('public')->exists($storagePath)) {
                    return route('media.public', ['path' => $storagePath], false);
                }

                if (file_exists(public_path($relativePath))) {
                    return '/'.$relativePath;
                }

                // Jika file fisik belum ada di storage lokal, fallback ke domain production sorai.web.id
                return 'https://sorai.web.id/'.$relativePath;
            }

            if (Storage::disk('public')->exists($relativePath)) {
                return route('media.public', ['path' => $relativePath], false);
            }

            if (file_exists(public_path($relativePath))) {
                return '/'.$relativePath;
            }

            return asset($imageUrl);
        }

        return null;
    }

    public function getDefaultFallbackImageUrlAttribute(): ?string
    {
        return null;
    }

    public function scopeTersedia($query)
    {
        return $query->where('stock_status', 'Tersedia');
    }

    public function scopeHalal($query)
    {
        return $query->where('is_halal_certified', true);
    }

    /**
     * Parse numeric stock capacity value if stored as a number or number-prefixed string.
     */
    public function parseNumericStockCapacity(): ?float
    {
        $raw = trim((string) ($this->stock_capacity ?? ''));
        if ($raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            return (float) $raw;
        }

        if (preg_match('/^([0-9]+(?:\.[0-9]+)?)/', $raw, $matches)) {
            return (float) $matches[1];
        }

        return null;
    }

    /**
     * Adjust numeric stock capacity by delta (negative to deduct, positive to restore).
     */
    public function adjustStock(float $delta): void
    {
        $current = $this->parseNumericStockCapacity();
        if ($current === null) {
            return;
        }

        $updated = max(0.0, $current + $delta);
        $formatted = floor($updated) == $updated
            ? (string) (int) $updated
            : rtrim(rtrim(number_format($updated, 2, '.', ''), '0'), '.');

        $raw = trim((string) ($this->stock_capacity ?? ''));
        $suffix = preg_replace('/^[0-9]+(?:\.[0-9]+)?/', '', $raw) ?? '';

        $this->stock_capacity = $formatted.$suffix;
        $this->stock_status = $updated > 0 ? 'Tersedia' : 'Stok Habis';
        $this->save();
    }
}
