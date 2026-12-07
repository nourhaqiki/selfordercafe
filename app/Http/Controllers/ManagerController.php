<?php

namespace App\Http\Controllers;

use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StoreSetting;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ManagerController extends Controller
{
    public function dashboard(): View
    {
        $today = Carbon::today();

        $todayRevenue = Order::whereIn('status', [Order::STATUS_PAID, Order::STATUS_PREPARING, Order::STATUS_COMPLETED])
            ->whereDate('paid_at', $today)
            ->sum('total_amount');

        $todayOrdersCount = Order::whereDate('created_at', $today)->count();
        $todayPaidOrdersCount = Order::whereIn('status', [Order::STATUS_PAID, Order::STATUS_PREPARING, Order::STATUS_COMPLETED])
            ->whereDate('paid_at', $today)
            ->count();

        $totalMenus = Menu::count();
        $availableMenus = Menu::where('is_available', true)->count();
        $totalTables = CafeTable::where('is_active', true)->count();

        $isOrderPaused = StoreSetting::isOrderPaused();

        // Top 5 selling items
        $topItems = OrderItem::selectRaw('menu_name, SUM(quantity) as total_qty, SUM(subtotal) as total_sales')
            ->groupBy('menu_name')
            ->orderByDesc('total_qty')
            ->limit(5)
            ->get();

        // Recent orders (today only)
        $recentOrders = Order::with('items')->today()->latest()->limit(8)->get();

        return view('manager.dashboard', compact(
            'todayRevenue',
            'todayOrdersCount',
            'todayPaidOrdersCount',
            'totalMenus',
            'availableMenus',
            'totalTables',
            'isOrderPaused',
            'topItems',
            'recentOrders'
        ));
    }

    public function toggleTraffic(Request $request): RedirectResponse
    {
        $current = StoreSetting::isOrderPaused();
        $newVal = $current ? '0' : '1';
        StoreSetting::set('is_order_paused', $newVal);

        $statusText = $newVal === '1' ? 'DIJEDA SEMENTARA (Pause Order)' : 'DIBUKA NORMAL';
        return back()->with('success', "Status penerimaan pesanan cafe berhasil diubah menjadi: {$statusText}.");
    }

    // --- MENU MASTER DATA MANAGEMENT ---

    public function menuIndex(Request $request): View
    {
        $query = Menu::with('category');

        if ($request->has('category') && $request->query('category') !== 'all') {
            $query->where('category_id', $request->query('category'));
        }

        if ($request->has('q') && trim($request->query('q')) !== '') {
            $keyword = trim($request->query('q'));
            $query->where('name', 'like', "%{$keyword}%");
        }

        $menus = $query->orderBy('category_id')->orderBy('sort_order')->paginate(15)->withQueryString();
        $categories = Category::orderBy('sort_order')->get();

        return view('manager.menu.index', compact('menus', 'categories'));
    }

    public function menuCreate(): View
    {
        $categories = Category::where('is_active', true)->orderBy('sort_order')->get();
        return view('manager.menu.create', compact('categories'));
    }

    public function menuStore(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'category_id' => 'required|exists:categories,id',
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:500',
            'price' => 'required|numeric|min:0',
            'image_url' => 'nullable|url:http,https|max:500',
            'is_available' => 'nullable|boolean',
            'has_spicy_levels' => 'nullable|boolean',
            'max_spicy_level' => 'nullable|integer|min:1|max:20',
            'is_favorite' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
        ]);

        $validated['slug'] = Str::slug($validated['name']) . '-' . Str::random(4);
        $validated['is_available'] = $request->has('is_available');
        $validated['has_spicy_levels'] = $request->has('has_spicy_levels');
        $validated['max_spicy_level'] = (int) ($validated['max_spicy_level'] ?? 8);
        $validated['is_favorite'] = $request->has('is_favorite');
        $validated['sort_order'] = $validated['sort_order'] ?? 0;

        Menu::create($validated);

        return redirect()->route('manager.menu.index')->with('success', "Menu {$validated['name']} berhasil ditambahkan.");
    }

    public function menuEdit(int $id): View
    {
        $menu = Menu::findOrFail($id);
        $categories = Category::where('is_active', true)->orderBy('sort_order')->get();
        return view('manager.menu.edit', compact('menu', 'categories'));
    }

    public function menuUpdate(Request $request, int $id): RedirectResponse
    {
        $menu = Menu::findOrFail($id);

        $validated = $request->validate([
            'category_id' => 'required|exists:categories,id',
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:500',
            'price' => 'required|numeric|min:0',
            'image_url' => 'nullable|url:http,https|max:500',
            'max_spicy_level' => 'nullable|integer|min:1|max:20',
            'sort_order' => 'nullable|integer',
        ]);

        $validated['is_available'] = $request->has('is_available');
        $validated['has_spicy_levels'] = $request->has('has_spicy_levels');
        $validated['max_spicy_level'] = (int) ($validated['max_spicy_level'] ?? ($menu->max_spicy_level ?? 8));
        $validated['is_favorite'] = $request->has('is_favorite');
        $validated['sort_order'] = $validated['sort_order'] ?? 0;

        $menu->update($validated);

        return redirect()->route('manager.menu.index')->with('success', "Menu {$menu->name} berhasil diperbarui.");
    }

    public function toggleMenuStock(int $id): RedirectResponse
    {
        $menu = Menu::findOrFail($id);
        $menu->update(['is_available' => !$menu->is_available]);

        $statusStr = $menu->is_available ? 'TERSEDIA' : 'HABIS';
        return back()->with('success', "Status stok menu {$menu->name} diubah menjadi: {$statusStr}.");
    }

    public function menuDestroy(int $id): RedirectResponse
    {
        $menu = Menu::findOrFail($id);
        $name = $menu->name;
        $menu->delete();

        return redirect()->route('manager.menu.index')->with('warning', "Menu {$name} telah dihapus.");
    }

    // --- CATEGORY MANAGEMENT ---

    public function categoriesIndex(): View
    {
        $categories = Category::withCount('menus')->orderBy('sort_order')->get();
        return view('manager.categories.index', compact('categories'));
    }

    public function categoryStore(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'description' => 'nullable|string|max:300',
            'sort_order' => 'nullable|integer',
        ]);

        $validated['slug'] = Str::slug($validated['name']);
        $validated['sort_order'] = $validated['sort_order'] ?? 0;
        $validated['is_active'] = true;

        Category::create($validated);

        return back()->with('success', "Kategori {$validated['name']} berhasil ditambahkan.");
    }

    public function categoryDestroy(int $id): RedirectResponse
    {
        $cat = Category::withCount('menus')->findOrFail($id);
        if ($cat->menus_count > 0) {
            return back()->with('error', "Kategori {$cat->name} tidak dapat dihapus karena masih memuat {$cat->menus_count} menu.");
        }

        $cat->delete();
        return back()->with('warning', "Kategori telah dihapus.");
    }

    // --- TABLE MANAGEMENT & QR CODE GENERATOR ---

    public function tablesIndex(): View
    {
        $tables = CafeTable::orderBy('table_number')->get();
        $occupiedOrders = CafeTable::occupiedOrders();
        $tableClearMinutes = StoreSetting::tableClearMinutes();
        return view('manager.tables.index', compact('tables', 'occupiedOrders', 'tableClearMinutes'));
    }

    public function updateTableClearTime(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'table_clear_minutes' => 'required|integer|min:1|max:300',
        ]);

        StoreSetting::set('table_clear_minutes', $validated['table_clear_minutes']);

        return back()->with('success', "Waktu pengosongan meja otomatis diatur ke {$validated['table_clear_minutes']} menit setelah makanan disajikan.");
    }

    public function tableStore(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'table_number' => 'required|string|max:10|unique:tables,table_number',
            'capacity' => 'nullable|integer|min:1|max:20',
        ]);

        $num = trim($validated['table_number']);
        CafeTable::create([
            'table_number' => $num,
            'capacity' => $validated['capacity'] ?? 4,
            'qr_payload' => CafeTable::signedOrderUrl($num),
            'is_active' => true,
        ]);

        return back()->with('success', "Meja {$num} berhasil ditambahkan dengan binding QR.");
    }

    public function massGenerateTables(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'from' => 'required|integer|min:1|max:100',
            'to' => 'required|integer|min:1|max:100|gte:from',
            'capacity' => 'nullable|integer|min:1|max:20',
        ]);

        $from = $validated['from'];
        $to = $validated['to'];
        $capacity = $validated['capacity'] ?? 4;
        $createdCount = 0;

        for ($i = $from; $i <= $to; $i++) {
            $num = str_pad($i, 2, '0', STR_PAD_LEFT);
            $exists = CafeTable::where('table_number', $num)->exists();
            if (!$exists) {
                CafeTable::create([
                    'table_number' => $num,
                    'capacity' => $capacity,
                    'qr_payload' => CafeTable::signedOrderUrl($num),
                    'is_active' => true,
                ]);
                $createdCount++;
            }
        }

        return back()->with('success', "Berhasil men-generate {$createdCount} meja baru (Rentang: Meja {$from} sampai {$to}).");
    }

    public function printQRs(Request $request): View
    {
        $tables = CafeTable::where('is_active', true)->orderBy('table_number')->get();
        return view('manager.tables.print', compact('tables'));
    }

    public function tableDestroy(int $id): RedirectResponse
    {
        $table = CafeTable::findOrFail($id);
        $hasActiveOrders = in_array($table->table_number, CafeTable::occupiedTableNumbers(), true);

        if ($hasActiveOrders) {
            return back()->with('error', "Meja {$table->table_number} tidak dapat dihapus karena masih ada pesanan aktif.");
        }

        $num = $table->table_number;
        $table->delete();
        return back()->with('warning', "Meja {$num} telah dihapus.");
    }

    public function monitorCashier(Request $request): View
    {
        if ($request->has('status')) {
            session(['cashier_status_filter' => $request->query('status')]);
        }
        $statusFilter = $request->query('status', session('cashier_status_filter', 'all'));

        $query = Order::with('items')->today()->latest();
        if ($statusFilter !== 'all') {
            $query->where('status', $statusFilter);
        }
        $orders = $query->paginate(20)->withQueryString();

        $selectedOrderId = $request->query('selected', session('cashier_selected_order_id'));
        $selectedOrder = $selectedOrderId ? Order::with('items')->today()->find($selectedOrderId) : null;
        if (!$selectedOrder && $orders->isNotEmpty()) {
            $selectedOrder = $orders->first();
        }

        $counts = Order::todayStatusCounts(false);

        $todayRevenue = Order::whereIn('status', [Order::STATUS_PAID, Order::STATUS_PREPARING, Order::STATUS_COMPLETED])
            ->whereDate('paid_at', Carbon::today())
            ->sum('total_amount');

        return view('manager.cashier.monitor', compact('orders', 'selectedOrder', 'statusFilter', 'counts', 'todayRevenue'));
    }


    private function reportData(string $range): array
    {
        $today = Carbon::today();
        $allOrdersQuery = Order::with('items');

        if ($range === 'today') {
            $allOrdersQuery->where('created_at', '>=', $today);
        } elseif ($range === 'yesterday') {
            $allOrdersQuery->where('created_at', '>=', $today->copy()->subDay())
                           ->where('created_at', '<', $today);
        } elseif ($range === 'week') {
            $allOrdersQuery->where('created_at', '>=', Carbon::now()->subDays(7));
        } elseif ($range === 'month') {
            $allOrdersQuery->where('created_at', '>=', Carbon::now()->subDays(30));
        }

        $paidQuery = (clone $allOrdersQuery)->whereIn('status', [
            Order::STATUS_PAID,
            Order::STATUS_PREPARING,
            Order::STATUS_COMPLETED,
        ]);

        $totalRevenue = (float) (clone $paidQuery)->sum('total_amount');
        $totalTransactions = (clone $paidQuery)->count();
        $paymentBreakdown = (clone $paidQuery)
            ->selectRaw('payment_method, COUNT(*) as count, SUM(total_amount) as amount')
            ->groupBy('payment_method')
            ->get();

        $completedCount = (clone $allOrdersQuery)->where('status', Order::STATUS_COMPLETED)->count();
        $unresolvedCount = (clone $allOrdersQuery)->whereIn('status', [
            Order::STATUS_PENDING_PAYMENT,
            Order::STATUS_PAID,
            Order::STATUS_PREPARING,
        ])->count();
        $cancelledCount = (clone $allOrdersQuery)->where('status', Order::STATUS_CANCELLED)->count();

        return compact(
            'allOrdersQuery',
            'totalRevenue',
            'totalTransactions',
            'paymentBreakdown',
            'completedCount',
            'unresolvedCount',
            'cancelledCount'
        );
    }

    public function reports(Request $request): View
    {
        $range = $request->query('range', 'today');
        $data = $this->reportData($range);

        $pastUnresolvedCount = Order::where('created_at', '<', Carbon::today())
            ->whereIn('status', [
                Order::STATUS_PENDING_PAYMENT,
                Order::STATUS_PAID,
                Order::STATUS_PREPARING,
            ])
            ->count();

        $orders = (clone $data['allOrdersQuery'])->latest('created_at')->paginate(20)->withQueryString();

        return view('manager.reports.index', [
            'orders' => $orders,
            'totalRevenue' => $data['totalRevenue'],
            'totalTransactions' => $data['totalTransactions'],
            'paymentBreakdown' => $data['paymentBreakdown'],
            'range' => $range,
            'completedCount' => $data['completedCount'],
            'unresolvedCount' => $data['unresolvedCount'],
            'pastUnresolvedCount' => $pastUnresolvedCount,
        ]);
    }

    public function downloadReport(Request $request): StreamedResponse
    {
        $range = $request->query('range', 'today');
        if (!in_array($range, ['today', 'yesterday', 'week', 'month'], true)) {
            $range = 'today';
        }

        $periodLabels = [
            'today' => ['slug' => 'harian', 'label' => 'Harian (Hari Ini)'],
            'yesterday' => ['slug' => 'kemarin', 'label' => 'Harian (Kemarin)'],
            'week' => ['slug' => 'mingguan', 'label' => 'Mingguan (7 Hari Terakhir)'],
            'month' => ['slug' => 'bulanan', 'label' => 'Bulanan (30 Hari Terakhir)'],
        ];

        $meta = $periodLabels[$range];
        $data = $this->reportData($range);
        $orders = (clone $data['allOrdersQuery'])->latest('created_at')->get();
        $filename = 'laporan-' . $meta['slug'] . '-' . now()->format('Y-m-d') . '.csv';

        $safeCell = static fn (?string $v): string => $v !== null && preg_match('/^[=+\-@\t\r]/', $v)
            ? "'" . $v
            : ($v ?? '');

        return response()->streamDownload(function () use ($meta, $data, $orders, $safeCell) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, ['LAPORAN LENGKAP KOPI & MIE NUSANTARA']);
            fputcsv($out, ['Periode', $meta['label']]);
            fputcsv($out, ['Tanggal Unduh', now()->format('d/m/Y H:i')]);
            fputcsv($out, ['Total Omzet Bersih (Rp)', (int) $data['totalRevenue']]);
            fputcsv($out, ['Total Transaksi Terbayar', $data['totalTransactions']]);
            fputcsv($out, ['Rata-Rata Per Pesanan (Rp)', $data['totalTransactions'] > 0 ? (int) round($data['totalRevenue'] / $data['totalTransactions']) : 0]);
            fputcsv($out, ['Pesanan Sudah Terselesaikan', $data['completedCount']]);
            fputcsv($out, ['Pesanan Belum Terselesaikan', $data['unresolvedCount']]);
            fputcsv($out, ['Pesanan Dibatalkan', $data['cancelledCount']]);
            fputcsv($out, []);

            fputcsv($out, ['RINCIAN KANAL PEMBAYARAN']);
            fputcsv($out, ['Metode Pembayaran', 'Jumlah Transaksi', 'Total Nominal (Rp)']);
            foreach ($data['paymentBreakdown'] as $pb) {
                fputcsv($out, [strtoupper($pb->payment_method), $pb->count, (int) $pb->amount]);
            }
            fputcsv($out, []);

            fputcsv($out, ['DETAIL TRANSAKSI & ITEM PESANAN']);
            fputcsv($out, [
                'Waktu Pesan',
                'Kode Tiket',
                'Meja',
                'Pelanggan',
                'Metode Bayar',
                'Status Sistem',
                'Status Penyelesaian',
                'Waktu Bayar',
                'Waktu Mulai Masak',
                'Waktu Selesai',
                'Daftar Menu',
                'Catatan',
                'Total (Rp)',
            ]);

            foreach ($orders as $ord) {
                $completion = match ($ord->status) {
                    Order::STATUS_COMPLETED => 'Sudah Terselesaikan',
                    Order::STATUS_CANCELLED => 'Dibatalkan',
                    default => 'Belum Terselesaikan',
                };
                $itemsText = $ord->items->map(function ($item) {
                    $spicy = $item->spicy_level > 0 ? " (Level {$item->spicy_level})" : '';
                    return "{$item->quantity}x {$item->menu_name}{$spicy}";
                })->implode('; ');

                fputcsv($out, [
                    $ord->created_at?->format('d/m/Y H:i'),
                    $ord->order_code,
                    $ord->table_number,
                    $safeCell($ord->customer_name),
                    strtoupper($ord->payment_method),
                    $ord->status_label,
                    $completion,
                    $ord->paid_at?->format('d/m/Y H:i') ?? '-',
                    $ord->preparing_at?->format('d/m/Y H:i') ?? '-',
                    $ord->completed_at?->format('d/m/Y H:i') ?? '-',
                    $safeCell($itemsText),
                    $safeCell($ord->notes),
                    (int) $ord->total_amount,
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}

