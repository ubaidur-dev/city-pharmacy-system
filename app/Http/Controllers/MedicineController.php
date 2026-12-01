<?php

namespace App\Http\Controllers;

use App\Models\Medicine;
use App\Support\SmartSearch;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\StoreSetting;
use App\Models\AdminSecurity;
use App\Models\AdminSetting;
use App\Models\ThemeSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;

class MedicineController
{
    public function __construct()
    {
        $adminSetting = AdminSecurity::first();
        if (!$adminSetting) {
            $adminSetting = AdminSecurity::create([
                'email' => 'ubaid@citypharmacy.com',
                'password' => Hash::make('password123')
            ]);
        }
        View::share('adminSetting', $adminSetting);
        View::share('profileSetting', AdminSetting::first());

        $globalTheme = ThemeSetting::first();
        if (!$globalTheme) {
            $globalTheme = ThemeSetting::create([
                'primary_color' => 'navy',
                'interface_mode' => 'light'
            ]);
        }
        if ($globalTheme->primary_color === 'emerald') {
            $globalTheme->update(['primary_color' => 'navy']);
        }
        View::share('globalTheme', $globalTheme);
    }

    public function profileView(Request $request)
    {
        $admin = AdminSetting::first() ?? new AdminSetting(['name' => $request->user()->name, 'email' => $request->user()->email]);
        return view('profile', compact('admin'));
    }

    public function updateProfile(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'designation' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:500',
            'bio' => 'nullable|string|max:1000',
        ]);

        $admin = AdminSetting::first() ?? new AdminSetting();
        $admin->fill($data + ['email' => $request->user()->email])->save();
        $request->user()->update(['name' => $data['name']]);

        return redirect()->back()->with('success', 'Profile updated successfully');
    }

    public function updatePhoto(Request $request)
    {
        $request->validate(['profile_image' => 'required|image|max:2048']);

        $admin = AdminSetting::first()
            ?? new AdminSetting(['name' => $request->user()->name, 'email' => $request->user()->email]);
        $old = $admin->profile_image;
        $admin->profile_image = $request->file('profile_image')->store('profiles', 'public');
        $admin->save();
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return redirect()->back()->with('success', 'Profile photo updated successfully');
    }

    public function deletePhoto()
    {
        $admin = AdminSetting::first();
        if ($admin?->profile_image) {
            Storage::disk('public')->delete($admin->profile_image);
            $admin->update(['profile_image' => null]);
        }

        return redirect()->back()->with('success', 'Profile photo removed successfully');
    }

    public function updatePassword(Request $request)
    {
        return $this->updateSecurityPassword($request);
    }

    public function securityView()
    {
        return view('security');
    }

    public function updateEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|email|max:255|unique:users,email,' . $request->user()->id,
        ]);

        $request->user()->update(['email' => $request->email]);
        AuditLog::record('user.email', "{$request->user()->name} changed their sign-in email");

        return redirect()->back()->with('success', 'Email address updated successfully');
    }

    public function updateSecurityPassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required',
            'new_password' => 'required|min:6|confirmed',
        ]);

        if (!Hash::check($request->current_password, $request->user()->password)) {
            return redirect()->back()->withErrors(['current_password' => 'Your current password does not match our records!']);
        }

        $request->user()->update(['password' => $request->new_password]);

        return redirect()->back()->with('success', 'Password changed successfully');
    }

    public function themeView()
    {
        $theme = ThemeSetting::first();
        return view('theme', compact('theme'));
    }

    public function updateTheme(Request $request)
    {
        $request->validate([
            'primary_color'  => 'required|string|max:50',
            'interface_mode' => 'required|string|max:50',
        ]);

        $theme = ThemeSetting::first();

        if (!$theme) {
            $theme = new ThemeSetting();
        }

        $theme->primary_color = $request->primary_color;
        $theme->interface_mode = $request->interface_mode;
        $theme->save();

        return redirect()->back()->with('success', 'Appearance settings saved successfully');
    }

    public function indexView(Request $request)
    {
        if ($request->filled('search')) {
            $matches = SmartSearch::rank(Medicine::all(), (string) $request->search, fn ($m) => [
                $m->name, $m->generic_name, $m->category, $m->company, $m->barcode, $m->price, $m->stock, $m->expiry_date,
            ]);
            $medicines = SmartSearch::paginate($matches, 15);
        } else {
            $medicines = Medicine::query()->paginate(15)->appends($request->all());
        }

        $distinct = fn (string $column) => Medicine::whereNotNull($column)->where($column, '!=', '')
            ->distinct()->orderBy($column)->pluck($column);

        $suggestions = [
            'name' => Medicine::orderBy('name')->get(['id', 'name', 'category', 'company', 'stock'])
                ->map(fn ($m) => ['id' => $m->id, 'label' => $m->name, 'category' => $m->category, 'company' => $m->company, 'stock' => $m->stock]),
            'category' => $distinct('category'),
            'company' => $distinct('company'),
            'generic_name' => $distinct('generic_name'),
        ];

        return view('medicines', compact('medicines', 'suggestions'));
    }

    public function storeView(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'barcode' => 'nullable|string|max:64|unique:medicines,barcode',
            'generic_name' => 'nullable|string|max:255',
            'is_controlled' => 'sometimes|boolean',
            'category' => 'required|string|max:255',
            'company' => 'required|string|max:255',
            'price' => 'required|numeric',
            'stock' => 'required|integer',
            'expiry_date' => 'required|date',
        ]);

        $validated['is_controlled'] = $request->boolean('is_controlled');

        DB::transaction(function () use ($validated) {
            $medicine = Medicine::create($validated);
            $medicine->batches()->create([
                'batch_no' => 'OPENING',
                'expiry_date' => $validated['expiry_date'],
                'quantity' => max(0, (int) $validated['stock']),
            ]);
        });

        return redirect('/medicines')->with('success', 'Medicine added successfully');
    }

    public function updateView(Request $request, $id)
    {
        $medicine = Medicine::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'barcode' => 'nullable|string|max:64|unique:medicines,barcode,' . $medicine->id,
            'generic_name' => 'nullable|string|max:255',
            'is_controlled' => 'sometimes|boolean',
            'category' => 'required|string|max:255',
            'company' => 'required|string|max:255',
            'price' => 'required|numeric',
            'stock' => 'required|integer',
            'expiry_date' => 'required|date',
        ]);

        $validated['is_controlled'] = $request->boolean('is_controlled');

        DB::transaction(function () use ($medicine, $validated) {
            $diff = (int) $validated['stock'] - $medicine->stock;
            if ((float) $validated['price'] !== (float) $medicine->price) {
                AuditLog::record('medicine.price', "{$medicine->name}: price {$medicine->price} -> {$validated['price']}");
            }
            if ($diff !== 0) {
                AuditLog::record('stock.adjusted', "{$medicine->name}: stock adjusted by {$diff} from the edit form");
            }
            $details = collect($validated)->except(['stock', 'expiry_date'])->all();
            $medicine->update($details);

            if ($diff > 0) {
                $medicine->addBatch('ADJ-' . now()->format('ymd-His'), $validated['expiry_date'], $diff);
            } elseif ($diff < 0) {
                $medicine->deductFefo(-$diff, false);
            } elseif ($medicine->batches()->where('quantity', '>', 0)->count() === 1) {
                $medicine->batches()->where('quantity', '>', 0)->update(['expiry_date' => $validated['expiry_date']]);
                $medicine->syncFromBatches();
            }
        });

        return redirect('/medicines')->with('success', 'Medicine updated successfully');
    }

    public function destroyView($id)
    {
        $medicine = Medicine::findOrFail($id);
        AuditLog::record('medicine.deleted', "Deleted {$medicine->name} (stock {$medicine->stock})", ['id' => $medicine->id]);
        $medicine->delete();

        return redirect('/medicines')->with('success', 'Medicine deleted successfully');
    }

    public function suppliersView()
    {
        $suppliers = Medicine::select('company')->distinct()->get();
        return view('suppliers', compact('suppliers'));
    }

    public function stockAlertsView()
    {
        $settings = StoreSetting::current();

        $emptyStockMedicines = Medicine::where('stock', 0)->get();
        $lowStockMedicines = Medicine::where('stock', '>', 0)->where('stock', '<', $settings->low_stock_threshold)->get();
        $expiringMedicines = Medicine::where('stock', '>', 0)
            ->where('expiry_date', '<=', now()->addDays($settings->expiry_warning_days))->get();

        return view('stock-alerts', compact('emptyStockMedicines', 'lowStockMedicines', 'expiringMedicines'));
    }

    public function salesBillingView()
    {
        $medicines = Medicine::all();
        $orders = Order::with(['returns', 'user:id,name'])->orderBy('created_at', 'desc')->get()
            ->each(fn ($o) => $o->setAttribute('cashier_name', $o->user?->name)->makeHidden('user'));
        
        return view('sales-billing', compact('medicines', 'orders'));
    }

    public function generateBillView(Request $request)
    {
        $validated = $request->validate([
            'patient_name'     => 'required|string|max:255',
            'phone'            => 'nullable|string|max:20',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'paid_amount'      => 'nullable|numeric|min:0',
            'channel'          => 'nullable|string',
            'payment_method'   => 'required|string',
            'redeem_points'    => 'nullable|integer|min:0',
            'rx_prescriber'    => 'nullable|string|max:255',
            'rx_number'        => 'nullable|string|max:100',
            'cart_items'       => 'required|array|min:1',
            'cart_items.*.id'    => 'nullable|numeric',
            'cart_items.*.name'  => 'required|string|max:255',
            'cart_items.*.price' => 'required|numeric|min:0',
            'cart_items.*.qty'   => 'required|integer|min:1',
        ], ['payment_method.required' => 'Please select a payment method.']);

        $settings = StoreSetting::current();

        try {
            $order = DB::transaction(function () use ($request, $validated, $settings) {
                $subtotal = 0;
                $items = [];

                foreach ($validated['cart_items'] as $i => $item) {
                    $price = (float) $item['price'];
                    $batches = [];
                    $medicine = null;

                    if (isset($item['id']) && is_numeric($item['id'])) {
                        $medicine = Medicine::lockForUpdate()->find($item['id']);
                        if (!$medicine) {
                            throw new \RuntimeException('Item #' . ($i + 1) . ' (' . $item['name'] . ') not found in inventory.');
                        }
                        if ($medicine->sellableStock() < $item['qty']) {
                            throw new \RuntimeException("Insufficient sellable stock for {$medicine->name}. Available (not expired): {$medicine->sellableStock()}, requested: {$item['qty']}.");
                        }
                        $price = (float) $medicine->price;
                        $batches = $medicine->deductFefo((int) $item['qty']);
                    }

                    if (!empty($medicine) && $medicine->is_controlled && (empty($validated['rx_prescriber']) || empty($validated['rx_number']))) {
                        throw new \RuntimeException("{$medicine->name} is a controlled drug: enter the prescriber and prescription number.");
                    }

                    $subtotal += $price * $item['qty'];
                    $items[] = array_merge($item, ['price' => $price, 'batches' => $batches]);
                }

                $discount = round($subtotal * ((float) ($validated['discount_percent'] ?? 0)) / 100, 2);
                $tax = round(($subtotal - $discount) * $settings->tax_rate / 100, 2);
                $total = round($subtotal - $discount + $tax, 2);

                $channel = $validated['channel'] ?? 'customer';
                $key = $channel === 'customer' ? Customer::keyFor($validated['phone'] ?? null) : null;
                $customer = $key ? Customer::firstOrCreate(['phone_key' => $key], ['name' => $validated['patient_name'], 'phone' => $validated['phone']]) : null;
                if ($customer) {
                    $customer = Customer::lockForUpdate()->find($customer->id);
                }

                $loyaltyOn = $settings->loyalty_earn_per > 0 && $customer;
                $redeemed = 0;
                if ($loyaltyOn && $settings->loyalty_point_value > 0) {
                    $redeemed = min((int) ($validated['redeem_points'] ?? 0), $customer->points, (int) floor($total / $settings->loyalty_point_value));
                    $total = round($total - $redeemed * $settings->loyalty_point_value, 2);
                }
                $earned = $loyaltyOn ? (int) floor($total / $settings->loyalty_earn_per) : 0;
                if ($customer && ($earned || $redeemed)) {
                    $customer->update(['points' => $customer->points - $redeemed + $earned]);
                }

                return Order::create([
                    'user_id'        => $request->user()->id,
                    'customer_id'    => $customer?->id,
                    'rx_prescriber'  => $validated['rx_prescriber'] ?? null,
                    'rx_number'      => $validated['rx_number'] ?? null,
                    'points_earned'   => $earned,
                    'points_redeemed' => $redeemed,
                    'invoice_number' => 'PENDING',
                    'patient_name'   => $validated['patient_name'],
                    'phone'          => $validated['phone'] ?? '',
                    'channel'        => $validated['channel'] ?? 'customer',
                    'total_items'    => array_sum(array_column($items, 'qty')),
                    'subtotal'       => $subtotal,
                    'discount'       => $discount,
                    'tax'            => $tax,
                    'total_amount'   => $total,
                    'paid_amount'    => $validated['paid_amount'] ?? $total,
                    'payment_method' => $validated['payment_method'],
                    'cart_items'     => $items,
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => [$e->getMessage()]], 422);
        }

        $order->update(['invoice_number' => 'INV-' . now()->format('Y') . '-' . str_pad($order->id, 5, '0', STR_PAD_LEFT)]);
        AuditLog::record('sale.created', "{$order->invoice_number} for {$order->total_amount}", ['order_id' => $order->id, 'items' => $order->total_items]);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Sale completed successfully',
                'order'   => $order
            ], 200);
        }

        return back()->with('success', 'Sale completed successfully');
    }

    public function destroyOrder($id)
    {
        $order = Order::find($id);

        if (!$order) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invoice not found'
            ], 404);
        }

        $order->delete();

        return response()->json([
            'success' => true,
            'message' => 'History record deleted successfully!'
        ], 200);
    }

    public function index(Request $request)
    {
        $query = Medicine::query();

        if ($request->has('category')) {
            $query->where('category', $request->category);
        }

        $medicines = $query->get();

        return response()->json([
            'status' => 'success',
            'data' => $medicines
        ], 200);
    }

    public function getByCompany($company)
    {
        $medicines = Medicine::where('company', $company)->get();

        if ($medicines->isEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'No medicines found for this company'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $medicines
        ], 200);
    }

    public function show($id)
    {
        $medicine = Medicine::find($id);

        if (!$medicine) {
            return response()->json([
                'status' => 'error',
                'message' => 'Medicine not found'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $medicine
        ], 200);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'category' => 'required|string|max:255',
            'company' => 'required|string|max:255',
            'price' => 'required|numeric',
            'stock' => 'required|integer',
            'expiry_date' => 'required|date',
        ]);

        $medicine = Medicine::create($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Medicine added successfully',
            'data' => $medicine
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $medicine = Medicine::find($id);

        if (!$medicine) {
            return response()->json([
                'status' => 'error',
                'message' => 'Medicine not found'
            ], 404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'category' => 'sometimes|required|string|max:255',
            'company' => 'sometimes|required|string|max:255',
            'price' => 'sometimes|required|numeric',
            'stock' => 'sometimes|required|integer',
            'expiry_date' => 'sometimes|required|date',
        ]);

        $medicine->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Medicine updated successfully',
            'data' => $medicine
        ], 200);
    }

    public function destroy($id)
    {
        $medicine = Medicine::find($id);

        if (!$medicine) {
            return response()->json([
                'status' => 'error',
                'message' => 'Medicine not found'
            ], 404);
        }

        $medicine->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Medicine deleted successfully'
        ], 200);
    }
}
