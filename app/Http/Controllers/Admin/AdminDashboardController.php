<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Commodity;
use App\Models\CommodityCategory;
use App\Models\CommodityUnit;
use App\Models\Order;
use App\Models\Partnership;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class AdminDashboardController extends Controller
{
    /**
     * Display the main administrator control panel dashboard.
     */
    public function index(Request $request): View
    {
        $currentTab = $request->query('tab', 'dashboard');

        $userSearch = trim((string) $request->query('user_search', ''));
        $rawRoleFilter = strtoupper(trim((string) $request->query('user_role', 'ALL')));
        $userFilterRole = match ($rawRoleFilter) {
            'UMKM' => 'UMKM',
            'PEMASOK', 'SUPPLIER' => 'PEMASOK',
            default => 'ALL',
        };
        $rawStatusFilter = strtoupper(trim((string) $request->query('user_status', 'ALL')));
        $userFilterStatus = match ($rawStatusFilter) {
            'AKTIF', 'ACTIVE' => 'AKTIF',
            'PENDING_VERIFIKASI', 'PENDING' => 'PENDING_VERIFIKASI',
            'NONAKTIF', 'INACTIVE', 'SUSPENDED' => 'NONAKTIF',
            default => 'ALL',
        };

        // 1. Users list with profiles (filtered & paginated for performance)
        $usersQuery = User::with(['umkmProfile', 'supplierProfile'])
            ->select('users.*')
            ->selectSub(function ($query) {
                $query->from('users as u2')
                    ->whereIn('u2.role', ['umkm', 'supplier'])
                    ->where(function ($w) {
                        $w->whereRaw("COALESCE(u2.created_at, '1970-01-01 00:00:00') < COALESCE(users.created_at, '1970-01-01 00:00:00')")
                            ->orWhere(function ($tie) {
                                $tie->whereRaw("COALESCE(u2.created_at, '1970-01-01 00:00:00') = COALESCE(users.created_at, '1970-01-01 00:00:00')")
                                    ->whereColumn('u2.id', '<=', 'users.id');
                            });
                    })
                    ->selectRaw('count(*)');
            }, 'user_sequence')
            ->whereIn('role', ['umkm', 'supplier']);

        if ($userFilterRole === 'UMKM') {
            $usersQuery->where('role', 'umkm');
        } elseif ($userFilterRole === 'PEMASOK') {
            $usersQuery->where('role', 'supplier');
        }

        if ($userFilterStatus === 'AKTIF') {
            $usersQuery->whereRaw("LOWER(COALESCE(status, '')) IN ('active', 'aktif')");
        } elseif ($userFilterStatus === 'PENDING_VERIFIKASI') {
            $usersQuery->whereRaw("LOWER(COALESCE(status, '')) IN ('pending', 'pending_verifikasi')");
        } elseif ($userFilterStatus === 'NONAKTIF') {
            $usersQuery->whereRaw("LOWER(COALESCE(status, '')) NOT IN ('active', 'aktif', 'pending', 'pending_verifikasi')");
        }

        if ($userSearch !== '') {
            $searchTerm = '%'.mb_strtolower($userSearch).'%';
            $usersQuery->where(function ($q) use ($searchTerm) {
                $q->whereRaw('LOWER(email) LIKE ?', [$searchTerm])
                    ->orWhereHas('umkmProfile', function ($pq) use ($searchTerm) {
                        $pq->whereRaw('LOWER(business_name) LIKE ?', [$searchTerm])
                            ->orWhereRaw('LOWER(owner_name) LIKE ?', [$searchTerm]);
                    })
                    ->orWhereHas('supplierProfile', function ($pq) use ($searchTerm) {
                        $pq->whereRaw('LOWER(company_name) LIKE ?', [$searchTerm])
                            ->orWhereRaw('LOWER(owner_name) LIKE ?', [$searchTerm]);
                    });
            });
        }

        $dbUsers = $usersQuery
            ->latest('created_at')
            ->orderByDesc('id')
            ->paginate(10, ['*'], 'users_page')
            ->withQueryString();

        $users = $dbUsers->through(function ($u) {
            $name = $u->role === 'supplier'
                ? ($u->supplierProfile?->company_name ?? $u->supplierProfile?->owner_name ?? explode('@', $u->email)[0])
                : ($u->umkmProfile?->business_name ?? $u->umkmProfile?->owner_name ?? explode('@', $u->email)[0]);

            $ownerName = $u->role === 'supplier'
                ? ($u->supplierProfile?->owner_name ?? '')
                : ($u->umkmProfile?->owner_name ?? '');

            $phone = $u->role === 'supplier'
                ? ($u->supplierProfile?->phone ?? '081987654321')
                : ($u->umkmProfile?->phone ?? '081234567890');

            $statusFormatted = match (strtolower((string) $u->status)) {
                'active', 'aktif' => 'AKTIF',
                'pending', 'pending_verifikasi' => 'PENDING_VERIFIKASI',
                default => 'NONAKTIF',
            };

            $seq = (int) ($u->user_sequence ?? 0);
            $formattedId = 'USR-'.sprintf('%03d', $seq > 0 ? $seq : 1);

            return [
                'raw_id' => $u->id,
                'id' => $formattedId,
                'name' => $name,
                'search_text' => mb_strtolower(trim($name.' '.$ownerName.' '.$u->email.' '.$formattedId.' '.$u->id)),
                'type' => $u->role === 'supplier' ? 'PEMASOK' : 'UMKM',
                'email' => $u->email,
                'phone' => $phone,
                'status' => $statusFormatted,
                'registered' => $u->created_at ? $u->created_at->format('d/m/Y') : date('d/m/Y'),
            ];
        });

        // 2. Metrics & Counts (Agregasi database murni dalam 1 query efisien)
        $userStats = User::selectRaw("
            COUNT(CASE WHEN role = 'umkm' THEN 1 END) as total_umkm,
            COUNT(CASE WHEN role = 'umkm' AND status = 'active' THEN 1 END) as active_umkm,
            COUNT(CASE WHEN role = 'supplier' THEN 1 END) as total_suppliers,
            COUNT(CASE WHEN role = 'supplier' AND status = 'active' THEN 1 END) as active_suppliers,
            COUNT(CASE WHEN status IN ('pending', 'PENDING_VERIFIKASI') THEN 1 END) as pending_users
        ")->first();

        $totalUmkm = (int) ($userStats->total_umkm ?? 0);
        $activeUmkm = (int) ($userStats->active_umkm ?? 0);
        $totalSuppliers = (int) ($userStats->total_suppliers ?? 0);
        $activeSuppliers = (int) ($userStats->active_suppliers ?? 0);
        $pendingUsersCount = (int) ($userStats->pending_users ?? 0);
        $totalCategories = CommodityCategory::count();

        // 3. Donut Chart: Distribusi User (Berdasarkan Role)
        $totalUsers = max(1, $totalUmkm + $totalSuppliers);
        $umkmPercent = round(($totalUmkm / $totalUsers) * 100);
        $supplierPercent = round(($totalSuppliers / $totalUsers) * 100);

        $circumference = 240;
        if ($totalUmkm > 0 && $totalSuppliers > 0) {
            $availableLength = $circumference - 20;
            $umkmDash = max(20, round(($totalUmkm / $totalUsers) * $availableLength));
            $supplierDash = max(20, round(($totalSuppliers / $totalUsers) * $availableLength));
            $supplierOffset = -($umkmDash + 15);
        } elseif ($totalUmkm > 0) {
            $umkmDash = 230;
            $supplierDash = 0;
            $supplierOffset = 0;
        } elseif ($totalSuppliers > 0) {
            $umkmDash = 0;
            $supplierDash = 230;
            $supplierOffset = 0;
        } else {
            $umkmDash = 115;
            $supplierDash = 115;
            $supplierOffset = -125;
        }

        // 4. Komoditas per Kategori (Agregasi kelompok kategori acuan)
        $commodityCounts = Commodity::selectRaw('LOWER(category) as cat_lower, count(*) as count')
            ->groupBy('category')
            ->pluck('count', 'cat_lower');

        $dbCategories = CommodityCategory::orderBy('name')->get();
        $categories = $dbCategories->map(function ($cat, $index) use ($commodityCounts) {
            $count = (int) ($commodityCounts[strtolower($cat->name)] ?? 0);

            return [
                'id' => $cat->id,
                'name' => $cat->name,
                'code' => 'KAT-'.sprintf('%02d', $index + 1),
                'totalCommodities' => $count,
                'description' => $cat->description ?: 'Kategori komoditas bahan baku pangan standar.',
            ];
        });

        $maxCommodityCount = max(1, $categories->max('totalCommodities') ?: 1);

        // 5. Units & Total Commodities
        $dbUnits = CommodityUnit::latest()->get();
        $units = $dbUnits->map(function ($unit) {
            return [
                'id' => $unit->id,
                'name' => $unit->name,
                'symbol' => $unit->symbol ?: $unit->name,
                'type' => $unit->description ?: 'Standar',
            ];
        });
        $totalCommodities = Commodity::count();

        // 6. Pertumbuhan Pengguna (Berdasarkan pendaftaran per bulan di tahun berjalan)
        $currentYear = now()->year;
        $usersThisYear = User::select('created_at')
            ->whereYear('created_at', $currentYear)
            ->get();

        $monthCounts = array_fill(1, 12, 0);
        foreach ($usersThisYear as $u) {
            if ($u->created_at) {
                $monthCounts[(int) $u->created_at->format('n')]++;
            }
        }

        $maxGrowth = max(1, max($monthCounts));
        $monthlyBars = [];
        $shortMonthLabels = [1 => 'JAN', 2 => 'FEB', 3 => 'MAR', 4 => 'APR', 5 => 'MEI', 6 => 'JUN', 7 => 'JUL', 8 => 'AGU', 9 => 'SEP', 10 => 'OKT', 11 => 'NOV', 12 => 'DES'];

        $barIdx = 0;
        foreach ($monthCounts as $m => $cnt) {
            $barHeight = $cnt > 0 ? max(14, round(($cnt / $maxGrowth) * 85)) : 6;
            $x = 30 + ($barIdx * 22);
            $monthlyBars[] = [
                'month_num' => $m,
                'label' => $shortMonthLabels[$m],
                'count' => $cnt,
                'x' => $x,
                'y' => 120 - $barHeight,
                'height' => $barHeight,
                'is_current' => $m === (int) now()->format('n'),
            ];
            $barIdx++;
        }

        // 7. Tren Aktivitas Minggu Ini & Bulan Ini (Line Chart Wave Bezier)
        $buildWavePaths = function (array $points, int $baselineY = 215) {
            if (empty($points)) {
                return ['line' => '', 'area' => ''];
            }
            $path = "M {$points[0]['x']},{$points[0]['y']}";
            for ($i = 0; $i < count($points) - 1; $i++) {
                $p0 = $points[$i];
                $p1 = $points[$i + 1];
                $cx = round(($p0['x'] + $p1['x']) / 2);
                $path .= " C {$cx},{$p0['y']} {$cx},{$p1['y']} {$p1['x']},{$p1['y']}";
            }
            $lastX = end($points)['x'];
            $firstX = $points[0]['x'];
            $area = "{$path} L {$lastX},{$baselineY} L {$firstX},{$baselineY} Z";

            return ['line' => $path, 'area' => $area];
        };

        // Aktivitas 7 Hari Terakhir (Orders + Pendaftaran Pengguna)
        $weeklyDays = [];
        for ($i = 6; $i >= 0; $i--) {
            $dDate = now()->subDays($i)->format('Y-m-d');
            $dLabel = strtoupper(now()->subDays($i)->translatedFormat('D'));
            $weeklyDays[$dDate] = [
                'date' => $dDate,
                'label' => $dLabel,
                'count' => 0,
            ];
        }

        $recentOrders = Order::select('created_at')
            ->where('created_at', '>=', now()->subDays(6)->startOfDay())
            ->get();
        foreach ($recentOrders as $ord) {
            $d = $ord->created_at?->format('Y-m-d');
            if (isset($weeklyDays[$d])) {
                $weeklyDays[$d]['count']++;
            }
        }

        $recentRegs = User::select('created_at')
            ->where('created_at', '>=', now()->subDays(6)->startOfDay())
            ->get();
        foreach ($recentRegs as $reg) {
            $d = $reg->created_at?->format('Y-m-d');
            if (isset($weeklyDays[$d])) {
                $weeklyDays[$d]['count']++;
            }
        }

        $weeklyList = array_values($weeklyDays);
        $maxWeekly = max(5, max(array_column($weeklyList, 'count')));

        $weeklySvgPoints = [];
        foreach ($weeklyList as $idx => $item) {
            $x = 60 + ($idx * 100);
            $normalized = $item['count'] / $maxWeekly;
            $y = 195 - round($normalized * 155);
            $weeklySvgPoints[] = [
                'x' => $x,
                'y' => $y,
                'label' => $item['label'],
                'count' => $item['count'],
                'date' => $item['date'],
            ];
        }
        $weeklyCurve = $buildWavePaths($weeklySvgPoints);

        // Aktivitas Bulanan (12 Bulan untuk toggle tab 'Bulan')
        $monthlySvgPoints = [];
        foreach ($monthCounts as $m => $cnt) {
            $x = 50 + (($m - 1) * 55);
            $normalized = $cnt / $maxGrowth;
            $y = 195 - round($normalized * 155);
            $monthlySvgPoints[] = [
                'x' => $x,
                'y' => $y,
                'label' => $shortMonthLabels[$m],
                'count' => $cnt,
            ];
        }
        $monthlyCurve = $buildWavePaths($monthlySvgPoints);

        // 8. Aktivitas Terbaru (Logs Pengguna Riil dari Database)
        $recentUsers = User::with(['umkmProfile', 'supplierProfile'])
            ->latest('created_at')
            ->take(5)
            ->get();

        $systemLogs = $recentUsers->map(function ($u) {
            $isSupplier = $u->role === 'supplier';
            $name = $isSupplier
                ? ($u->supplierProfile?->company_name ?: ($u->supplierProfile?->owner_name ?: explode('@', $u->email)[0]))
                : ($u->umkmProfile?->business_name ?: ($u->umkmProfile?->owner_name ?: explode('@', $u->email)[0]));

            $roleLabel = $isSupplier ? 'Pemasok Bahan Baku' : ($u->role === 'umkm' ? 'Mitra Kuliner UMKM' : 'Administrator');

            $action = match (strtolower((string) $u->status)) {
                'active', 'aktif' => "Akun terverifikasi aktif ({$roleLabel})",
                'pending', 'pending_verifikasi' => "Pendaftaran baru menunggu verifikasi ({$roleLabel})",
                'inactive', 'nonaktif' => "Status akun dinonaktifkan ({$roleLabel})",
                'rejected', 'ditolak' => "Pendaftaran akun ditolak ({$roleLabel})",
                default => "Pendaftaran akun baru ({$roleLabel})",
            };

            return [
                'id' => 'USR-'.strtoupper(substr((string) $u->id, 0, 8)),
                'actor' => $name,
                'role' => $u->role,
                'status' => $u->status,
                'action' => $action,
                'detail' => 'Status verifikasi: '.strtoupper((string) $u->status).' • '.$u->email,
                'timestamp' => $u->created_at ? $u->created_at->diffForHumans() : 'Baru saja',
                'raw_time' => $u->created_at ? $u->created_at->format('d/m/Y H:i') : '-',
            ];
        })->toArray();

        return view('admin.dashboard', compact(
            'currentTab',
            'userSearch',
            'userFilterRole',
            'userFilterStatus',
            'users',
            'totalUmkm',
            'activeUmkm',
            'totalSuppliers',
            'activeSuppliers',
            'pendingUsersCount',
            'totalCategories',
            'totalUsers',
            'umkmPercent',
            'supplierPercent',
            'umkmDash',
            'supplierDash',
            'supplierOffset',
            'categories',
            'maxCommodityCount',
            'units',
            'totalCommodities',
            'monthlyBars',
            'weeklySvgPoints',
            'weeklyCurve',
            'monthlySvgPoints',
            'monthlyCurve',
            'maxWeekly',
            'maxGrowth',
            'systemLogs'
        ));
    }

    /**
     * Update user account status (active, pending, inactive, rejected).
     */
    public function updateUserStatus(Request $request, string $id): RedirectResponse
    {
        $validated = $request->validate([
            'status' => 'required|string|in:active,pending,inactive,rejected,AKTIF,PENDING_VERIFIKASI,NONAKTIF,REJECTED',
            'rejection_reason' => 'required_if:status,rejected,REJECTED|nullable|string|max:1000',
        ], [
            'status.in' => 'Status akun tidak valid. Pilih status yang diizinkan.',
            'rejection_reason.required_if' => 'Alasan penolakan wajib diisi saat menolak akun.',
        ]);

        $user = User::findOrFail($id);

        $mappedStatus = match (strtoupper($validated['status'])) {
            'AKTIF', 'ACTIVE' => 'active',
            'PENDING_VERIFIKASI', 'PENDING' => 'pending',
            'REJECTED' => 'rejected',
            default => 'inactive',
        };

        $user->status = $mappedStatus;

        if (Schema::hasColumn('users', 'rejection_reason')) {
            $user->rejection_reason = $mappedStatus === 'rejected'
                ? trim((string) ($validated['rejection_reason'] ?? ''))
                : null;
        }

        if (Schema::hasColumn('users', 'verifier_id')) {
            $user->verifier_id = Auth::id();
        }

        if (Schema::hasColumn('users', 'verified_at')) {
            $user->verified_at = now();
        }

        $user->save();

        $displayStatus = match ($mappedStatus) {
            'active' => 'AKTIF',
            'pending' => 'PENDING_VERIFIKASI',
            'rejected' => 'DITOLAK',
            default => 'NONAKTIF',
        };

        return redirect()->route('admin.dashboard', ['tab' => 'users'])
            ->with('success', "✓ Status akun {$user->email} berhasil diperbarui menjadi {$displayStatus}.");
    }

    /**
     * Check if system data has updates for admin live-sync polling.
     */
    public function checkUpdates(Request $request): JsonResponse
    {
        $latestUserUpdate = User::max('updated_at');
        $usersCount = User::count();
        $pendingUsersCount = User::whereRaw("LOWER(COALESCE(status, '')) IN ('pending', 'pending_verifikasi')")->count();

        $latestCommodityUpdate = Commodity::max('updated_at');
        $commoditiesCount = Commodity::count();

        $latestCategoryUpdate = CommodityCategory::max('updated_at');
        $categoriesCount = CommodityCategory::count();

        $latestUnitUpdate = CommodityUnit::max('updated_at');
        $unitsCount = CommodityUnit::count();

        $latestOrderUpdate = Order::max('updated_at');
        $ordersCount = Order::count();

        $latestPartnershipUpdate = Partnership::max('updated_at');
        $partnershipsCount = Partnership::count();

        $stateFingerprint = md5(implode('|', [
            $latestUserUpdate,
            $usersCount,
            $pendingUsersCount,
            $latestCommodityUpdate,
            $commoditiesCount,
            $latestCategoryUpdate,
            $categoriesCount,
            $latestUnitUpdate,
            $unitsCount,
            $latestOrderUpdate,
            $ordersCount,
            $latestPartnershipUpdate,
            $partnershipsCount,
        ]));

        return response()->json([
            'updated' => true,
            'fingerprint' => $stateFingerprint,
        ]);
    }
}
