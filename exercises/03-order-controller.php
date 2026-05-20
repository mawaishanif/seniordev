<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Stripe\Exception\CardException;
use Stripe\StripeClient;

class OrderController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items'                    => 'required|array|min:1',
            'items.*.product_id'       => 'required|integer|exists:products,id',
            'items.*.quantity'         => 'required|integer|min:1',
            'payment_method'           => 'required|string',
            'shipping_address'         => 'required|array',
            'shipping_address.street'  => 'required|string',
            'shipping_address.city'    => 'required|string',
            'shipping_address.zip'     => 'required|string',
            'shipping_address.country' => 'required|string|size:2',
            'coupon_code'              => 'nullable|string',
        ]);

        $user = $request->user();
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }
        if ($user->status !== 'active') {
            return response()->json(['error' => 'Account not active'], 403);
        }

        $subtotal = 0;
        $orderItems = [];
        foreach ($validated['items'] as $item) {
            $product = Product::find($item['product_id']);
            if ($product->stock < $item['quantity']) {
                return response()->json([
                    'error'     => "Not enough stock for {$product->name}",
                    'available' => $product->stock,
                ], 422);
            }
            $subtotal += $product->price * $item['quantity'];
            $orderItems[] = [
                'product_id'   => $product->id,
                'product_name' => $product->name,
                'unit_price'   => $product->price,
                'quantity'     => $item['quantity'],
                'line_total'   => $product->price * $item['quantity'],
            ];
        }

        $discount = 0;
        if (!empty($validated['coupon_code'])) {
            $coupon = DB::table('coupons')->where('code', $validated['coupon_code'])->first();
            if (!$coupon) {
                return response()->json(['error' => 'Invalid coupon'], 422);
            }
            if ($coupon->expires_at && $coupon->expires_at < now()) {
                return response()->json(['error' => 'Coupon expired'], 422);
            }
            $discount = $coupon->type === 'percentage'
                ? $subtotal * ($coupon->value / 100)
                : $coupon->value;
        }

        $shipping = $validated['shipping_address']['country'] === 'US' ? 5.99 : 15.99;
        $tax = ($subtotal - $discount) * 0.08;
        $total = $subtotal - $discount + $shipping + $tax;

        DB::beginTransaction();
        try {
            $order = new Order();
            $order->user_id          = $user->id;
            $order->subtotal         = $subtotal;
            $order->discount         = $discount;
            $order->shipping         = $shipping;
            $order->tax              = $tax;
            $order->total            = $total;
            $order->status           = 'pending';
            $order->shipping_address = json_encode($validated['shipping_address']);
            $order->save();

            foreach ($orderItems as $item) {
                $order->items()->create($item);
                Product::where('id', $item['product_id'])->decrement('stock', $item['quantity']);
            }

            $stripe = new StripeClient(env('STRIPE_KEY'));
            $charge = $stripe->charges->create([
                'amount'      => (int) ($total * 100),
                'currency'    => 'usd',
                'source'      => $validated['payment_method'],
                'description' => "Order #{$order->id}",
            ]);

            $order->stripe_charge_id = $charge->id;
            $order->status = 'paid';
            $order->save();

            DB::commit();
        } catch (CardException $e) {
            DB::rollBack();
            Log::error('Payment failed', ['user' => $user->id, 'error' => $e->getMessage()]);
            return response()->json(['error' => 'Payment failed: ' . $e->getMessage()], 402);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Order creation failed', ['user' => $user->id, 'error' => $e->getMessage()]);
            return response()->json(['error' => 'Could not create order'], 500);
        }

        Mail::raw(
            "Hi {$user->name}, your order #{$order->id} has been confirmed. Total: \${$total}",
            function ($msg) use ($user, $order) {
                $msg->to($user->email)->subject("Order confirmation #{$order->id}");
            }
        );

        Http::post('https://hooks.slack.com/services/T00000/B00000/XXXXXXXX', [
            'text' => "New order #{$order->id} from {$user->email}: \${$total}",
        ]);

        Http::post('https://analytics.example.com/events', [
            'event'       => 'order.created',
            'user_id'     => $user->id,
            'order_id'    => $order->id,
            'total'       => $total,
            'items_count' => count($orderItems),
        ]);

        return response()->json([
            'id'         => $order->id,
            'status'     => $order->status,
            'total'      => $total,
            'subtotal'   => $subtotal,
            'discount'   => $discount,
            'shipping'   => $shipping,
            'tax'        => $tax,
            'items'      => $orderItems,
            'created_at' => $order->created_at->toIso8601String(),
        ], 201);
    }
}
