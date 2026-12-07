<?php

namespace App\Http\Controllers;

use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StoreSetting;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class CustomerOrderController extends Controller
{
    public function index(Request $request): View
    {
        // A table number in the URL must come from a valid, signed QR link.
        if ($request->has('table')) {
            abort_unless($request->hasValidSignatureWhileIgnoring(['category', 'q']), 403);

            $table = CafeTable::where('table_number', trim($request->query('table')))
                ->where('is_active', true)
                ->firstOrFail();
            session(['table_number' => $table->table_number]);
        }

        $tableNumber = session('table_number', '01');

        // Check if store traffic is paused by manager
        $isOrderPaused = StoreSetting::isOrderPaused();

        // Fetch active categories for filter pills
        $categories = Category::where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        // Active category filter
        $activeCategorySlug = $request->query('category', 'all');
        $searchKeyword = trim($request->query('q', ''));

        $query = Menu::where('is_available', true)->with('category');

        if ($activeCategorySlug !== 'all') {
            $query->whereHas('category', function ($q) use ($activeCategorySlug) {
                $q->where('slug', $activeCategorySlug);
            });
        }

        if ($searchKeyword !== '') {
            $query->where(function ($q) use ($searchKeyword) {
                $q->where('name', 'like', "%{$searchKeyword}%")
                  ->orWhere('description', 'like', "%{$searchKeyword}%");
            });
        }

        $menus = $query->orderBy('sort_order')->orderBy('name')->get();

        // Signature / Favorite menu item for visual hierarchy break
        $signatureMenu = ($activeCategorySlug === 'all' && $searchKeyword === '')
            ? $menus->firstWhere('is_favorite', true)
            : Menu::where('is_available', true)->where('is_favorite', true)->first();

        // Cart items from session
        $cart = session('cart', []);
        $cartTotal = 0;
        $cartCount = 0;
        foreach ($cart as $item) {
            $cartTotal += $item['price'] * $item['quantity'];
            $cartCount += $item['quantity'];
        }

        // Active pending or preparing order in session (today only; resets on new day)
        $activeOrderCode = session('active_order_code');
        $activeOrder = null;
        if ($activeOrderCode) {
            $activeOrder = Order::today()
                ->where('order_code', $activeOrderCode)
                ->whereIn('status', [Order::STATUS_PENDING_PAYMENT, Order::STATUS_PAID, Order::STATUS_PREPARING])
                ->first();
            if (!$activeOrder) {
                session()->forget('active_order_code');
            }
        }

        return view('customer.catalog', compact(
            'categories',
            'menus',
            'signatureMenu',
            'tableNumber',
            'isOrderPaused',
            'activeCategorySlug',
            'searchKeyword',
            'cart',
            'cartTotal',
            'cartCount',
            'activeOrder'
        ));
    }

    public function addToCart(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'menu_id' => 'required|exists:menus,id',
            'quantity' => 'nullable|integer|min:1|max:50',
            'spicy_level' => 'nullable|integer|min:0|max:50',
            'notes' => 'nullable|string|max:200',
        ]);

        $menu = Menu::findOrFail($validated['menu_id']);
        $quantity = $validated['quantity'] ?? 1;
        $maxSpicy = $menu->has_spicy_levels ? max(1, (int) ($menu->max_spicy_level ?? 8)) : 0;
        $spicyLevel = min((int) ($validated['spicy_level'] ?? 0), $maxSpicy);
        $notes = trim($validated['notes'] ?? '');

        // Cart key combines menu_id + spicy_level to allow multiple variants in cart
        $cartKey = $menu->id . '_lvl_' . $spicyLevel . '_' . md5($notes);

        $cart = session('cart', []);

        if (isset($cart[$cartKey])) {
            $cart[$cartKey]['quantity'] = min(50, $cart[$cartKey]['quantity'] + $quantity);
        } else {
            if (count($cart) >= 30) {
                return back()->with('error', 'Maksimal 30 varian item dalam satu keranjang pesanan.');
            }
            $cart[$cartKey] = [
                'menu_id' => $menu->id,
                'name' => $menu->name,
                'price' => (float) $menu->price,
                'quantity' => $quantity,
                'spicy_level' => $spicyLevel,
                'notes' => $notes,
                'image_url' => $menu->image_url,
                'has_spicy_levels' => $menu->has_spicy_levels,
            ];
        }

        session(['cart' => $cart]);

        if ($request->wantsJson()) {
            $totalCount = array_sum(array_column($cart, 'quantity'));
            $totalAmount = array_reduce($cart, function ($carry, $item) {
                return $carry + ($item['price'] * $item['quantity']);
            }, 0);

            return response()->json([
                'success' => true,
                'message' => "{$menu->name} berhasil ditambahkan ke keranjang.",
                'cart_count' => $totalCount,
                'cart_total' => $totalAmount,
                'formatted_total' => 'Rp ' . number_format($totalAmount, 0, ',', '.'),
            ]);
        }

        return back()->with('success', "{$menu->name} ditambahkan ke pesanan.");
    }

    public function updateCart(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'cart_key' => 'required|string',
            'quantity' => 'required|integer|min:0|max:50',
        ]);

        $cartKey = $validated['cart_key'];
        $quantity = $validated['quantity'];
        $cart = session('cart', []);

        if (isset($cart[$cartKey])) {
            if ($quantity <= 0) {
                unset($cart[$cartKey]);
            } else {
                $cart[$cartKey]['quantity'] = $quantity;
            }
            session(['cart' => $cart]);
        }

        if ($request->wantsJson()) {
            $totalCount = array_sum(array_column($cart, 'quantity'));
            $totalAmount = array_reduce($cart, function ($carry, $item) {
                return $carry + ($item['price'] * $item['quantity']);
            }, 0);

            return response()->json([
                'success' => true,
                'cart_count' => $totalCount,
                'cart_total' => $totalAmount,
                'formatted_total' => 'Rp ' . number_format($totalAmount, 0, ',', '.'),
            ]);
        }

        return back();
    }

    public function clearCart(): RedirectResponse
    {
        session()->forget('cart');
        return back()->with('info', 'Keranjang pesanan telah dikosongkan.');
    }

    public function checkout(): View|RedirectResponse
    {
        $cart = session('cart', []);
        if (empty($cart)) {
            $activeOrderCode = session('active_order_code');
            if ($activeOrderCode) {
                $activeOrder = Order::today()
                    ->where('order_code', $activeOrderCode)
                    ->whereIn('status', [Order::STATUS_PENDING_PAYMENT, Order::STATUS_PAID, Order::STATUS_PREPARING])
                    ->first();
                if ($activeOrder) {
                    return redirect()->route('customer.track', ['orderCode' => $activeOrder->order_code]);
                }
                session()->forget('active_order_code');
            }
            return redirect()->route('customer.catalog')->with('error', 'Keranjang Anda masih kosong. Silakan pilih menu terlebih dahulu.');
        }

        if (StoreSetting::isOrderPaused()) {
            return redirect()->route('customer.catalog')->with('error', 'Maaf, dapur sedang sibuk dan pemesanan baru dijeda sementara.');
        }

        $tableNumber = session('table_number', '01');

        $cartTotal = 0;
        $cartCount = 0;
        foreach ($cart as $item) {
            $cartTotal += $item['price'] * $item['quantity'];
            $cartCount += $item['quantity'];
        }

        $nonce = Str::random(16);
        session(['_tx_challenge' => ['nonce' => $nonce, 'ts' => now()->getTimestampMs()]]);
        $txSig = hash_hmac('sha256', $nonce, (string) config('app.key'));
        $humanProof = hash_hmac('sha256', 'human|' . $txSig, (string) config('app.key'));

        return view('customer.checkout', compact('cart', 'cartTotal', 'cartCount', 'tableNumber', 'txSig', 'humanProof'));
    }

    public function storeOrder(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'customer_name' => 'nullable|string|max:100',
            'payment_method' => 'required|in:qris,cash,transfer,debit',
            'order_notes' => 'nullable|string|max:300',
            '_idempotency_key' => 'nullable|string|max:64',
        ]);

        $idempotencyKey = $validated['_idempotency_key'] ?? null;
        if ($idempotencyKey && ($existing = Order::where('idempotency_key', $idempotencyKey)->first())) {
            session()->forget('cart');
            session(['active_order_code' => $existing->order_code]);
            return redirect()->route('customer.track', ['orderCode' => $existing->order_code])
                ->with('success', 'Pesanan Anda berhasil dikirim! Silakan selesaikan pembayaran.');
        }

        $lockKey = 'order_submit:' . ($idempotencyKey ?: $request->session()->getId());

        try {
            $result = Cache::lock($lockKey, 10)->block(5, function () use ($validated, $idempotencyKey) {
                if ($idempotencyKey && ($existing = Order::where('idempotency_key', $idempotencyKey)->first())) {
                    return ['order' => $existing, 'duplicate' => true];
                }

                $cart = session('cart', []);
                if (empty($cart)) {
                    $activeCode = session('active_order_code');
                    if ($activeCode && ($active = Order::today()->where('order_code', $activeCode)->first())) {
                        return ['order' => $active, 'duplicate' => true];
                    }
                    return ['error_redirect' => route('customer.catalog'), 'error' => 'Keranjang belanja kosong.'];
                }

                if (StoreSetting::isOrderPaused()) {
                    return ['error_redirect' => route('customer.catalog'), 'error' => 'Pemesanan baru dijeda sementara.'];
                }

                $tableNumber = session('table_number', '01');
                $menuIds = array_unique(array_column($cart, 'menu_id'));
                $menus = Menu::whereIn('id', $menuIds)->where('is_available', true)->get()->keyBy('id');

                $totalAmount = 0;
                $verifiedItems = [];
                foreach ($cart as $item) {
                    $menu = $menus->get($item['menu_id']);
                    if (!$menu) {
                        return ['error_redirect' => route('customer.catalog'), 'error' => 'Salah satu menu di keranjang tidak lagi tersedia.'];
                    }
                    $qty = max(1, min(50, (int) $item['quantity']));
                    $maxSpicy = $menu->has_spicy_levels ? max(1, (int) ($menu->max_spicy_level ?? 8)) : 0;
                    $spicy = max(0, min((int) ($item['spicy_level'] ?? 0), $maxSpicy));
                    $subtotal = (float) $menu->price * $qty;
                    $totalAmount += $subtotal;

                    $verifiedItems[] = [
                        'menu_id' => $menu->id,
                        'menu_name' => $menu->name,
                        'price' => $menu->price,
                        'quantity' => $qty,
                        'spicy_level' => $spicy,
                        'notes' => $item['notes'] ?? null,
                        'subtotal' => $subtotal,
                    ];
                }

                $customerName = trim($validated['customer_name'] ?? '');

                $order = DB::transaction(function () use ($validated, $idempotencyKey, $tableNumber, $customerName, $totalAmount, $verifiedItems) {
                    $order = Order::create([
                        'order_code' => Order::generateOrderCode(),
                        'idempotency_key' => $idempotencyKey,
                        'table_number' => $tableNumber,
                        'customer_name' => $customerName !== '' ? $customerName : 'Pelanggan Meja ' . $tableNumber,
                        'status' => Order::STATUS_PENDING_PAYMENT,
                        'paid_at' => null,
                        'payment_method' => $validated['payment_method'],
                        'total_amount' => $totalAmount,
                        'notes' => $validated['order_notes'] ?? null,
                        'customer_paid_at' => null,
                    ]);

                    foreach ($verifiedItems as $line) {
                        OrderItem::create(['order_id' => $order->id] + $line);
                    }

                    return $order;
                });

                session()->forget(['cart', '_tx_challenge']);
                session(['active_order_code' => $order->order_code]);

                return ['order' => $order, 'duplicate' => false];
            });
        } catch (QueryException $e) {
            if ($idempotencyKey && ($existing = Order::where('idempotency_key', $idempotencyKey)->first())) {
                session()->forget('cart');
                session(['active_order_code' => $existing->order_code]);
                return redirect()->route('customer.track', ['orderCode' => $existing->order_code])
                    ->with('success', 'Pesanan Anda berhasil dikirim! Silakan selesaikan pembayaran.');
            }
            throw $e;
        } catch (LockTimeoutException) {
            return back()->with('error', 'Pesanan sedang diproses, silakan tunggu sebentar.');
        }

        if (isset($result['error_redirect'])) {
            return redirect($result['error_redirect'])->with('error', $result['error']);
        }

        $order = $result['order'];
        return redirect()->route('customer.track', ['orderCode' => $order->order_code])
            ->with('success', 'Pesanan Anda berhasil dikirim! Silakan selesaikan pembayaran.');
    }

    public function track(string $orderCode): View
    
    {
        $order = Order::with('items')->where('order_code', $orderCode)->firstOrFail();
        session(['active_order_code' => $orderCode]);
        return view('customer.track', compact('order'));
    }

    public function checkStatus(string $orderCode): JsonResponse
    {
        $order = Order::where('order_code', $orderCode)->firstOrFail();
        return response()->json([
            'order_code' => $order->order_code,
            'status' => $order->status,
            'status_label' => $order->status_label,
            'is_paid' => in_array($order->status, [Order::STATUS_PAID, Order::STATUS_PREPARING, Order::STATUS_COMPLETED]),
            'is_completed' => $order->status === Order::STATUS_COMPLETED,
        ]);
    }

    public function simulateCustomerPay(string $orderCode): RedirectResponse
    {
        return DB::transaction(function () use ($orderCode) {
            $order = Order::where('order_code', $orderCode)->lockForUpdate()->firstOrFail();

            if ($order->status !== Order::STATUS_PENDING_PAYMENT) {
                return back()->with('info', "Pesanan {$order->order_code} sudah berstatus {$order->status_label}.");
            }

            if ($order->customer_paid_at !== null) {
                return back()->with('info', 'Konfirmasi pembayaran sudah tercatat sebelumnya. Menunggu verifikasi staf kasir.');
            }

            $order->update(['customer_paid_at' => now()]);

            return back()->with('info', 'Konfirmasi pembayaran telah dikirim ke Kasir. Menunggu verifikasi staf kasir.');
        });
    }

    public function cancelOrder(string $orderCode): RedirectResponse
    {
        return DB::transaction(function () use ($orderCode) {
            $order = Order::where('order_code', $orderCode)->lockForUpdate()->firstOrFail();

            if ($order->status === Order::STATUS_PENDING_PAYMENT) {
                $order->update([
                    'status' => Order::STATUS_CANCELLED,
                    'notes' => trim($order->notes . ' [Dibatalkan oleh pelanggan]'),
                ]);
                session()->forget(['active_order_code', 'cart']);
                return redirect()->route('customer.catalog')->with('info', "Pesanan {$order->order_code} berhasil dibatalkan.");
            }

            return back()->with('error', 'Pesanan yang sudah diproses tidak dapat dibatalkan.');
        });
    }
}

