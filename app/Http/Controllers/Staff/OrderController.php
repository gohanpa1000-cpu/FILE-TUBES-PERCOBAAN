<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $isRestrictedStaff = $user->isStaffMember();

        $status = $request->query('status');
        $payment = $request->query('bayar');
        $keyword = trim((string) $request->query('q', ''));

        // STRICT SECURITY: Staf dikunci mutlak pada transaksi miliknya HARI INI.
        // Parameter URL seperti ?dari=..., ?sampai=..., ?staff_id=... diabaikan total.
        $baseQuery = Order::query()
            ->when($isRestrictedStaff, function ($q) use ($user) {
                $q->where('staff_id', $user->id)
                    ->whereDate('created_at', now()->toDateString());
            });

        $orders = (clone $baseQuery)
            ->with(['staff'])
            ->withCount('items')
            ->when(array_key_exists((string) $status, Order::STATUSES), fn ($q) => $q->where('status', $status))
            ->when(array_key_exists((string) $payment, Order::PAYMENT_STATUSES), fn ($q) => $q->where('payment_status', $payment))
            ->when($keyword !== '', function ($q) use ($keyword) {
                $q->where(fn ($w) => $w->where('code', 'like', "%{$keyword}%")->orWhere('customer_name', 'like', "%{$keyword}%"));
            })
            ->latest()
            ->paginate(12)
            ->withQueryString();

        $counts = (clone $baseQuery)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $unpaid = (clone $baseQuery)
            ->where('payment_status', 'belum_bayar')
            ->where('status', '!=', 'dibatalkan')
            ->count();

        $myTodaySales = (int) (clone $baseQuery)
            ->where('status', '!=', 'dibatalkan')
            ->sum('total');

        $myTodayCompletedSales = (int) (clone $baseQuery)
            ->where('status', 'selesai')
            ->sum('total');

        return view('staff.orders.index', compact(
            'orders',
            'status',
            'payment',
            'keyword',
            'counts',
            'unpaid',
            'isRestrictedStaff',
            'myTodaySales',
            'myTodayCompletedSales'
        ));
    }

    public function create()
    {
        $products = Product::with('category')
            ->active()
            ->where('stock', '>', 0)
            ->orderBy('name')
            ->get();

        return view('staff.orders.create', compact('products'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'customer_name' => ['required', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:500'],
            'payment_method' => ['required', 'in:tunai,transfer'],
            'payment_status' => ['required', 'in:belum_bayar,lunas'],
            'status' => ['required', 'in:pending,diproses,selesai'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array'],
            'items.*' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ], [
            'customer_name.required' => 'Nama pelanggan / pemesan wajib diisi.',
        ]);

        $selected = collect($data['items'])
            ->map(fn ($qty) => (int) $qty)
            ->filter(fn ($qty) => $qty > 0);

        if ($selected->isEmpty()) {
            return back()
                ->withInput()
                ->withErrors(['items' => 'Pilih minimal 1 menu dengan jumlah lebih dari 0.']);
        }

        $staff = $request->user();

        $order = DB::transaction(function () use ($selected, $data, $staff) {
            $products = Product::whereIn('id', $selected->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $total = 0;

            foreach ($selected as $productId => $qty) {
                $product = $products[$productId] ?? null;

                if (! $product || ! $product->is_active || $product->stock < $qty) {
                    $available = $product?->stock ?? 0;
                    $name = $product?->name ?? 'Produk';

                    throw ValidationException::withMessages([
                        'items' => "Stok {$name} tidak mencukupi (tersisa {$available} porsi).",
                    ]);
                }

                $total += $product->price * $qty;
            }

            $order = Order::create([
                'code' => Order::generateCode(),
                'user_id' => null,
                'staff_id' => $staff->id,
                'customer_name' => $data['customer_name'],
                'phone' => $data['phone'] ?: '080000000000',
                'address' => $data['address'] ?: 'Transaksi Langsung di Outlet PIM (Petukangan Utara)',
                'status' => $data['status'],
                'payment_method' => $data['payment_method'],
                'payment_status' => $data['payment_status'],
                'total' => $total,
                'pickup_date' => now()->toDateString(),
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($selected as $productId => $qty) {
                $product = $products[$productId];

                $order->items()->create([
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'price' => $product->price,
                    'cost_price' => $product->cost_price ?? 0,
                    'quantity' => $qty,
                    'subtotal' => $product->price * $qty,
                ]);

                $product->decrement('stock', $qty);
            }

            return $order;
        });

        return redirect()
            ->route('staff.orders.index')
            ->with('success', "Transaksi {$order->code} berhasil dicatat.");
    }

    public function show(Request $request, Order $order)
    {
        $this->authorizeStaffScope($request->user(), $order);

        $order->load(['items', 'user', 'staff']);

        return view('staff.orders.show', compact('order'));
    }

    public function updateStatus(Request $request, Order $order)
    {
        $this->authorizeStaffScope($request->user(), $order);

        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', array_keys(Order::STATUSES))],
        ]);

        if (! in_array($data['status'], $order->nextStatuses(), true)) {
            return back()->with('error', 'Perubahan status tidak diizinkan dari "'.$order->statusLabel().'".');
        }

        if (! $order->staff_id) {
            $order->update(['staff_id' => $request->user()->id]);
        }

        $order->moveTo($data['status']);

        return back()->with('success', 'Status pesanan diubah menjadi '.Order::STATUSES[$data['status']].'.');
    }

    public function updatePayment(Request $request, Order $order)
    {
        $this->authorizeStaffScope($request->user(), $order);

        $data = $request->validate([
            'payment_status' => ['required', 'in:belum_bayar,lunas'],
        ]);

        if ($order->status === 'dibatalkan') {
            return back()->with('error', 'Pesanan yang dibatalkan tidak bisa diubah status pembayarannya.');
        }

        if (! $order->staff_id) {
            $order->update(['staff_id' => $request->user()->id]);
        }

        $order->update($data);

        return back()->with('success', 'Status pembayaran: '.$order->paymentStatusLabel().'.');
    }

    public function exportPdf(Request $request)
    {
        $user = $request->user();
        $today = now();

        // Paksa override seluruh parameter URL — staf tidak bisa melebarkan jangkauan tanggal maupun user
        $orders = Order::with('items')
            ->where('staff_id', $user->id)
            ->whereDate('created_at', $today->toDateString())
            ->orderBy('created_at')
            ->get();

        $activeOrders = $orders->where('status', '!=', 'dibatalkan');
        $completedOrders = $orders->where('status', 'selesai');

        $summary = [
            'total_sales' => (int) $activeOrders->sum('total'),
            'completed_sales' => (int) $completedOrders->sum('total'),
            'total_transactions' => $orders->count(),
            'completed_transactions' => $completedOrders->count(),
        ];

        return view('staff.orders.pdf', compact('user', 'today', 'orders', 'summary'));
    }

    private function authorizeStaffScope(User $user, Order $order): void
    {
        if ($user->isOwner()) {
            return;
        }

        $isOwnerOfOrder = (int) $order->staff_id === (int) $user->id;
        $isToday = $order->created_at && $order->created_at->isToday();

        abort_unless($isOwnerOfOrder && $isToday, 403, 'Akses ditolak. Staf hanya dapat mengakses transaksi miliknya pada hari ini.');
    }
}
