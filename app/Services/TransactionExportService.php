<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\SupplierProfile;
use App\Support\CurrencyFormatter;
use Carbon\Carbon;

class TransactionExportService
{
    /** @var array<int, string> */
    private const PAID_STATUSES = ['PAID', 'SETTLEMENT', 'CAPTURE', 'SUCCESS', 'LUNAS'];

    /**
     * Susun dataset ekspor transaksi pemasok beserta ringkasan nominal dan string CSV aman.
     *
     * @return array{
     *     headers: array<int, string>,
     *     rows: array<int, array<string, mixed>>,
     *     csv: string,
     *     summary: array{
     *         total_count: int,
     *         total_amount: float,
     *         total_paid_amount: float,
     *         total_unpaid_amount: float,
     *         total_amount_formatted: string
     *     }
     * }
     */
    public function buildExportDataset(
        SupplierProfile $supplier,
        ?string $startDate = null,
        ?string $endDate = null,
        ?string $status = 'all'
    ): array {
        $headers = [
            'No. Invoice',
            'Kode Pesanan',
            'Tanggal',
            'Mitra UMKM',
            'Komoditas',
            'Nominal',
            'Status',
            'Catatan',
        ];

        $payments = Payment::with([
            'order.partnership.umkm',
            'order.items.supplierProduct.commodity',
        ])
            ->whereHas('order.partnership', function ($q) use ($supplier): void {
                $q->where('supplier_id', $supplier->id);
            })
            ->latest('created_at')
            ->get();

        $startCarbon = $startDate ? Carbon::parse($startDate)->startOfDay() : null;
        $endCarbon = $endDate ? Carbon::parse($endDate)->endOfDay() : null;
        $normalizedStatus = strtolower(trim((string) ($status ?? 'all')));

        $filtered = $payments->filter(function (Payment $payment) use ($startCarbon, $endCarbon, $normalizedStatus): bool {
            $effectiveDate = Carbon::parse($payment->paid_at ?? $payment->transaction_time ?? $payment->created_at ?? now());

            if ($startCarbon !== null && $effectiveDate->lt($startCarbon)) {
                return false;
            }

            if ($endCarbon !== null && $effectiveDate->gt($endCarbon)) {
                return false;
            }

            $rawUpper = strtoupper((string) $payment->payment_status);
            $isPaid = $payment->isPaid();

            if ($normalizedStatus === '' || $normalizedStatus === 'all') {
                return true;
            }

            if ($normalizedStatus === 'paid') {
                return $isPaid;
            }

            if ($normalizedStatus === 'unpaid') {
                return ! $isPaid;
            }

            return $rawUpper === strtoupper($normalizedStatus);
        })->values();

        $rows = [];
        $totalAmount = 0.0;
        $totalPaidAmount = 0.0;
        $totalUnpaidAmount = 0.0;

        foreach ($filtered as $payment) {
            /** @var Payment $payment */
            $order = $payment->order;
            $umkm = $order?->partnership?->umkm;
            $commodity = $order?->items?->first()?->supplierProduct?->commodity;
            $amount = round((float) $payment->amount, 2);
            $isPaid = $payment->isPaid();
            $effectiveDate = Carbon::parse($payment->paid_at ?? $payment->transaction_time ?? $payment->created_at ?? now());

            $totalAmount += $amount;
            if ($isPaid) {
                $totalPaidAmount += $amount;
            } else {
                $totalUnpaidAmount += $amount;
            }

            $rows[] = [
                'invoice_number' => self::escapeCsvFormula($payment->resolvedInvoiceNumber()),
                'order_code' => self::escapeCsvFormula($payment->resolvedOrderCode()),
                'date' => $effectiveDate->format('Y-m-d'),
                'customer_name' => self::escapeCsvFormula($umkm?->business_name ?: ($umkm?->owner_name ?: 'Mitra UMKM')),
                'commodity_name' => self::escapeCsvFormula($commodity?->name ?: 'Komoditas Pangan'),
                'amount' => $amount,
                'amount_formatted' => CurrencyFormatter::formatRupiah($amount),
                'status' => $isPaid ? 'PAID' : strtoupper((string) ($payment->payment_status ?: 'UNPAID')),
                'notes' => self::escapeCsvFormula($payment->notes ?: '-'),
            ];
        }

        $csvLines = [$this->encodeCsvLine($headers)];
        foreach ($rows as $row) {
            $csvLines[] = $this->encodeCsvLine([
                $row['invoice_number'],
                $row['order_code'],
                $row['date'],
                $row['customer_name'],
                $row['commodity_name'],
                $row['amount_formatted'],
                $row['status'],
                $row['notes'],
            ]);
        }

        $totalAmountRounded = round($totalAmount, 2);

        return [
            'headers' => $headers,
            'rows' => $rows,
            'csv' => implode("\n", $csvLines),
            'summary' => [
                'total_count' => count($rows),
                'total_amount' => $totalAmountRounded,
                'total_paid_amount' => round($totalPaidAmount, 2),
                'total_unpaid_amount' => round($totalUnpaidAmount, 2),
                'total_amount_formatted' => CurrencyFormatter::formatRupiah($totalAmountRounded),
            ],
        ];
    }

    /**
     * Lindungi sel CSV dari serangan Formula Injection (=, +, -, @, tab, CR).
     */
    public static function escapeCsvFormula(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str === '') {
            return '';
        }

        if (preg_match('/^[=+\-@\t\r]/', $str) === 1) {
            return "'".$str;
        }

        return $str;
    }

    /**
     * @param  array<int, string>  $cells
     */
    private function encodeCsvLine(array $cells): string
    {
        $escaped = array_map(function (string $cell): string {
            $safe = self::escapeCsvFormula($cell);

            return '"'.str_replace('"', '""', $safe).'"';
        }, $cells);

        return implode(',', $escaped);
    }
}

