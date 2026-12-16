<?php

namespace App\Support;

class PhoneFormatter
{
    /**
     * Normalisasi nomor WhatsApp Indonesia ke format lokal standar (08...).
     * Karakter huruf tetap dipertahankan agar dapat ditolak oleh validator numerik.
     */
    public static function normalize(?string $phone): string
    {
        $cleaned = preg_replace('/[\s\-\.\(\)]+/', '', trim((string) $phone)) ?? '';

        if ($cleaned === '') {
            return '';
        }

        if (str_starts_with($cleaned, '+62')) {
            $cleaned = '0'.substr($cleaned, 3);
        } elseif (str_starts_with($cleaned, '62') && strlen($cleaned) >= 10) {
            $cleaned = '0'.substr($cleaned, 2);
        }

        return $cleaned;
    }
}
