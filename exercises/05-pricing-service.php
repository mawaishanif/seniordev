<?php

namespace App\Services;

use App\Models\Cart;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PricingService
{
    public function calculate(Request $request): JsonResponse
    {
        $user = Auth::user();
        $cartId = $request->input('cart_id');

        Log::info('Pricing calculation started', [
            'user_id'    => $user?->id,
            'cart_id'    => $cartId,
            'request_id' => $request->header('X-Request-Id'),
        ]);

        $cacheKey = "pricing.user.{$user->id}.cart.{$cartId}";

        return Cache::remember($cacheKey, 300, function () use ($user, $cartId, $request) {
            $cart = Cart::with('items.product')->find($cartId);

            $featureFlags = Http::get('https://flags.example.com/api/v1/flags', [
                'user_id' => $user->id,
                'context' => 'pricing',
            ])->json();

            $discountMultiplier = 1.0;
            if ($featureFlags['summer_sale'] ?? false) {
                $discountMultiplier = 0.85;
            }

            $subtotal = 0;
            foreach ($cart->items as $item) {
                $line = $item->product->price * $item->quantity;
                $subtotal += $line * $discountMultiplier;
            }

            $tierDiscount = 0;
            if ($user->tier === 'gold') {
                $tierDiscount = 0.10;
            } elseif ($user->tier === 'platinum') {
                $tierDiscount = 0.15;
            }
            $subtotal *= (1 - $tierDiscount);

            $tax = $subtotal * $this->getTaxRate($request->ip());
            $total = $subtotal + $tax;

            Log::info('Pricing calculated', [
                'user_id'  => $user->id,
                'subtotal' => $subtotal,
                'tax'      => $tax,
                'total'    => $total,
            ]);

            return response()->json([
                'subtotal'      => round($subtotal, 2),
                'tier_discount' => $tierDiscount,
                'tax'           => round($tax, 2),
                'total'         => round($total, 2),
                'currency'      => 'USD',
                'calculated_at' => Carbon::now()->toIso8601String(),
            ]);
        });
    }

    private function getTaxRate(string $ip): float
    {
        $geo = Cache::remember("geo.{$ip}", 3600, function () use ($ip) {
            return Http::get("https://ipapi.example.com/{$ip}")->json();
        });

        return DB::table('tax_rates')
            ->where('country', $geo['country_code'] ?? 'US')
            ->where('state', $geo['region_code'] ?? null)
            ->value('rate') ?? 0.08;
    }
}
