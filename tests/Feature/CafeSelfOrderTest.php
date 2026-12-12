<?php

namespace Tests\Feature;

use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Models\StoreSetting;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CafeSelfOrderTest extends TestCase
{
    private function cashierUser(): User
    {
        return User::where('role', User::ROLE_CASHIER)->first()
            ?? User::factory()->create(['role' => User::ROLE_CASHIER]);
    }

    private function managerUser(): User
    {
        return User::where('role', User::ROLE_MANAGER)->first()
            ?? User::factory()->create(['role' => User::ROLE_MANAGER]);
    }

    private function validCheckoutTokens(): array
    {
        $checkout = $this->get('/order/checkout');
        $checkout->assertOk();
        preg_match('/name="_tx_sig" value="([^"]+)"/', $checkout->getContent(), $sigMatch);
        preg_match('/data-proof="([^"]+)"/', $checkout->getContent(), $proofMatch);
        $this->travel(2)->seconds();

        return [
            '_tx_sig' => $sigMatch[1] ?? '',
            '_tx_human' => $proofMatch[1] ?? '',
        ];
    }

    public function test_customer_catalog_renders_successfully(): void
    {
        $this->assertTrue(CafeTable::where('table_number', '05')->where('is_active', true)->exists());
        $response = $this->get(CafeTable::signedOrderUrl('05'));

        $response->assertStatus(200);
        $response->assertSee('Mie Nusantara');
        $response->assertSessionHas('table_number', '05');
        $response->assertSee('Meja');
        $response->assertDontSee('Ubah nomor meja');
        $response->assertDontSee('table-modal');
    }

    public function test_customer_cannot_change_the_table_in_a_signed_qr_link(): void
    {
        $signedUrl = CafeTable::signedOrderUrl('05');
        $tamperedUrl = str_replace('table=05', 'table=06', $signedUrl);

        $this->get($tamperedUrl)->assertForbidden();
        $this->get('/order?table=06')->assertForbidden();
    }

    public function test_customer_can_add_to_cart_and_checkout(): void
    {
        $this->assertTrue(CafeTable::where('table_number', '05')->where('is_active', true)->exists());
        $this->get(CafeTable::signedOrderUrl('05'))->assertOk();

        $menu = Menu::first();

        // Add to cart
        $response = $this->post('/cart/add', [
            'menu_id'     => $menu->id,
            'quantity'    => 2,
            'spicy_level' => 3,
            'notes'       => 'Ekstra renyah',
        ]);

        $response->assertRedirect();
        $this->assertTrue(session()->has('cart'));

        // View checkout
        $checkoutResponse = $this->get('/order/checkout');
        $checkoutResponse->assertStatus(200);
        $checkoutResponse->assertSee($menu->name);
        $checkoutResponse->assertSee('Ekstra renyah');
        $checkoutResponse->assertSee('Meja Nomor 05');
        $checkoutResponse->assertDontSee('Ganti Meja');

        preg_match('/name="_tx_sig" value="([^"]+)"/', $checkoutResponse->getContent(), $sigMatch);
        preg_match('/data-proof="([^"]+)"/', $checkoutResponse->getContent(), $proofMatch);
        $this->travel(2)->seconds();

        // Submit order
        $submitResponse = $this->post('/order/submit', [
            'table_number'  => '08',
            'customer_name' => 'Ahmad Dani',
            'payment_method' => 'qris',
            'order_notes'   => 'Jangan pakai sendok plastik',
            '_tx_sig'       => $sigMatch[1] ?? '',
            '_tx_human'     => $proofMatch[1] ?? '',
        ]);

        $submitResponse->assertRedirect();

        // Assert Golden Rule: Order is created with PENDING_PAYMENT
        $order = Order::where('table_number', '05')->latest()->first();
        $this->assertNotNull($order);
        $this->assertEquals(Order::STATUS_PENDING_PAYMENT, $order->status);
        $this->assertEquals('qris', $order->payment_method);
        $this->assertCount(1, $order->items);

        // Track page renders correctly
        $trackResponse = $this->get("/order/track/{$order->order_code}");
        $trackResponse->assertStatus(200);
        $trackResponse->assertSee($order->order_code);
        $trackResponse->assertSee('Menunggu Pembayaran');
    }

    public function test_unauthenticated_cannot_access_staff_routes(): void
    {
        $this->get('/cashier')->assertRedirect('/login');
        $this->get('/manager')->assertRedirect('/login');
    }

    public function test_cashier_cannot_access_manager_routes(): void
    {
        $cashier = $this->cashierUser();

        $this->actingAs($cashier)->get('/cashier')->assertStatus(200);
        $this->actingAs($cashier)->get('/manager')->assertRedirect('/cashier');
    }

    public function test_cashier_flow_and_golden_rule_payment_approval(): void
    {
        $cashier = $this->cashierUser();

        $order = Order::create([
            'order_code'     => 'ORD-TEST-' . uniqid(),
            'table_number'   => '08',
            'customer_name'  => 'Rina Wijaya',
            'status'         => Order::STATUS_PENDING_PAYMENT,
            'payment_method' => 'cash',
            'total_amount'   => 25000,
        ]);

        // Cashier visits index
        $cashierIndex = $this->actingAs($cashier)->get('/cashier');
        $cashierIndex->assertStatus(200);
        $cashierIndex->assertSee($order->order_code);

        // Golden Rule Approval: Cashier clicks APPROVE
        $approveResponse = $this->actingAs($cashier)->post("/cashier/order/{$order->id}/approve");
        $approveResponse->assertRedirect();

        $order->refresh();
        $this->assertEquals(Order::STATUS_PAID, $order->status);
        $this->assertNotNull($order->paid_at);

        // Kitchen updates to PREPARING
        $prepResponse = $this->actingAs($cashier)->post("/cashier/order/{$order->id}/status", [
            'status' => Order::STATUS_PREPARING,
        ]);
        $prepResponse->assertRedirect();
        $order->refresh();
        $this->assertEquals(Order::STATUS_PREPARING, $order->status);

        // Food completed
        $compResponse = $this->actingAs($cashier)->post("/cashier/order/{$order->id}/status", [
            'status' => Order::STATUS_COMPLETED,
        ]);
        $compResponse->assertRedirect();
        $order->refresh();
        $this->assertEquals(Order::STATUS_COMPLETED, $order->status);
        $this->assertNotNull($order->completed_at);
    }

    public function test_manager_dashboard_and_traffic_toggle(): void
    {
        $manager = $this->managerUser();

        // Manager dashboard renders
        $dashboardResponse = $this->actingAs($manager)->get('/manager');
        $dashboardResponse->assertStatus(200);
        $dashboardResponse->assertSee('Manager Overview');

        // Toggle pause order
        $initialState = StoreSetting::isOrderPaused();
        $this->actingAs($manager)->post('/manager/traffic/toggle')->assertRedirect();
        $this->assertEquals(!$initialState, StoreSetting::isOrderPaused());

        // Restore back to normal
        $this->actingAs($manager)->post('/manager/traffic/toggle')->assertRedirect();
        $this->assertFalse(StoreSetting::isOrderPaused());
    }

    public function test_manager_can_monitor_cashier_activity_without_leaving_manager_layout(): void
    {
        $manager = $this->managerUser();
        $order = Order::create([
            'order_code' => 'ORD-MONITOR-' . uniqid(),
            'table_number' => '08',
            'customer_name' => 'Pelanggan Monitor',
            'status' => Order::STATUS_PAID,
            'payment_method' => 'cash',
            'total_amount' => 25000,
        ]);

        $response = $this->actingAs($manager)->get('/manager/cashier/monitor');

        $response->assertOk();
        $response->assertSee('MANAGER PORTAL');
        $response->assertSee('Pantau Kegiatan Kasir');
        $response->assertSee($order->order_code);
        $response->assertSee('setInterval', false);
        $response->assertDontSee('KONSOL KASIR');
    }

    public function test_manager_menu_stock_toggle(): void
    {
        $manager = $this->managerUser();
        $menu = Menu::first();
        $initialStock = $menu->is_available;

        $this->actingAs($manager)->post("/manager/menus/{$menu->id}/toggle-stock")->assertRedirect();
        $menu->refresh();
        $this->assertEquals(!$initialStock, $menu->is_available);

        // Toggle back
        $this->actingAs($manager)->post("/manager/menus/{$menu->id}/toggle-stock")->assertRedirect();
        $menu->refresh();
        $this->assertEquals($initialStock, $menu->is_available);
    }

    public function test_manager_table_management_and_print_canvas(): void
    {
        $manager = $this->managerUser();

        $tablesIndex = $this->actingAs($manager)->get('/manager/tables');
        $tablesIndex->assertStatus(200);
        $tablesIndex->assertSee('Meja');

        // Mass generate
        $massResponse = $this->actingAs($manager)->post('/manager/tables/mass-generate', [
            'from'     => 40,
            'to'       => 42,
            'capacity' => 6,
        ]);
        $massResponse->assertRedirect();

        $this->assertDatabaseHas('tables', ['table_number' => '40']);
        $this->assertDatabaseHas('tables', ['table_number' => '41']);
        $this->assertDatabaseHas('tables', ['table_number' => '42']);

        // Print Canvas renders
        $printResponse = $this->actingAs($manager)->get('/manager/tables/print-qrs');
        $printResponse->assertStatus(200);
        $printResponse->assertSee('MEJA 40');
        $printResponse->assertSee('signature%3D', false);
    }

    public function test_manager_financial_reports(): void
    {
        $manager = $this->managerUser();

        $reportResponse = $this->actingAs($manager)->get('/manager/reports?range=today');
        $reportResponse->assertStatus(200);
        $reportResponse->assertSee('Total Omzet Bersih');
    }

    public function test_customer_can_cancel_order_during_payment_and_before_checkout(): void
    {
        $menu = Menu::first();
        $this->withSession(['table_number' => '05']);

        // 1. Cancel before checkout (cart clear)
        $this->post('/cart/add', ['menu_id' => $menu->id, 'quantity' => 1])->assertRedirect();
        $this->assertTrue(session()->has('cart'));
        $this->post('/cart/clear')->assertRedirect();
        $this->assertFalse(session()->has('cart'));

        // 2. Cancel in payment stage
        $order = Order::create([
            'order_code' => 'ORD-CANCEL-' . uniqid(),
            'table_number' => '05',
            'customer_name' => 'Budi',
            'status' => Order::STATUS_PENDING_PAYMENT,
            'payment_method' => 'qris',
            'total_amount' => 30000,
        ]);

        $cancelResponse = $this->post("/order/cancel/{$order->order_code}");
        $cancelResponse->assertRedirect('/order');

        $order->refresh();
        $this->assertEquals(Order::STATUS_CANCELLED, $order->status);
    }

    public function test_cash_order_enters_cashier_directly_while_non_cash_waits_for_payment(): void
    {
        $cashier = $this->cashierUser();

        // Non-cash order without customer payment
        $qrisOrder = Order::create([
            'order_code' => 'ORD-QRIS-' . uniqid(),
            'table_number' => '02',
            'customer_name' => 'Doni',
            'status' => Order::STATUS_PENDING_PAYMENT,
            'payment_method' => 'qris',
            'total_amount' => 45000,
            'customer_paid_at' => null,
        ]);

        // Cash order
        $cashOrder = Order::create([
            'order_code' => 'ORD-CASH-' . uniqid(),
            'table_number' => '03',
            'customer_name' => 'Sari',
            'status' => Order::STATUS_PENDING_PAYMENT,
            'payment_method' => 'cash',
            'total_amount' => 20000,
            'customer_paid_at' => now(),
        ]);

        // Cashier sees cash order but does NOT see unpaid QRIS order
        $cashierView = $this->actingAs($cashier)->get('/cashier?status=PENDING_PAYMENT');
        $cashierView->assertSee($cashOrder->order_code);
        $cashierView->assertDontSee($qrisOrder->order_code);

        // When customer simulates payment for QRIS order
        $this->post("/order/simulate-pay/{$qrisOrder->order_code}")->assertRedirect();
        $qrisOrder->refresh();
        $this->assertNotNull($qrisOrder->customer_paid_at);

        // Now QRIS order appears in cashier
        $cashierViewAfterPay = $this->actingAs($cashier)->get('/cashier?status=PENDING_PAYMENT');
        $cashierViewAfterPay->assertSee($qrisOrder->order_code);
    }

    public function test_cashier_can_create_walk_in_direct_order_with_empty_table(): void
    {
        $cashier = $this->cashierUser();
        $menu = Menu::first();

        // Check create form loads available empty tables
        $formView = $this->actingAs($cashier)->get('/cashier/order/create');
        $formView->assertStatus(200);
        $formView->assertSee('Pemesanan Walk-in');

        // Submit walk-in order
        $storeResponse = $this->actingAs($cashier)->post('/cashier/order/store', [
            'table_number' => '01',
            'customer_name' => 'Pelanggan Meja 1',
            'payment_method' => 'cash',
            'items' => [
                [
                    'menu_id' => $menu->id,
                    'quantity' => 2,
                    'spicy_level' => 1,
                    'notes' => 'Langsung santap',
                ],
            ],
            'order_notes' => 'Pesanan walk-in counter',
        ]);

        $storeResponse->assertRedirect();

        $createdOrder = Order::where('table_number', '01')->latest()->first();
        $this->assertNotNull($createdOrder);
        $this->assertEquals(Order::STATUS_PAID, $createdOrder->status);
        $this->assertNotNull($createdOrder->paid_at);
        $this->assertNotNull($createdOrder->customer_paid_at);
        $this->assertCount(1, $createdOrder->items);
    }

    public function test_customer_active_order_preserved_on_back_and_refresh(): void
    {
        $order = Order::create([
            'order_code' => 'ORD-PERSIST-' . uniqid(),
            'table_number' => '05',
            'customer_name' => 'Tina',
            'status' => Order::STATUS_PENDING_PAYMENT,
            'payment_method' => 'cash',
            'total_amount' => 50000,
        ]);

        // Simulating customer clicking back to checkout with empty cart
        $response = $this->withSession(['active_order_code' => $order->order_code, 'cart' => []])
            ->get('/order/checkout');

        // Redirects to track page instead of wiping order and going to empty catalog
        $response->assertRedirect("/order/track/{$order->order_code}");

        // Visiting catalog shows active order banner
        $catalogResponse = $this->withSession(['active_order_code' => $order->order_code])
            ->get('/order');
        $catalogResponse->assertStatus(200);
        $catalogResponse->assertSee($order->order_code);
        $catalogResponse->assertSee('PESANAN ANDA SEDANG AKTIF');
    }

    public function test_all_customer_payment_methods_require_cashier_approval_before_paid_status(): void
    {
        $cashier = $this->cashierUser();
        $menu = Menu::first();

        foreach (['cash', 'qris', 'transfer', 'debit'] as $method) {
            $this->withSession(['table_number' => '05'])
                ->post('/cart/add', ['menu_id' => $menu->id, 'quantity' => 1])
                ->assertRedirect();

            $tokens = $this->validCheckoutTokens();

            $this->post('/order/submit', [
                'customer_name' => 'Test ' . strtoupper($method),
                'payment_method' => $method,
            ] + $tokens)->assertRedirect();

            $order = Order::where('customer_name', 'Test ' . strtoupper($method))->latest('id')->first();
            $this->assertNotNull($order);
            $this->assertEquals(Order::STATUS_PENDING_PAYMENT, $order->status);
            $this->assertNull($order->paid_at);

            $trackBefore = $this->get("/order/track/{$order->order_code}");
            $trackBefore->assertOk();
            $trackBefore->assertSee('BELUM DIBAYAR');
            $trackBefore->assertDontSee('SUDAH DIBAYAR');
            if ($method === 'debit') {
                $trackBefore->assertSee('Kartu Debit / mesin EDC');
                $trackBefore->assertDontSee('8920-1284-9900');
            }

            $this->actingAs($cashier)->post("/cashier/order/{$order->id}/approve")->assertRedirect();
            $order->refresh();
            $this->assertEquals(Order::STATUS_PAID, $order->status);
            $this->assertNotNull($order->paid_at);

            $trackAfter = $this->get("/order/track/{$order->order_code}");
            $trackAfter->assertOk();
            $trackAfter->assertSee('SUDAH DIBAYAR');

            $order->items()->delete();
            $order->delete();
        }
    }

    public function test_manager_can_configure_custom_max_spicy_level_on_create_and_edit(): void
    {
        $manager = $this->managerUser();
        $category = Category::first();

        $this->actingAs($manager)->post('/manager/menus', [
            'category_id' => $category->id,
            'name' => 'Mie Uji Level Pedas',
            'price' => 18000,
            'has_spicy_levels' => '1',
            'max_spicy_level' => 5,
            'is_available' => '1',
        ])->assertRedirect('/manager/menus');

        $menu = Menu::where('name', 'Mie Uji Level Pedas')->latest('id')->first();
        $this->assertNotNull($menu);
        $this->assertTrue($menu->has_spicy_levels);
        $this->assertEquals(5, $menu->max_spicy_level);

        $this->actingAs($manager)->put("/manager/menus/{$menu->id}", [
            'category_id' => $category->id,
            'name' => 'Mie Uji Level Pedas',
            'price' => 18000,
            'has_spicy_levels' => '1',
            'max_spicy_level' => 4,
            'is_available' => '1',
        ])->assertRedirect('/manager/menus');

        $menu->refresh();
        $this->assertEquals(4, $menu->max_spicy_level);

        $this->post('/cart/add', [
            'menu_id' => $menu->id,
            'quantity' => 1,
            'spicy_level' => 7,
        ])->assertRedirect();

        $cart = session('cart', []);
        $added = collect($cart)->firstWhere('menu_id', $menu->id);
        $this->assertNotNull($added);
        $this->assertEquals(4, $added['spicy_level']);

        $menu->delete();
    }

    public function test_cashier_and_manager_receive_3_minute_paid_and_15_minute_kitchen_delay_alerts(): void
    {
        $cashier = $this->cashierUser();
        $manager = $this->managerUser();

        // Within threshold: should NOT trigger alerts
        $freshPaid = Order::create([
            'order_code' => 'ORD-FRESH-PAID-' . uniqid(),
            'table_number' => '11',
            'customer_name' => 'Fresh Paid',
            'status' => Order::STATUS_PAID,
            'payment_method' => 'cash',
            'total_amount' => 15000,
            'paid_at' => now()->subMinutes(2),
        ]);

        $freshPreparing = Order::create([
            'order_code' => 'ORD-FRESH-PREP-' . uniqid(),
            'table_number' => '12',
            'customer_name' => 'Fresh Prep',
            'status' => Order::STATUS_PREPARING,
            'payment_method' => 'cash',
            'total_amount' => 15000,
            'paid_at' => now()->subMinutes(12),
            'preparing_at' => now()->subMinutes(10),
        ]);

        // Overdue: paid >= 3 min not cooked, and preparing >= 15 min not delivered
        $overduePaid = Order::create([
            'order_code' => 'ORD-LATE-PAID-' . uniqid(),
            'table_number' => '13',
            'customer_name' => 'Late Paid',
            'status' => Order::STATUS_PAID,
            'payment_method' => 'qris',
            'total_amount' => 25000,
            'paid_at' => now()->subMinutes(4),
        ]);

        $overduePreparing = Order::create([
            'order_code' => 'ORD-LATE-PREP-' . uniqid(),
            'table_number' => '14',
            'customer_name' => 'Late Prep',
            'status' => Order::STATUS_PREPARING,
            'payment_method' => 'cash',
            'total_amount' => 30000,
            'paid_at' => now()->subMinutes(20),
            'preparing_at' => now()->subMinutes(16),
        ]);

        try {
            // Both cashier (user kantin) and manager see both overdue alerts via API and portal pages
            foreach ([$cashier, $manager] as $staff) {
                $json = $this->actingAs($staff)->getJson('/cashier/order-alerts')->assertOk();
                $codes = collect($json->json('alerts'))->pluck('order_code')->all();

                $this->assertContains($overduePaid->order_code, $codes);
                $this->assertContains($overduePreparing->order_code, $codes);
                $this->assertNotContains($freshPaid->order_code, $codes);
                $this->assertNotContains($freshPreparing->order_code, $codes);
            }

            $this->actingAs($cashier)->get('/cashier')
                ->assertOk()
                ->assertSee('order-alerts-popup')
                ->assertSee('order-alerts-bell-btn')
                ->assertSee('order-alerts-badge')
                ->assertSee('order-bell-ring')
                ->assertSee('order-alerts-dropdown')
                ->assertSee($overduePaid->order_code)
                ->assertSee($overduePreparing->order_code);

            $this->actingAs($manager)->get('/manager')
                ->assertOk()
                ->assertSee('order-alerts-popup')
                ->assertSee('order-alerts-bell-btn')
                ->assertSee('order-alerts-badge')
                ->assertSee('order-bell-ring')
                ->assertSee('order-alerts-dropdown')
                ->assertSee($overduePaid->order_code)
                ->assertSee($overduePreparing->order_code);

            // Moving paid order to PREPARING sets preparing_at and clears 3-min alert
            $this->actingAs($cashier)->post("/cashier/order/{$overduePaid->id}/status", [
                'status' => Order::STATUS_PREPARING,
            ])->assertRedirect();
            $overduePaid->refresh();
            $this->assertNotNull($overduePaid->preparing_at);

            // Moving preparing order to COMPLETED clears 15-min alert
            $this->actingAs($cashier)->post("/cashier/order/{$overduePreparing->id}/status", [
                'status' => Order::STATUS_COMPLETED,
            ])->assertRedirect();

            $afterCodes = collect(
                $this->actingAs($manager)->getJson('/cashier/order-alerts')->assertOk()->json('alerts')
            )->pluck('order_code')->all();

            $this->assertNotContains($overduePaid->order_code, $afterCodes);
            $this->assertNotContains($overduePreparing->order_code, $afterCodes);
        } finally {
            Order::whereIn('id', [
                $freshPaid->id,
                $freshPreparing->id,
                $overduePaid->id,
                $overduePreparing->id,
            ])->delete();
        }
    }

    public function test_completed_order_occupies_table_for_configured_minutes_and_can_be_cleared_manually(): void
    {
        $cashier = $this->cashierUser();
        $manager = $this->managerUser();
        $previousSetting = StoreSetting::get('table_clear_minutes');

        // Reset to default 45 min
        StoreSetting::where('key', 'table_clear_minutes')->delete();
        $this->assertEquals(45, StoreSetting::tableClearMinutes());

        $recentCompleted = Order::create([
            'order_code' => 'ORD-TBL-RECENT-' . uniqid(),
            'table_number' => '15',
            'customer_name' => 'Recent Diner',
            'status' => Order::STATUS_COMPLETED,
            'payment_method' => 'cash',
            'total_amount' => 25000,
            'paid_at' => now()->subMinutes(35),
            'preparing_at' => now()->subMinutes(30),
            'completed_at' => now()->subMinutes(20),
        ]);

        $expiredCompleted = Order::create([
            'order_code' => 'ORD-TBL-EXPIRED-' . uniqid(),
            'table_number' => '16',
            'customer_name' => 'Expired Diner',
            'status' => Order::STATUS_COMPLETED,
            'payment_method' => 'cash',
            'total_amount' => 25000,
            'paid_at' => now()->subMinutes(60),
            'preparing_at' => now()->subMinutes(55),
            'completed_at' => now()->subMinutes(46),
        ]);

        $manualByManager = Order::create([
            'order_code' => 'ORD-TBL-MGR-' . uniqid(),
            'table_number' => '17',
            'customer_name' => 'Manager Clear Diner',
            'status' => Order::STATUS_COMPLETED,
            'payment_method' => 'qris',
            'total_amount' => 30000,
            'paid_at' => now()->subMinutes(20),
            'preparing_at' => now()->subMinutes(15),
            'completed_at' => now()->subMinutes(5),
        ]);

        try {
            // 20m after completed -> still occupied; 46m after completed -> auto-cleared
            $occupied = CafeTable::occupiedTableNumbers();
            $this->assertContains('15', $occupied);
            $this->assertContains('17', $occupied);
            $this->assertNotContains('16', $occupied);

            $expiredCompleted->refresh();
            $this->assertNotNull($expiredCompleted->table_cleared_at);

            // Cashier clears table 15 manually
            $this->actingAs($cashier)->post('/cashier/tables/15/clear')->assertRedirect();
            $recentCompleted->refresh();
            $this->assertNotNull($recentCompleted->table_cleared_at);
            $this->assertNotContains('15', CafeTable::occupiedTableNumbers());

            // Manager clears table 17 manually
            $this->actingAs($manager)->post('/cashier/tables/17/clear')->assertRedirect();
            $manualByManager->refresh();
            $this->assertNotNull($manualByManager->table_cleared_at);
            $this->assertNotContains('17', CafeTable::occupiedTableNumbers());

            // Manager updates auto-clear duration to 10 minutes
            $this->actingAs($manager)->post('/manager/tables/clear-time', [
                'table_clear_minutes' => 10,
            ])->assertRedirect();
            $this->assertEquals(10, StoreSetting::tableClearMinutes());

            // New order completed 12 minutes ago is now auto-cleared under the 10-minute setting
            $shortWindowOrder = Order::create([
                'order_code' => 'ORD-TBL-SHORT-' . uniqid(),
                'table_number' => '18',
                'customer_name' => 'Short Window Diner',
                'status' => Order::STATUS_COMPLETED,
                'payment_method' => 'cash',
                'total_amount' => 20000,
                'paid_at' => now()->subMinutes(20),
                'preparing_at' => now()->subMinutes(15),
                'completed_at' => now()->subMinutes(12),
            ]);

            $this->assertNotContains('18', CafeTable::occupiedTableNumbers());
            $shortWindowOrder->refresh();
            $this->assertNotNull($shortWindowOrder->table_cleared_at);
            $shortWindowOrder->delete();
        } finally {
            Order::whereIn('id', [
                $recentCompleted->id,
                $expiredCompleted->id,
                $manualByManager->id,
            ])->delete();

            if ($previousSetting !== null) {
                StoreSetting::set('table_clear_minutes', $previousSetting);
            } else {
                StoreSetting::where('key', 'table_clear_minutes')->delete();
            }
        }
    }

    public function test_previous_day_orders_reset_from_daily_ops_and_appear_in_manager_reports(): void
    {
        $cashier = $this->cashierUser();
        $manager = $this->managerUser();

        $yesterday = now()->subDay();

        $yesterdayUnresolved = Order::create([
            'order_code' => 'ORD-YEST-UNRES-' . uniqid(),
            'table_number' => '19',
            'customer_name' => 'Kemarin Belum Selesai',
            'status' => Order::STATUS_PREPARING,
            'payment_method' => 'cash',
            'total_amount' => 22000,
            'paid_at' => $yesterday,
            'preparing_at' => $yesterday,
        ]);
        $yesterdayUnresolved->forceFill(['created_at' => $yesterday, 'updated_at' => $yesterday])->saveQuietly();

        $yesterdayResolved = Order::create([
            'order_code' => 'ORD-YEST-DONE-' . uniqid(),
            'table_number' => '20',
            'customer_name' => 'Kemarin Selesai',
            'status' => Order::STATUS_COMPLETED,
            'payment_method' => 'qris',
            'total_amount' => 35000,
            'paid_at' => $yesterday,
            'preparing_at' => $yesterday,
            'completed_at' => $yesterday,
        ]);
        $yesterdayResolved->forceFill(['created_at' => $yesterday, 'updated_at' => $yesterday])->saveQuietly();

        try {
            // Daily operational views, table occupancy, alerts, and customer active session are reset for today
            $this->actingAs($cashier)->get('/cashier?status=all')
                ->assertOk()
                ->assertDontSee($yesterdayUnresolved->order_code)
                ->assertDontSee($yesterdayResolved->order_code);

            $this->actingAs($manager)->get('/manager/cashier/monitor?status=all')
                ->assertOk()
                ->assertDontSee($yesterdayUnresolved->order_code)
                ->assertDontSee($yesterdayResolved->order_code);

            $alertCodes = collect(
                $this->actingAs($cashier)->getJson('/cashier/order-alerts')->assertOk()->json('alerts')
            )->pluck('order_code')->all();
            $this->assertNotContains($yesterdayUnresolved->order_code, $alertCodes);

            $occupied = \App\Models\CafeTable::occupiedTableNumbers();
            $this->assertNotContains('19', $occupied);
            $this->assertNotContains('20', $occupied);

            $this->withSession(['active_order_code' => $yesterdayUnresolved->order_code])
                ->get('/order')
                ->assertOk()
                ->assertDontSee($yesterdayUnresolved->order_code)
                ->assertSessionMissing('active_order_code');

            // Manager report automatically shows unresolved notice and both resolved & unresolved yesterday orders
            $this->actingAs($manager)->get('/manager/reports?range=today')
                ->assertOk()
                ->assertSee('belum terselesaikan');

            $this->actingAs($manager)->get('/manager/reports?range=yesterday')
                ->assertOk()
                ->assertSee($yesterdayUnresolved->order_code)
                ->assertSee($yesterdayResolved->order_code)
                ->assertSee('Belum Terselesaikan')
                ->assertSee('Sudah Terselesaikan');
        } finally {
            Order::whereIn('id', [$yesterdayUnresolved->id, $yesterdayResolved->id])->delete();
        }
    }

    public function test_manager_can_download_complete_daily_weekly_and_monthly_reports(): void
    {
        $manager = $this->managerUser();
        $cashier = $this->cashierUser();
        $menu = Menu::first();

        $todayOrder = Order::create([
            'order_code' => 'ORD-DL-DAY-' . uniqid(),
            'table_number' => '05',
            'customer_name' => 'Pelanggan Harian',
            'status' => Order::STATUS_COMPLETED,
            'payment_method' => 'qris',
            'total_amount' => 25000,
            'paid_at' => now(),
            'preparing_at' => now(),
            'completed_at' => now(),
        ]);
        \App\Models\OrderItem::create([
            'order_id' => $todayOrder->id,
            'menu_id' => $menu->id,
            'menu_name' => $menu->name,
            'price' => 25000,
            'quantity' => 1,
            'spicy_level' => 2,
            'subtotal' => 25000,
        ]);

        $weekOrder = Order::create([
            'order_code' => 'ORD-DL-WK-' . uniqid(),
            'table_number' => '06',
            'customer_name' => 'Pelanggan Mingguan',
            'status' => Order::STATUS_PAID,
            'payment_method' => 'cash',
            'total_amount' => 30000,
            'paid_at' => now()->subDays(4),
        ]);
        $weekOrder->forceFill(['created_at' => now()->subDays(4), 'updated_at' => now()->subDays(4)])->saveQuietly();

        $monthOrder = Order::create([
            'order_code' => 'ORD-DL-MO-' . uniqid(),
            'table_number' => '07',
            'customer_name' => 'Pelanggan Bulanan',
            'status' => Order::STATUS_COMPLETED,
            'payment_method' => 'transfer',
            'total_amount' => 45000,
            'paid_at' => now()->subDays(20),
            'completed_at' => now()->subDays(20),
        ]);
        $monthOrder->forceFill(['created_at' => now()->subDays(20), 'updated_at' => now()->subDays(20)])->saveQuietly();

        try {
            // Cashier cannot download manager reports
            $this->actingAs($cashier)->get('/manager/reports/download?range=today')->assertRedirect('/cashier');

            // Daily report
            $dailyRes = $this->actingAs($manager)->get('/manager/reports/download?range=today');
            $dailyRes->assertOk();
            $dailyRes->assertHeader('content-disposition', 'attachment; filename=laporan-harian-' . now()->format('Y-m-d') . '.csv');
            $dailyCsv = $dailyRes->streamedContent();
            $this->assertStringContainsString($todayOrder->order_code, $dailyCsv);
            $this->assertStringContainsString($menu->name, $dailyCsv);
            $this->assertStringContainsString('Sudah Terselesaikan', $dailyCsv);
            $this->assertStringNotContainsString($weekOrder->order_code, $dailyCsv);

            // Weekly report includes today + 4 days ago, excludes 20 days ago
            $weekRes = $this->actingAs($manager)->get('/manager/reports/download?range=week');
            $weekRes->assertOk();
            $weekRes->assertHeader('content-disposition', 'attachment; filename=laporan-mingguan-' . now()->format('Y-m-d') . '.csv');
            $weekCsv = $weekRes->streamedContent();
            $this->assertStringContainsString($todayOrder->order_code, $weekCsv);
            $this->assertStringContainsString($weekOrder->order_code, $weekCsv);
            $this->assertStringContainsString('Belum Terselesaikan', $weekCsv);
            $this->assertStringNotContainsString($monthOrder->order_code, $weekCsv);

            // Monthly report includes all three
            $monthRes = $this->actingAs($manager)->get('/manager/reports/download?range=month');
            $monthRes->assertOk();
            $monthRes->assertHeader('content-disposition', 'attachment; filename=laporan-bulanan-' . now()->format('Y-m-d') . '.csv');
            $monthCsv = $monthRes->streamedContent();
            $this->assertStringContainsString($todayOrder->order_code, $monthCsv);
            $this->assertStringContainsString($weekOrder->order_code, $monthCsv);
            $this->assertStringContainsString($monthOrder->order_code, $monthCsv);
        } finally {
            $todayOrder->items()->delete();
            Order::whereIn('id', [$todayOrder->id, $weekOrder->id, $monthOrder->id])->delete();
        }
    }

    public function test_double_order_and_double_payment_are_prevented_across_all_transaction_flows(): void
    {
        $cashier = $this->cashierUser();
        $menu = Menu::first();
        $custKey = 'cust-idem-' . uniqid();
        $walkinKey = 'walkin-idem-' . uniqid();

        try {
            // 1. Customer double-submit with same idempotency key creates only 1 order
            $this->withSession(['table_number' => '05'])
                ->post('/cart/add', ['menu_id' => $menu->id, 'quantity' => 1])
                ->assertRedirect();

            $cart = session('cart');
            $tokens = $this->validCheckoutTokens();

            $firstCust = $this->post('/order/submit', [
                'customer_name' => 'Anti Double Customer',
                'payment_method' => 'qris',
                '_idempotency_key' => $custKey,
            ] + $tokens);
            $firstCust->assertRedirect();

            // Even if session still had cart in a race, same idempotency key must NOT create a 2nd order
            $secondCust = $this->withSession(['table_number' => '05', 'cart' => $cart])
                ->post('/order/submit', [
                    'customer_name' => 'Anti Double Customer',
                    'payment_method' => 'qris',
                    '_idempotency_key' => $custKey,
                ] + $tokens);
            $secondCust->assertRedirect();

            $this->assertEquals(1, Order::where('idempotency_key', $custKey)->count());
            $custOrder = Order::where('idempotency_key', $custKey)->firstOrFail();

            // 2. Customer double simulate-pay keeps original customer_paid_at
            $this->post("/order/simulate-pay/{$custOrder->order_code}")->assertRedirect();
            $custOrder->refresh();
            $firstConfirmedAt = $custOrder->customer_paid_at;
            $this->assertNotNull($firstConfirmedAt);

            $this->travel(5)->seconds();
            $this->post("/order/simulate-pay/{$custOrder->order_code}")
                ->assertRedirect()
                ->assertSessionHas('info');
            $custOrder->refresh();
            $this->assertEquals($firstConfirmedAt->timestamp, $custOrder->customer_paid_at->timestamp);

            // 3. Double cashier payment approval succeeds once and blocks second attempt
            $this->actingAs($cashier)->post("/cashier/order/{$custOrder->id}/approve")
                ->assertRedirect()
                ->assertSessionHas('success');
            $custOrder->refresh();
            $paidAt = $custOrder->paid_at;

            $this->travel(5)->seconds();
            $this->actingAs($cashier)->post("/cashier/order/{$custOrder->id}/approve")
                ->assertRedirect()
                ->assertSessionHas('error');
            $custOrder->refresh();
            $this->assertEquals($paidAt->timestamp, $custOrder->paid_at->timestamp);

            // 4. Rejecting or customer-cancelling an already PAID order is blocked, and invalid transition blocked
            $this->actingAs($cashier)->post("/cashier/order/{$custOrder->id}/reject")
                ->assertRedirect()
                ->assertSessionHas('error');
            $this->post("/order/cancel/{$custOrder->order_code}")
                ->assertRedirect()
                ->assertSessionHas('error');
            $this->actingAs($cashier)->post("/cashier/order/{$custOrder->id}/status", ['status' => Order::STATUS_COMPLETED])
                ->assertRedirect()
                ->assertSessionHas('error');
            $custOrder->refresh();
            $this->assertEquals(Order::STATUS_PAID, $custOrder->status);

            // 5. Cashier walk-in double-submit with same idempotency key creates only 1 order
            $payload = [
                'table_number' => '02',
                'customer_name' => 'Anti Double Walkin',
                'payment_method' => 'cash',
                '_idempotency_key' => $walkinKey,
                'items' => [['menu_id' => $menu->id, 'quantity' => 2]],
            ];
            $this->actingAs($cashier)->post('/cashier/order/store', $payload)->assertRedirect();
            $this->actingAs($cashier)->post('/cashier/order/store', $payload)->assertRedirect();
            $this->assertEquals(1, Order::where('idempotency_key', $walkinKey)->count());
        } finally {
            $this->travelBack();
            $ids = Order::whereIn('idempotency_key', [$custKey, $walkinKey])->pluck('id');
            if ($ids->isNotEmpty()) {
                \App\Models\OrderItem::whereIn('order_id', $ids)->delete();
                Order::whereIn('id', $ids)->delete();
            }
        }
    }

    public function test_bot_detection_price_integrity_rate_limiting_and_security_headers(): void
    {
        $menu = Menu::first();

        // 1. Security headers present on public pages
        $catalog = $this->get('/order')->assertOk();
        $catalog->assertHeader('X-Content-Type-Options', 'nosniff');
        $catalog->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        // 2. Known bot User-Agent blocked on transaction endpoints
        $this->withHeaders(['User-Agent' => 'curl/8.4.0'])
            ->post('/cart/add', ['menu_id' => $menu->id, 'quantity' => 1])
            ->assertForbidden();
        $this->flushHeaders();

        // 3. Honeypot filled -> blocked as bot
        $this->withSession(['table_number' => '05'])
            ->post('/cart/add', [
                'menu_id' => $menu->id,
                'quantity' => 1,
                '_hp_contact' => 'https://spam.example',
            ])
            ->assertForbidden();

        // Add valid item for checkout bot-challenge tests
        $this->withSession(['table_number' => '05'])
            ->post('/cart/add', ['menu_id' => $menu->id, 'quantity' => 2])
            ->assertRedirect();

        // 4. Direct POST /order/submit without checkout challenge -> blocked
        $this->post('/order/submit', ['payment_method' => 'qris'])->assertForbidden();

        // 5. Sub-human speed (< 1 second after checkout load) -> blocked
        $checkout = $this->get('/order/checkout')->assertOk();
        preg_match('/name="_tx_sig" value="([^"]+)"/', $checkout->getContent(), $sigMatch);
        preg_match('/data-proof="([^"]+)"/', $checkout->getContent(), $proofMatch);

        $this->post('/order/submit', [
            'payment_method' => 'qris',
            '_tx_sig' => $sigMatch[1] ?? '',
            '_tx_human' => $proofMatch[1] ?? '',
        ])->assertForbidden();

        // 6. Missing human interaction proof even after 2s -> blocked
        $this->travel(2)->seconds();
        $this->post('/order/submit', [
            'payment_method' => 'qris',
            '_tx_sig' => $sigMatch[1] ?? '',
            '_tx_human' => 'forged',
        ])->assertForbidden();

        // 7. Forged cart price in session is ignored; authoritative DB price is enforced
        $tamperedCart = session('cart');
        foreach ($tamperedCart as $k => $v) {
            $tamperedCart[$k]['price'] = 1; // attacker tries Rp 1
        }
        $this->withSession(['cart' => $tamperedCart])->post('/order/submit', [
            'customer_name' => 'Price Integrity Check',
            'payment_method' => 'qris',
            '_tx_sig' => $sigMatch[1] ?? '',
            '_tx_human' => $proofMatch[1] ?? '',
        ])->assertRedirect();

        $created = Order::where('customer_name', 'Price Integrity Check')->latest('id')->first();
        $this->assertNotNull($created);
        $this->assertEquals((float) $menu->price * 2, (float) $created->total_amount);

        $created->items()->delete();
        $created->delete();
        $this->travelBack();

        // 8. Brute-force login protection (5 attempts/min -> 6th returns 429)
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', [
                'email' => 'attacker@example.com',
                'password' => 'wrongpass',
            ])->assertRedirect();
        }
        $this->post('/login', [
            'email' => 'attacker@example.com',
            'password' => 'wrongpass',
        ])->assertStatus(429);
    }

    public function test_manager_dashboard_and_reports_render_colorful_payment_and_product_charts(): void
    {
        $manager = $this->managerUser();
        $menu = Menu::first();

        $order = Order::create([
            'order_code' => 'ORD-CHART-' . uniqid(),
            'table_number' => '05',
            'customer_name' => 'Chart Test Customer',
            'status' => Order::STATUS_COMPLETED,
            'payment_method' => 'qris',
            'total_amount' => 50000,
            'paid_at' => now(),
            'preparing_at' => now(),
            'completed_at' => now(),
        ]);
        \App\Models\OrderItem::create([
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'menu_name' => $menu->name,
            'price' => 25000,
            'quantity' => 2,
            'spicy_level' => 1,
            'subtotal' => 50000,
        ]);

        try {
            $this->actingAs($manager)->get('/manager')
                ->assertOk()
                ->assertSee('Grafik Pembayaran')
                ->assertSee('Grafik Penjualan Produk')
                ->assertSee('stroke="#10b981"', false)
                ->assertSee($menu->name);

            $this->actingAs($manager)->get('/manager/reports?range=today')
                ->assertOk()
                ->assertSee('Grafik Pembayaran')
                ->assertSee('Grafik Penjualan Produk')
                ->assertSee('stroke="#10b981"', false)
                ->assertSee('background-color: #10b981', false)
                ->assertSee($menu->name);
        } finally {
            $order->items()->delete();
            $order->delete();
        }
    }

    public function test_manager_can_upload_photo_and_video_for_menu_and_clean_up_on_delete(): void
    {
        Storage::fake('public');
        $manager = $this->managerUser();
        $category = Category::first();

        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $photoFile = UploadedFile::fake()->createWithContent('menu-photo.png', $pngBytes);

        // 1. Reject invalid file type
        $this->actingAs($manager)->post('/manager/menus', [
            'category_id' => $category->id,
            'name' => 'Menu File Invalid',
            'price' => 15000,
            'media_file' => UploadedFile::fake()->createWithContent('bad.txt', 'hello world'),
        ])->assertSessionHasErrors('media_file');

        // 2. Upload photo on create
        $this->actingAs($manager)->post('/manager/menus', [
            'category_id' => $category->id,
            'name' => 'Menu Upload Media Test',
            'price' => 22000,
            'is_available' => '1',
            'media_file' => $photoFile,
        ])->assertRedirect('/manager/menus');

        $menu = Menu::where('name', 'Menu Upload Media Test')->latest('id')->firstOrFail();
        $this->assertEquals('image', $menu->media_type);
        $this->assertStringStartsWith('/storage/menus/', $menu->image_url);
        $oldStoragePath = substr($menu->image_url, strlen('/storage/'));
        Storage::disk('public')->assertExists($oldStoragePath);

        $this->get('/order')->assertOk()->assertSee($menu->image_url);

        // 3. Update with MP4 video -> deletes old photo, stores video, renders <video>
        $mp4Bytes = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom";
        $videoFile = UploadedFile::fake()->createWithContent('menu-promo.mp4', $mp4Bytes);

        $this->actingAs($manager)->put("/manager/menus/{$menu->id}", [
            'category_id' => $category->id,
            'name' => 'Menu Upload Media Test',
            'price' => 22000,
            'is_available' => '1',
            'media_file' => $videoFile,
        ])->assertRedirect('/manager/menus');

        $menu->refresh();
        $this->assertEquals('video', $menu->media_type);
        $this->assertStringStartsWith('/storage/menus/', $menu->image_url);
        $newStoragePath = substr($menu->image_url, strlen('/storage/'));
        Storage::disk('public')->assertMissing($oldStoragePath);
        Storage::disk('public')->assertExists($newStoragePath);

        $this->get('/order')->assertOk()->assertSee('<video', false)->assertSee($menu->image_url);
        $this->actingAs($manager)->get('/manager/menus')->assertOk()->assertSee('<video', false);

        // 4. Delete menu cleans up uploaded file
        $this->actingAs($manager)->delete("/manager/menus/{$menu->id}")->assertRedirect('/manager/menus');
        Storage::disk('public')->assertMissing($newStoragePath);
    }

    public function test_manager_can_choose_csv_or_xlsx_in_report_download_popup(): void
    {
        $manager = $this->managerUser();

        $order = Order::create([
            'order_code' => 'ORD-XLSX-' . uniqid(),
            'table_number' => '05',
            'customer_name' => 'Excel Test',
            'status' => Order::STATUS_COMPLETED,
            'payment_method' => 'qris',
            'total_amount' => 33000,
            'paid_at' => now(),
            'completed_at' => now(),
        ]);

        try {
            // Reports page renders the pop-up modal with CSV & XLSX options
            $this->actingAs($manager)->get('/manager/reports?range=today')
                ->assertOk()
                ->assertSee('download-format-modal')
                ->assertSee('Download Format .CSV')
                ->assertSee('Download Format .XLSX');

            // XLSX download returns valid OOXML zip containing worksheet XML and order code
            $xlsxRes = $this->actingAs($manager)->get('/manager/reports/download?range=today&format=xlsx');
            $xlsxRes->assertOk();
            $xlsxRes->assertHeader('content-disposition', 'attachment; filename=laporan-harian-' . now()->format('Y-m-d') . '.xlsx');
            $binary = $xlsxRes->streamedContent();

            $tmp = tempnam(sys_get_temp_dir(), 'test_xlsx_');
            file_put_contents($tmp, $binary);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmp) === true);
            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $zip->close();
            @unlink($tmp);

            $this->assertNotFalse($sheetXml);
            $this->assertStringContainsString($order->order_code, $sheetXml);
            $this->assertStringContainsString('Sudah Terselesaikan', $sheetXml);
        } finally {
            $order->delete();
        }
    }

    public function test_manager_can_view_and_update_store_settings(): void
    {
        $cashier = $this->cashierUser();
        $manager = $this->managerUser();

        $orig = [
            'cafe_name' => StoreSetting::get('cafe_name'),
            'store_address' => StoreSetting::get('store_address'),
            'wifi_ssid' => StoreSetting::get('wifi_ssid'),
            'wifi_pass' => StoreSetting::get('wifi_pass'),
            'table_clear_minutes' => StoreSetting::get('table_clear_minutes'),
            'is_order_paused' => StoreSetting::get('is_order_paused'),
        ];

        try {
            $this->actingAs($cashier)->get('/manager/settings')->assertRedirect('/cashier');

            $this->actingAs($manager)->get('/manager/settings')
                ->assertOk()
                ->assertSee('Pengaturan Cafe');

            $this->actingAs($manager)->post('/manager/settings', [
                'cafe_name' => 'Kopi Nusantara Test',
                'store_address' => 'Jl. Pengaturan No. 9',
                'wifi_ssid' => 'CafeWiFi99',
                'wifi_pass' => 'rahasia99',
                'table_clear_minutes' => 30,
                'is_order_paused' => '1',
            ])->assertRedirect();

            $this->assertEquals('Kopi Nusantara Test', StoreSetting::get('cafe_name'));
            $this->assertEquals('Jl. Pengaturan No. 9', StoreSetting::get('store_address'));
            $this->assertEquals('CafeWiFi99', StoreSetting::get('wifi_ssid'));
            $this->assertEquals('rahasia99', StoreSetting::get('wifi_pass'));
            $this->assertEquals(30, StoreSetting::tableClearMinutes());
            $this->assertTrue(StoreSetting::isOrderPaused());
        } finally {
            foreach ($orig as $k => $v) {
                if ($v !== null) {
                    StoreSetting::set($k, $v);
                } else {
                    StoreSetting::where('key', $k)->delete();
                }
            }
        }
    }

    public function test_unresolved_orders_go_to_temporary_revenue_and_not_net_revenue_in_reports_and_downloads(): void
    {
        $manager = $this->managerUser();
        $tomorrow = now()->addDay(); // isolated date check via range? No, use today and check exact ViewData!

        $completed = Order::create([
            'order_code' => 'ORD-REV-DONE-' . uniqid(),
            'table_number' => '05',
            'customer_name' => 'Sudah Selesai',
            'status' => Order::STATUS_COMPLETED,
            'payment_method' => 'cash',
            'total_amount' => 40000,
            'paid_at' => now(),
            'completed_at' => now(),
        ]);

        $unresolved = Order::create([
            'order_code' => 'ORD-REV-TEMP-' . uniqid(),
            'table_number' => '06',
            'customer_name' => 'Belum Selesai',
            'status' => Order::STATUS_PREPARING,
            'payment_method' => 'qris',
            'total_amount' => 77000,
            'paid_at' => now(),
            'preparing_at' => now(),
        ]);

        try {
            $res = $this->actingAs($manager)->get('/manager/reports?range=today');
            $res->assertOk()
                ->assertSee('Omzet Pendapatan Sementara')
                ->assertSee('Log Riwayat Transaksi');

            $viewData = $res->viewData('totalRevenue');
            $pendingData = $res->viewData('pendingRevenue');

            // Unresolved order (77,000) is in pendingRevenue and excluded from totalRevenue
            $completedOnlySum = (float) Order::where('created_at', '>=', \Carbon\Carbon::today())
                ->where('status', Order::STATUS_COMPLETED)
                ->sum('total_amount');
            $unresolvedOnlySum = (float) Order::where('created_at', '>=', \Carbon\Carbon::today())
                ->whereIn('status', [Order::STATUS_PENDING_PAYMENT, Order::STATUS_PAID, Order::STATUS_PREPARING])
                ->sum('total_amount');

            $this->assertEquals($completedOnlySum, $viewData);
            $this->assertEquals($unresolvedOnlySum, $pendingData);
            $this->assertGreaterThanOrEqual(77000, $pendingData);

            // Download CSV separates completed revenue vs temporary revenue
            $csv = $this->actingAs($manager)->get('/manager/reports/download?range=today&format=csv')
                ->assertOk()
                ->streamedContent();

            $this->assertStringContainsString('Total Omzet Bersih / Selesai (Rp)', $csv);
            $this->assertStringContainsString('Omzet Pendapatan Sementara - Belum Selesai (Rp)', $csv);
            $this->assertStringContainsString('DETAIL TRANSAKSI SELESAI (MASUK PENDAPATAN)', $csv);
            $this->assertStringContainsString('DETAIL PESANAN BELUM TERSELESAIKAN / DIBATALKAN (OMZET SEMENTARA - TIDAK MASUK PENDAPATAN)', $csv);
            $this->assertStringContainsString($completed->order_code, $csv);
            $this->assertStringContainsString($unresolved->order_code, $csv);
        } finally {
            Order::whereIn('id', [$completed->id, $unresolved->id])->delete();
        }
    }
}
