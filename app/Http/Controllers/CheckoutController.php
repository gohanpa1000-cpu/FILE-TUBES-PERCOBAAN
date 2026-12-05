<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use App\Support\Cart;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    public function index()
    {
        $lines = Cart::lines();

        if ($lines->isEmpty()) {
            return redirect()->route('cart.index')->with('error', 'Keranjang masih kosong. Pilih menu dulu.');
        }

        $total = Cart::total($lines);

        return view('checkout.index', compact('lines', 'total'));
    }

    public function store(Request $request)
    {
        $lines = Cart::lines();

        if ($lines->isEmpty()) {
            return redirect()->route('cart.index')->with('error', 'Keranjang masih kosong.');
        }

        $data = $request->validate([
            'phone' => ['required', 'regex:/^(\+62|62|0)8[0-9]{8,12}$/'],
            'address' => ['required', 'string', 'max:500'],
            'pickup_date' => ['required', 'date', 'after_or_equal:today'],
            'payment_method' => ['required', 'in:tunai,transfer'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'phone.regex' => 'Nomor telepon harus nomor Indonesia, contoh 081234567890.',
            'pickup_date.after_or_equal' => 'Tanggal ambil tidak boleh sebelum hari ini.',
        ]);

        $user = $request->user();

        $order = DB::transaction(function () use ($lines, $data, $user) {
            $products = Product::whereIn('id', $lines->pluck('product.id'))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $total = 0;

            foreach ($lines as $line) {
                $product = $products[$line->product->id] ?? null;

                if (! $product || ! $product->is_active || $product->stock < $line->quantity) {
                    $available = $product?->stock ?? 0;

                    throw ValidationException::withMessages([
                        'cart' => "Stok {$line->product->name} tidak cukup (tersisa {$available}). Ubah jumlah di keranjang.",
                    ]);
                }

                $total += $product->price * $line->quantity;
            }

            $order = Order::create([
                'code' => Order::generateCode(),
                'user_id' => $user->id,
                'staff_id' => null,
                'customer_name' => $user->name,
                'phone' => $data['phone'],
                'address' => $data['address'],
                'status' => 'pending',
                'payment_method' => $data['payment_method'],
                'payment_status' => 'belum_bayar',
                'total' => $total,
                'pickup_date' => $data['pickup_date'],
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($lines as $line) {
                $product = $products[$line->product->id];

                $order->items()->create([
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'price' => $product->price,
                    'cost_price' => $product->cost_price ?? 0,
                    'quantity' => $line->quantity,
                    'subtotal' => $product->price * $line->quantity,
                ]);

                $product->decrement('stock', $line->quantity);
            }

            return $order;
        });

        $user->update([
            'phone' => $user->phone ?: $data['phone'],
            'address' => $user->address ?: $data['address'],
        ]);

        Cart::clear();

        return redirect()->route('orders.show', $order)
            ->with('success', "Pesanan {$order->code} berhasil dibuat. Tim PIM akan segera memprosesnya.");
    }
}
