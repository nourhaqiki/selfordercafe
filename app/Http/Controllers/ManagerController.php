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
use Illuminate\Support\Facades\Storage;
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

        $todayPaymentBreakdown = Order::whereIn('status', [Order::STATUS_PAID, Order::STATUS_PREPARING, Order::STATUS_COMPLETED])
            ->whereDate('paid_at', $today)
            ->selectRaw('payment_method, COUNT(*) as count, SUM(total_amount) as amount')
            ->groupBy('payment_method')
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
            'todayPaymentBreakdown',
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

    private const MENU_MEDIA_RULE = 'nullable|file|mimes:jpg,jpeg,png,webp,gif,mp4,webm,mov|mimetypes:image/jpeg,image/png,image/webp,image/gif,video/mp4,application/mp4,video/webm,video/quicktime|max:20480';

    private function deleteStoredMenuMedia(?string $url): void
    {
        if ($url && str_starts_with($url, '/storage/menus/')) {
            Storage::disk('public')->delete(substr($url, strlen('/storage/')));
        }
    }

    private function resolveMenuMedia(Request $request, ?Menu $existing = null): array
    {
        if ($request->hasFile('media_file')) {
            $file = $request->file('media_file');
            $path = Storage::disk('public')->putFile('menus', $file);
            $mime = (string) $file->getMimeType();
            $ext = strtolower($file->getClientOriginalExtension());
            $isVideo = str_starts_with($mime, 'video/')
                || $mime === 'application/mp4'
                || in_array($ext, ['mp4', 'webm', 'mov'], true);

            if ($existing) {
                $this->deleteStoredMenuMedia($existing->image_url);
            }

            return [
                'image_url' => '/storage/' . $path,
                'media_type' => $isVideo ? 'video' : 'image',
            ];
        }

        $url = trim((string) ($request->input('image_url') ?? ''));
        if ($url === '') {
            if ($existing) {
                $this->deleteStoredMenuMedia($existing->image_url);
            }
            return ['image_url' => null, 'media_type' => 'image'];
        }

        $isLocalStorage = str_starts_with($url, '/storage/menus/');
        $isHttpUrl = preg_match('/^https?:\/\//i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
        abort_unless($isLocalStorage || $isHttpUrl, 422, 'URL media tidak valid.');

        $pathExt = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        $isVideoExt = in_array($pathExt, ['mp4', 'webm', 'mov'], true);

        return [
            'image_url' => $url,
            'media_type' => $isVideoExt ? 'video' : ($existing && $existing->image_url === $url ? $existing->media_type : 'image'),
        ];
    }

    public function menuStore(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'category_id' => 'required|exists:categories,id',
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:500',
            'price' => 'required|numeric|min:0',
            'image_url' => 'nullable|string|max:500',
            'media_file' => self::MENU_MEDIA_RULE,
            'is_available' => 'nullable|boolean',
            'has_spicy_levels' => 'nullable|boolean',
            'max_spicy_level' => 'nullable|integer|min:1|max:20',
            'is_favorite' => 'nullable|boolean',
            'sort_order' => 'nullable|integer',
        ]);

        $media = $this->resolveMenuMedia($request);
        $validated['image_url'] = $media['image_url'];
        $validated['media_type'] = $media['media_type'];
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
            'image_url' => 'nullable|string|max:500',
            'media_file' => self::MENU_MEDIA_RULE,
            'max_spicy_level' => 'nullable|integer|min:1|max:20',
            'sort_order' => 'nullable|integer',
        ]);

        $media = $this->resolveMenuMedia($request, $menu);
        $validated['image_url'] = $media['image_url'];
        $validated['media_type'] = $media['media_type'];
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
        $this->deleteStoredMenuMedia($menu->image_url);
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

        $completedQuery = (clone $allOrdersQuery)->where('status', Order::STATUS_COMPLETED);
        $unresolvedQuery = (clone $allOrdersQuery)->whereIn('status', [
            Order::STATUS_PENDING_PAYMENT,
            Order::STATUS_PAID,
            Order::STATUS_PREPARING,
        ]);

        // Only completed orders count toward realized net revenue
        $totalRevenue = (float) (clone $completedQuery)->sum('total_amount');
        $totalTransactions = (clone $completedQuery)->count();
        $pendingRevenue = (float) (clone $unresolvedQuery)->sum('total_amount');

        $paymentBreakdown = (clone $completedQuery)
            ->selectRaw('payment_method, COUNT(*) as count, SUM(total_amount) as amount')
            ->groupBy('payment_method')
            ->get();

        $productSales = OrderItem::whereIn('order_id', (clone $completedQuery)->select('id'))
            ->selectRaw('menu_name, SUM(quantity) as total_qty, SUM(subtotal) as total_sales')
            ->groupBy('menu_name')
            ->orderByDesc('total_sales')
            ->limit(8)
            ->get();

        $completedCount = $totalTransactions;
        $unresolvedCount = (clone $unresolvedQuery)->count();
        $cancelledCount = (clone $allOrdersQuery)->where('status', Order::STATUS_CANCELLED)->count();

        return compact(
            'allOrdersQuery',
            'totalRevenue',
            'totalTransactions',
            'pendingRevenue',
            'paymentBreakdown',
            'productSales',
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
            'pendingRevenue' => $data['pendingRevenue'],
            'paymentBreakdown' => $data['paymentBreakdown'],
            'productSales' => $data['productSales'],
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
        $format = $request->query('format', 'csv');
        if (!in_array($format, ['csv', 'xlsx'], true)) {
            $format = 'csv';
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
        $filename = 'laporan-' . $meta['slug'] . '-' . now()->format('Y-m-d') . '.' . $format;

        $safeCell = static fn (?string $v): string => $v !== null && preg_match('/^[=+\-@\t\r]/', $v)
            ? "'" . $v
            : ($v ?? '');

        $rows = [
            ['LAPORAN LENGKAP KOPI & MIE NUSANTARA'],
            ['Periode', $meta['label']],
            ['Tanggal Unduh', now()->format('d/m/Y H:i')],
            ['Total Omzet Bersih / Selesai (Rp)', (int) $data['totalRevenue']],
            ['Total Transaksi Selesai', $data['totalTransactions']],
            ['Rata-Rata Per Pesanan Selesai (Rp)', $data['totalTransactions'] > 0 ? (int) round($data['totalRevenue'] / $data['totalTransactions']) : 0],
            ['Omzet Pendapatan Sementara - Belum Selesai (Rp)', (int) $data['pendingRevenue']],
            ['Pesanan Belum Terselesaikan (Tidak Masuk Pendapatan)', $data['unresolvedCount']],
            ['Pesanan Dibatalkan', $data['cancelledCount']],
            [],
            ['RINCIAN KANAL PEMBAYARAN (TRANSAKSI SELESAI)'],
            ['Metode Pembayaran', 'Jumlah Transaksi', 'Total Nominal (Rp)'],
        ];

        foreach ($data['paymentBreakdown'] as $pb) {
            $rows[] = [strtoupper($pb->payment_method), (int) $pb->count, (int) $pb->amount];
        }

        $formatOrderRow = static function (Order $ord, string $completion) use ($safeCell): array {
            $itemsText = $ord->items->map(function ($item) {
                $spicy = $item->spicy_level > 0 ? " (Level {$item->spicy_level})" : '';
                return "{$item->quantity}x {$item->menu_name}{$spicy}";
            })->implode('; ');

            return [
                $ord->created_at?->format('d/m/Y H:i') ?? '',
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
            ];
        };

        $tableHeaders = [
            'Waktu Pesan', 'Kode Tiket', 'Meja', 'Pelanggan', 'Metode Bayar',
            'Status Sistem', 'Status Penyelesaian', 'Waktu Bayar',
            'Waktu Mulai Masak', 'Waktu Selesai', 'Daftar Menu', 'Catatan', 'Total (Rp)',
        ];

        $completedOrders = $orders->where('status', Order::STATUS_COMPLETED);
        $otherOrders = $orders->where('status', '!=', Order::STATUS_COMPLETED);

        $rows[] = [];
        $rows[] = ['DETAIL TRANSAKSI SELESAI (MASUK PENDAPATAN)'];
        $rows[] = $tableHeaders;
        foreach ($completedOrders as $ord) {
            $rows[] = $formatOrderRow($ord, 'Sudah Terselesaikan');
        }

        $rows[] = [];
        $rows[] = ['DETAIL PESANAN BELUM TERSELESAIKAN / DIBATALKAN (OMZET SEMENTARA - TIDAK MASUK PENDAPATAN)'];
        $rows[] = $tableHeaders;
        foreach ($otherOrders as $ord) {
            $label = $ord->status === Order::STATUS_CANCELLED ? 'Dibatalkan' : 'Belum Terselesaikan';
            $rows[] = $formatOrderRow($ord, $label);
        }

        if ($format === 'xlsx') {
            $tmpDir = is_writable(storage_path('app')) ? storage_path('app') : sys_get_temp_dir();
            $tmp = tempnam($tmpDir, 'xlsx_');
            $this->writeXlsxFile($tmp, $rows);
            $binary = file_get_contents($tmp);
            @unlink($tmp);

            return response()->streamDownload(function () use ($binary) {
                echo $binary;
            }, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Length' => (string) strlen((string) $binary),
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]);
        }

        $tmp = fopen('php://temp', 'r+');
        fwrite($tmp, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($tmp, $row);
        }
        rewind($tmp);
        $csv = (string) stream_get_contents($tmp);
        fclose($tmp);

        return response()->streamDownload(function () use ($csv) {
            echo $csv;
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Length' => (string) strlen($csv),
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    private function writeXlsxFile(string $path, array $rows): void
    {
        $colName = static function (int $index): string {
            $name = '';
            $n = $index + 1;
            while ($n > 0) {
                $mod = ($n - 1) % 26;
                $name = chr(65 + $mod) . $name;
                $n = intdiv($n - 1, 26);
            }
            return $name;
        };

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        foreach ($rows as $rIdx => $row) {
            $rowNum = $rIdx + 1;
            $sheetXml .= '<row r="' . $rowNum . '">';
            foreach ($row as $cIdx => $val) {
                $ref = $colName($cIdx) . $rowNum;
                if (is_int($val) || is_float($val)) {
                    $sheetXml .= '<c r="' . $ref . '" t="n"><v>' . $val . '</v></c>';
                } else {
                    $escaped = htmlspecialchars((string) $val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                    $sheetXml .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . $escaped . '</t></is></c>';
                }
            }
            $sheetXml .= '</row>';
        }
        $sheetXml .= '</sheetData></worksheet>';

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Gagal membuat file XLSX laporan.');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Laporan" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->close();
    }

    public function settingsIndex(): View
    {
        $settings = [
            'cafe_name' => StoreSetting::get('cafe_name', 'Kopi & Mie Nusantara'),
            'store_address' => StoreSetting::get('store_address', ''),
            'wifi_ssid' => StoreSetting::get('wifi_ssid', ''),
            'wifi_pass' => StoreSetting::get('wifi_pass', ''),
            'table_clear_minutes' => StoreSetting::tableClearMinutes(),
            'is_order_paused' => StoreSetting::isOrderPaused(),
        ];

        return view('manager.settings.index', compact('settings'));
    }

    public function settingsUpdate(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'cafe_name' => 'required|string|max:120',
            'store_address' => 'nullable|string|max:255',
            'wifi_ssid' => 'nullable|string|max:100',
            'wifi_pass' => 'nullable|string|max:100',
            'table_clear_minutes' => 'required|integer|min:1|max:300',
        ]);

        StoreSetting::set('cafe_name', $validated['cafe_name']);
        StoreSetting::set('store_address', $validated['store_address'] ?? '');
        StoreSetting::set('wifi_ssid', $validated['wifi_ssid'] ?? '');
        StoreSetting::set('wifi_pass', $validated['wifi_pass'] ?? '');
        StoreSetting::set('table_clear_minutes', $validated['table_clear_minutes']);
        StoreSetting::set('is_order_paused', $request->boolean('is_order_paused') ? '1' : '0');

        return back()->with('success', 'Pengaturan cafe berhasil diperbarui.');
    }
}

