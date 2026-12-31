<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'customer_id',
        'rx_prescriber',
        'rx_number',
        'points_earned',
        'points_redeemed',
        'invoice_number',
        'patient_name',
        'phone',
        'channel',
        'total_items',
        'subtotal',
        'discount',
        'tax',
        'total_amount',
        'paid_amount',
        'payment_method',
        'cart_items'
    ];

    protected $appends = ['returned_map'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function returns()
    {
        return $this->hasMany(OrderReturn::class);
    }

    public function getReturnedMapAttribute(): array
    {
        $map = [];
        foreach ($this->returns as $return) {
            foreach ($return->items as $line) {
                $map[$line['index']] = ($map[$line['index']] ?? 0) + $line['qty'];
            }
        }

        return $map;
    }

    public function netLines(): array
    {
        $returned = $this->returned_map;
        $lines = [];
        foreach ($this->cart_items ?? [] as $i => $line) {
            $qty = $line['qty'] - ($returned[$i] ?? 0);
            if ($qty > 0) {
                $lines[] = array_merge($line, ['qty' => $qty]);
            }
        }

        return $lines;
    }

    public function refundedTotal(): float
    {
        return (float) $this->returns->sum('refund_amount');
    }

    public function netTotal(): float
    {
        return round($this->total_amount - $this->refundedTotal(), 2);
    }

    protected $casts = [
        'cart_items' => 'array',
    ];
}