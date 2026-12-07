<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use HasFactory;

    public const STATUS_PENDING_PAYMENT = 'PENDING_PAYMENT';
    public const STATUS_PAID = 'PAID';
    public const STATUS_PREPARING = 'PREPARING';
    public const STATUS_COMPLETED = 'COMPLETED';
    public const STATUS_CANCELLED = 'CANCELLED';

    protected $fillable = [
        'order_code',
        'idempotency_key',
        'table_number',
        'customer_name',
        'status',
        'payment_method',
        'total_amount',
        'notes',
        'paid_at',
        'preparing_at',
        'customer_paid_at',
        'completed_at',
        'table_cleared_at',
    ];

    protected $casts = [
        'total_amount' => 'decimal:2',
        'paid_at' => 'datetime',
        'preparing_at' => 'datetime',
        'customer_paid_at' => 'datetime',
        'completed_at' => 'datetime',
        'table_cleared_at' => 'datetime',
    ];

    public static function generateOrderCode(): string
    {
        return 'ORD-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function scopeToday($query)
    {
        return $query->where('created_at', '>=', Carbon::today());
    }

    public function scopeForCashier($query)
    {
        return $query->where(function ($q) {
            $q->whereIn('payment_method', ['cash', 'debit'])
              ->orWhereNotNull('customer_paid_at')
              ->orWhereNotNull('paid_at')
              ->orWhereIn('status', [self::STATUS_PAID, self::STATUS_PREPARING, self::STATUS_COMPLETED]);
        });
    }

    public function getFormattedTotalAttribute(): string
    {
        return 'Rp ' . number_format($this->total_amount, 0, ',', '.');
    }

    public function getStatusLabelAttribute(): string
    {
        return match($this->status) {
            self::STATUS_PENDING_PAYMENT => 'Menunggu Pembayaran',
            self::STATUS_PAID => 'Terbayar (Siap Masak)',
            self::STATUS_PREPARING => 'Sedang Dimasak',
            self::STATUS_COMPLETED => 'Selesai Disajikan',
            self::STATUS_CANCELLED => 'Dibatalkan',
            default => $this->status,
        };
    }

    public function getPaymentMethodLabelAttribute(): string
    {
        return match(strtolower($this->payment_method)) {
            'qris' => 'QRIS (Gopay/OVO/Dana/BCA)',
            'cash' => 'Tunai di Kasir',
            'transfer' => 'Transfer Bank',
            'debit' => 'Kartu Debit / EDC',
            default => strtoupper($this->payment_method),
        };
    }

    public static function todayStatusCounts(bool $forCashier = false): array
    {
        $query = self::query()->today();
        if ($forCashier) {
            $query->forCashier();
        }

        $grouped = $query->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'pending'   => (int) ($grouped[self::STATUS_PENDING_PAYMENT] ?? 0),
            'paid'      => (int) ($grouped[self::STATUS_PAID] ?? 0),
            'preparing' => (int) ($grouped[self::STATUS_PREPARING] ?? 0),
            'completed' => (int) ($grouped[self::STATUS_COMPLETED] ?? 0),
        ];
    }

    /**
     * Get active delay alerts: paid >= 3m without cooking, or preparing >= 15m without delivery.
     */
    public static function overdueAlerts(): array
    {
        $now = now();
        $paidCutoff = $now->copy()->subMinutes(3)->toDateTimeString();
        $kitchenCutoff = $now->copy()->subMinutes(15)->toDateTimeString();

        return self::query()
            ->today()
            ->where(function ($q) use ($paidCutoff, $kitchenCutoff) {
                $q->where(function ($q2) use ($paidCutoff) {
                    $q2->where('status', self::STATUS_PAID)
                       ->whereRaw('COALESCE(paid_at, updated_at) <= ?', [$paidCutoff]);
                })->orWhere(function ($q2) use ($kitchenCutoff) {
                    $q2->where('status', self::STATUS_PREPARING)
                       ->whereRaw('COALESCE(preparing_at, updated_at) <= ?', [$kitchenCutoff]);
                });
            })
            ->orderByRaw('COALESCE(preparing_at, paid_at, updated_at) asc')
            ->get(['id', 'order_code', 'table_number', 'status', 'paid_at', 'preparing_at', 'updated_at'])
            ->map(function (self $order) use ($now) {
                $isUnprocessed = $order->status === self::STATUS_PAID;
                $since = $isUnprocessed
                    ? ($order->paid_at ?? $order->updated_at)
                    : ($order->preparing_at ?? $order->updated_at);
                $minutes = (int) $since->diffInMinutes($now);

                return [
                    'id' => $order->id,
                    'order_code' => $order->order_code,
                    'table_number' => $order->table_number,
                    'status' => $order->status,
                    'type' => $isUnprocessed ? 'unprocessed_paid' : 'undelivered_kitchen',
                    'minutes' => $minutes,
                    'title' => $isUnprocessed
                        ? 'Belum Diproses Masak (>= 3 Menit)'
                        : 'Belum Diantarkan (>= 15 Menit)',
                    'message' => $isUnprocessed
                        ? "Meja {$order->table_number} ({$order->order_code}) sudah dibayar {$minutes} menit lalu namun belum diproses masak."
                        : "Meja {$order->table_number} ({$order->order_code}) sudah {$minutes} menit di dapur namun belum diantarkan.",
                ];
            })
            ->values()
            ->all();
    }
}

