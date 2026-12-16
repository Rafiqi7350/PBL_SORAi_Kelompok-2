<?php

namespace App\Support;

class CurrencyFormatter
{
    /**
     * Format angka nominal ke dalam format mata uang Rupiah tanpa artefak floating-point.
     */
    public static function formatRupiah(float|int|string $amount): string
    {
        $rounded = (int) round(round((float) $amount, 2), 0, PHP_ROUND_HALF_UP);
        $prefix = $rounded < 0 ? '-Rp ' : 'Rp ';

        return $prefix.number_format(abs($rounded), 0, ',', '.');
    }
}

