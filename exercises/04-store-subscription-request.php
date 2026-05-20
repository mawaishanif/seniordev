<?php

namespace App\Http\Requests;

use App\Models\Subscription;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $user = Auth::user();

        return [
            'plan' => [
                'required',
                'string',
                Rule::in(['basic', 'pro', 'enterprise']),
                function ($attribute, $value, $fail) use ($user) {
                    if ($value === 'enterprise' && !$user->organization?->verified) {
                        $fail('Enterprise plans require a verified organization.');
                    }
                },
            ],
            'billing_cycle' => 'required|string|in:monthly,annual',
            'payment_method_id' => [
                'required',
                'string',
                function ($attribute, $value, $fail) use ($user) {
                    $exists = DB::table('payment_methods')
                        ->where('user_id', $user->id)
                        ->where('stripe_id', $value)
                        ->exists();
                    if (!$exists) {
                        $fail('Payment method not found for this user.');
                    }
                    Log::info('Payment method validated', [
                        'user_id'           => $user->id,
                        'payment_method_id' => $value,
                    ]);
                },
            ],
            'coupon_code' => [
                'nullable',
                'string',
                Rule::exists('coupons', 'code')->where(function ($q) {
                    $q->where('active', true)->where('expires_at', '>', now());
                }),
            ],
            'trial_days' => 'nullable|integer|min:0|max:90',
            'starts_at'  => 'nullable|date|after_or_equal:today',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $user = Auth::user();

            if (Subscription::where('user_id', $user->id)->where('status', 'active')->exists()) {
                $validator->errors()->add(
                    'plan',
                    'User already has an active subscription.'
                );
            }

            if ($this->input('plan') === 'enterprise' && $this->input('billing_cycle') === 'monthly') {
                $validator->errors()->add(
                    'billing_cycle',
                    'Enterprise plans must be billed annually.'
                );
            }

            $trialDays = (int) $this->input('trial_days', 14);
            $startsAt = $this->input('starts_at')
                ? Carbon::parse($this->input('starts_at'))
                : now()->addDays($trialDays);

            $this->merge([
                'trial_days' => $trialDays,
                'starts_at'  => $startsAt->toDateTimeString(),
                'ends_at'    => $startsAt->copy()->addMonth()->toDateTimeString(),
            ]);
        });
    }

    public function messages(): array
    {
        return [
            'payment_method_id.required' => 'You need a payment method. Add one at /billing/payment-methods.',
            'plan.in' => 'Plan must be one of: basic, pro, enterprise. Internal SKU IDs (sku_b, sku_p, sku_e) are not accepted here.',
        ];
    }
}
