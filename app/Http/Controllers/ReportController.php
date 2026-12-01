<?php

namespace App\Http\Controllers;

use App\Models\Medicine;
use App\Models\MedicineBatch;
use App\Models\Order;
use App\Models\OrderReturn;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    private function range(Request $request): array
    {
        $to = $request->filled('to') ? Carbon::parse($request->to)->endOfDay() : now()->endOfDay();
        $from = $request->filled('from') ? Carbon::parse($request->from)->startOfDay() : $to->copy()->startOfDay();

        return [$from, $to];
    }

    public function index(Request $request)
    {
        [$from, $to] = $this->range($request);

        $orders = Order::whereBetween('created_at', [$from, $to])->get();
        $returns = OrderReturn::with('order')->whereBetween('created_at', [$from, $to])->get();
        $refunds = (float) $returns->sum('refund_amount');

        $costs = MedicineBatch::whereNotNull('cost_price')->get()
            ->mapWithKeys(fn ($b) => [$b->medicine_id . '|' . $b->batch_no . '|' . $b->expiry_date->toDateString() => (float) $b->cost_price]);

        $lineCost = function (array $line) use ($costs): ?float {
            $total = 0;
            foreach ($line['batches'] ?? [] as $b) {
                $c = $costs[($line['id'] ?? 0) . '|' . $b['batch_no'] . '|' . $b['expiry_date']] ?? null;
                if ($c === null) {
                    return null;
                }
                $total += $c * $b['qty'];
            }

            return empty($line['batches']) ? null : $total;
        };

        $products = [];
        $coveredRevenue = $cogs = 0;
        $earned = fn ($order) => $order && $order->subtotal > 0 ? ($order->total_amount - $order->tax) / $order->subtotal : 1;

        foreach ($orders as $order) {
            foreach ($order->cart_items ?? [] as $line) {
                $rev = $line['price'] * $line['qty'];
                $p = &$products[$line['name']];
                $p['qty'] = ($p['qty'] ?? 0) + $line['qty'];
                $p['revenue'] = ($p['revenue'] ?? 0) + $rev;
                unset($p);

                if (($cost = $lineCost($line)) !== null) {
                    $coveredRevenue += $rev * $earned($order);
                    $cogs += $cost;
                }
            }
        }

        foreach ($returns as $return) {
            foreach ($return->items as $item) {
                if (! $line = $return->order?->cart_items[$item['index']] ?? null) {
                    continue;
                }
                $rev = $line['price'] * $item['qty'];
                $p = &$products[$line['name']];
                $p['qty'] = ($p['qty'] ?? 0) - $item['qty'];
                $p['revenue'] = ($p['revenue'] ?? 0) - $rev;
                unset($p);

                if (($cost = $lineCost($line)) !== null) {
                    $coveredRevenue -= $rev * $earned($return->order);
                    $cogs -= ($item['restocked'] ?? true) ? $cost / $line['qty'] * $item['qty'] : 0;
                }
            }
        }
        $products = array_filter($products, fn ($p) => $p['qty'] != 0);

        $salesByDay = $orders->groupBy(fn ($o) => $o->created_at->format('Y-m-d'));
        $refundsByDay = $returns->groupBy(fn ($r) => $r->created_at->format('Y-m-d'));
        $daily = $salesByDay->keys()->merge($refundsByDay->keys())->unique()->sortDesc()->mapWithKeys(fn ($day) => [$day => [
            'count' => $salesByDay->get($day)?->count() ?? 0,
            'total' => ($salesByDay->get($day)?->sum('total_amount') ?? 0) - ($refundsByDay->get($day)?->sum('refund_amount') ?? 0),
        ]]);

        $payments = $orders->groupBy('payment_method')->map(fn ($g) => $g->sum('total_amount'));
        foreach ($returns as $return) {
            $method = $return->order?->payment_method ?? 'cash';
            $payments[$method] = ($payments[$method] ?? 0) - $return->refund_amount;
        }

        uasort($products, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);

        $expired = MedicineBatch::with('medicine')->where('quantity', '>', 0)->whereDate('expiry_date', '<', today())->get();

        return view('reports', [
            'from' => $from, 'to' => $to,
            'revenue' => (float) $orders->sum('total_amount'),
            'salesExTax' => (float) $orders->sum('total_amount') - (float) $orders->sum('tax') - ($refunds - $returns->sum(fn ($r) => $r->taxPart())),
            'invoices' => Order::with(['user', 'returns'])->whereBetween('created_at', [$from, $to])->latest()->paginate(25)->withQueryString(),
            'discounts' => (float) $orders->sum('discount') - $returns->sum(fn ($r) => $r->discountPart()),
            'tax' => (float) $orders->sum('tax') - $returns->sum(fn ($r) => $r->taxPart()),
            'refunds' => $refunds,
            'invoiceCount' => $orders->count(),
            'daily' => $daily,
            'payments' => $payments->sortDesc(),
            'products' => array_slice($products, 0, 10, true),
            'coveredRevenue' => $coveredRevenue,
            'cogs' => $cogs,
            'retailValue' => (float) Medicine::selectRaw('COALESCE(SUM(price * stock),0) v')->value('v'),
            'expiredUnits' => $expired->sum('quantity'),
            'expiredValue' => $expired->sum(fn ($b) => $b->quantity * ($b->cost_price ?? $b->medicine->price)),
        ]);
    }

    public function export(Request $request, string $type)
    {
        abort_unless(in_array($type, ['sales', 'inventory', 'expiry'], true), 404);
        [$from, $to] = $this->range($request);

        [$header, $rows] = match ($type) {
            'sales' => [
                ['Invoice', 'Date', 'Customer', 'Phone', 'Channel', 'Payment', 'Items', 'Subtotal', 'Discount', 'Tax', 'Total', 'Refunded', 'Net'],
                Order::with('returns')->whereBetween('created_at', [$from, $to])->orderBy('created_at')->get()->map(fn ($o) => [
                    $o->invoice_number, $o->created_at->format('Y-m-d H:i'), $o->patient_name, $o->phone, $o->channel,
                    $o->payment_method, $o->total_items, $o->subtotal, $o->discount, $o->tax, $o->total_amount,
                    $o->refundedTotal(), $o->netTotal(),
                ]),
            ],
            'inventory' => [
                ['Medicine', 'Barcode', 'Category', 'Company', 'Price', 'On hand', 'Earliest expiry', 'Retail value'],
                Medicine::orderBy('name')->get()->map(fn ($m) => [$m->name, $m->barcode, $m->category, $m->company, $m->price, $m->stock, $m->expiry_date, $m->price * $m->stock]),
            ],
            'expiry' => [
                ['Medicine', 'Batch', 'Expiry', 'Quantity', 'Status'],
                MedicineBatch::with('medicine')->where('quantity', '>', 0)->orderBy('expiry_date')->get()->map(fn ($b) => [
                    $b->medicine->name, $b->batch_no, $b->expiry_date->toDateString(), $b->quantity, $b->isExpired() ? 'EXPIRED' : 'ok',
                ]),
            ],
        };

        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); 
            fputcsv($out, $header);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $row));
            }
            fclose($out);
        }, "{$type}-" . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv']);
    }
}
