<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Support\SmartSearch;
use Carbon\Carbon;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $query = Customer::query()
            ->withCount('orders')->withSum('orders', 'total_amount')->withSum('returns', 'refund_amount')
            
            ->orderByRaw('(select coalesce(sum(total_amount), 0) from orders where orders.customer_id = customers.id)
                - (select coalesce(sum(refund_amount), 0) from order_returns join orders on orders.id = order_returns.order_id where orders.customer_id = customers.id) desc');

        $customers = $q === ''
            ? $query->paginate(20)->withQueryString()
            : SmartSearch::paginate(SmartSearch::rank($query->get(), $q, fn ($c) => [
                $c->name, $c->phone, $c->email, $c->allergies, $c->notes, $c->orders_count,
                number_format(($c->orders_sum_total_amount ?? 0) - ($c->returns_sum_refund_amount ?? 0), 2, '.', ''),
            ]), 20);

        return view('customers', ['customers' => $customers, 'q' => $q, 'refills' => $this->refillsDue()]);
    }

    public function show(Customer $customer)
    {
        $orders = $customer->orders()->with('returns')->latest()->get();

        return view('customer-show', [
            'customer' => $customer,
            'orders' => $orders,
            'spent' => (float) $orders->sum(fn ($o) => $o->netTotal()),
            'usual' => $this->purchaseHistory($orders)->map(fn ($dates, $name) => ['name' => $name, 'times' => $dates->count(), 'last' => $dates->max()])->sortByDesc('times')->take(8),
        ]);
    }

    public function update(Request $request, Customer $customer)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:255',
            'date_of_birth' => 'nullable|date|before:tomorrow',
            'allergies' => 'nullable|string|max:1000',
            'notes' => 'nullable|string|max:2000',
        ]);
        $key = Customer::keyFor($data['phone'] ?? null);
        if ($key && Customer::where('phone_key', $key)->where('id', '!=', $customer->id)->exists()) {
            return back()->withErrors(['phone' => 'Another customer already has this phone number.'])->withInput();
        }
        $customer->update($data + ['phone_key' => $key]);

        return back()->with('success', 'Customer saved successfully');
    }

    
    private function purchaseHistory($orders)
    {
        $history = [];
        foreach ($orders as $order) {
            foreach ($order->netLines() as $line) {
                $history[$line['name']][] = $order->created_at->toDateString();
            }
        }

        return collect($history)->map(fn ($d) => collect($d)->unique()->sort()->values());
    }

    
    private function refillsDue()
    {
        $due = collect();
        Customer::whereHas('orders')->with('orders.returns')->get()->each(function ($customer) use (&$due) {
            $this->purchaseHistory($customer->orders)->each(function ($dates, $name) use ($customer, &$due) {
                if ($dates->count() < 2) {
                    return;
                }
                $gaps = [];
                for ($i = 1; $i < $dates->count(); $i++) {
                    $gaps[] = Carbon::parse($dates[$i - 1])->diffInDays(Carbon::parse($dates[$i]));
                }
                $avg = max(1, (int) round(array_sum($gaps) / count($gaps)));
                $next = Carbon::parse($dates->last())->addDays($avg);
                if ($next->lte(today()->addDays(3))) {
                    $due->push(['customer' => $customer, 'medicine' => $name, 'every' => $avg, 'due' => $next, 'late' => (int) today()->diffInDays($next, false)]);
                }
            });
        });

        return $due->sortBy('due')->values()->take(30);
    }
}
