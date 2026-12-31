<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderReturn extends Model
{
    protected $fillable = ['order_id', 'user_id', 'reason', 'refund_amount', 'items'];

    protected $casts = ['items' => 'array', 'refund_amount' => 'float'];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function taxPart(): float
    {
        if (! $this->order || $this->order->total_amount <= 0) {
            return 0;
        }

        return round($this->order->tax * ($this->refund_amount / $this->order->total_amount), 2);
    }

    public function discountPart(): float
    {
        if (! $this->order || $this->order->total_amount <= 0) {
            return 0;
        }

        return round($this->order->discount * ($this->refund_amount / $this->order->total_amount), 2);
    }
}
