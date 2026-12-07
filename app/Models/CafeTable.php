<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;

class CafeTable extends Model
{
    use HasFactory;

    protected $table = 'tables';

    protected $fillable = [
        'table_number',
        'capacity',
        'qr_payload',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'capacity' => 'integer',
    ];

    public static function signedOrderUrl(string $tableNumber): string
    {
        return URL::signedRoute('customer.catalog', ['table' => $tableNumber]);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'table_number', 'table_number');
    }

    /**
     * Automatically mark expired completed orders and previous-day orders as table-cleared.
     */
    public static function autoClearExpiredTables(): void
    {
        $cutoff = now()->subMinutes(StoreSetting::tableClearMinutes())->toDateTimeString();
        $today = Carbon::today();

        Order::whereNull('table_cleared_at')
            ->where(function ($q) use ($cutoff, $today) {
                $q->where('created_at', '<', $today)
                  ->orWhere(function ($q2) use ($cutoff) {
                      $q2->where('status', Order::STATUS_COMPLETED)
                         ->whereRaw('COALESCE(completed_at, updated_at) <= ?', [$cutoff]);
                  });
            })
            ->update(['table_cleared_at' => now()]);
    }

    /**
     * Latest occupying order keyed by table_number (active orders or completed within stay window).
     */
    public static function occupiedOrders(): Collection
    {
        self::autoClearExpiredTables();
        $cutoff = now()->subMinutes(StoreSetting::tableClearMinutes())->toDateTimeString();

        return Order::query()
            ->today()
            ->whereNull('table_cleared_at')
            ->where(function ($q) use ($cutoff) {
                $q->whereIn('status', [
                    Order::STATUS_PENDING_PAYMENT,
                    Order::STATUS_PAID,
                    Order::STATUS_PREPARING,
                ])->orWhere(function ($q2) use ($cutoff) {
                    $q2->where('status', Order::STATUS_COMPLETED)
                       ->whereRaw('COALESCE(completed_at, updated_at) > ?', [$cutoff]);
                });
            })
            ->latest('id')
            ->get(['id', 'table_number', 'status', 'completed_at', 'updated_at', 'table_cleared_at'])
            ->unique('table_number')
            ->keyBy('table_number');
    }

    public static function occupiedTableNumbers(): array
    {
        return self::occupiedOrders()->pluck('table_number')->values()->all();
    }

    public static function clearTable(string $tableNumber): int
    {
        return Order::where('table_number', $tableNumber)
            ->whereNull('table_cleared_at')
            ->whereIn('status', [
                Order::STATUS_PENDING_PAYMENT,
                Order::STATUS_PAID,
                Order::STATUS_PREPARING,
                Order::STATUS_COMPLETED,
            ])
            ->update(['table_cleared_at' => now()]);
    }
}

