<?php

namespace App\Support;

class InputSanitizer
{
    /**
     * Bersihkan tag berbahaya (script/style), inline event handler, dan tag HTML
     * sambil mempertahankan teks normal serta tanda baca standar.
     */
    public static function sanitize(?string $input): string
    {
        if ($input === null || $input === '') {
            return '';
        }

        // Hapus blok <script>...</script> dan <style>...</style> beserta isinya
        $cleaned = preg_replace('/<\s*(script|style)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', '', $input) ?? $input;

        // Hapus atribut inline event handler (onerror, onload, onclick, dll.) sebelum strip_tags
        $cleaned = preg_replace('/\bon[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $cleaned) ?? $cleaned;

        // Hapus URI berbahaya seperti javascript: atau vbscript:
        $cleaned = preg_replace('/\b(?:javascript|vbscript)\s*:/i', '', $cleaned) ?? $cleaned;

        // Hapus sisa tag HTML/XML tanpa meng-encode karakter normal seperti &
        $cleaned = strip_tags($cleaned);

        // Rapikan spasi berlebih akibat penghapusan tag/script
        $cleaned = preg_replace('/[ \t]{2,}/', ' ', $cleaned) ?? $cleaned;

        return trim($cleaned);
    }
}
