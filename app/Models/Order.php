<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Fillable([
    'code', 'user_id', 'staff_id', 'customer_name', 'phone', 'address', 'status',
    'payment_method', 'payment_status', 'total', 'pickup_date', 'notes',
])]
class Order extends Model
{
    public const STATUSES = [
        'pending' => 'Pending',
        'diproses' => 'Diproses',
        'selesai' => 'Selesai',
        'dibatalkan' => 'Dibatalkan',
    ];

    public const TRANSITIONS = [
        'pending' => ['diproses', 'dibatalkan'],
        'diproses' => ['selesai', 'dibatalkan'],
        'selesai' => [],
        'dibatalkan' => [],
    ];

    public const PAYMENT_METHODS = [
        'tunai' => 'Tunai',
        'transfer' => 'Transfer',
    ];

    public const PAYMENT_STATUSES = [
        'belum_bayar' => 'Belum bayar',
        'lunas' => 'Lunas',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'integer',
            'pickup_date' => 'date',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public static function generateCode(?\DateTimeInterface $date = null): string
    {
        $date ??= now();

        do {
            $code = 'PIM-'.$date->format('ymd').'-'.strtoupper(Str::random(4));
        } while (static::where('code', $code)->exists());

        return $code;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function paymentMethodLabel(): string
    {
        return self::PAYMENT_METHODS[$this->payment_method] ?? $this->payment_method;
    }

    public function paymentStatusLabel(): string
    {
        return self::PAYMENT_STATUSES[$this->payment_status] ?? $this->payment_status;
    }

    public function nextStatuses(): array
    {
        return self::TRANSITIONS[$this->status] ?? [];
    }

    public function isPaid(): bool
    {
        return $this->payment_status === 'lunas';
    }

    public function itemCount(): int
    {
        return (int) $this->items->sum('quantity');
    }

    public function totalCost(): int
    {
        return (int) $this->items->sum(fn ($i) => ($i->cost_price ?? 0) * $i->quantity);
    }

    public function totalProfit(): int
    {
        return max(0, $this->total - $this->totalCost());
    }

    public function whatsappUrl(): string
    {
        $digits = preg_replace('/\D/', '', $this->phone);

        if (str_starts_with($digits, '0')) {
            $digits = '62'.substr($digits, 1);
        }

        return 'https://wa.me/'.$digits;
    }

    public function cancel(): void
    {
        DB::transaction(function () {
            $order = static::with('items')->lockForUpdate()->find($this->id);

            if (! $order || in_array($order->status, ['selesai', 'dibatalkan'], true)) {
                return;
            }

            foreach ($order->items as $item) {
                if ($item->product_id) {
                    Product::whereKey($item->product_id)->increment('stock', $item->quantity);
                }
            }

            $order->update(['status' => 'dibatalkan']);
        });

        $this->refresh();
    }

    public function moveTo(string $status): void
    {
        if ($status === 'dibatalkan') {
            $this->cancel();

            return;
        }

        $this->update(['status' => $status]);
    }
}
