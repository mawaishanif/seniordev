<?php

namespace App\Repositories;

use App\Models\Subscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Stripe\StripeClient;

class UserRepository
{
    public function find(int $id): ?User
    {
        return User::find($id);
    }

    public function findByEmail(string $email): ?User
    {
        return User::where('email', strtolower(trim($email)))->first();
    }

    public function save(User $user): User
    {
        $user->save();
        return $user;
    }

    public function delete(User $user): void
    {
        $user->delete();
    }

    public function getActiveCustomers(): Collection
    {
        return User::query()
            ->whereNotNull('email_verified_at')
            ->where('plan', '!=', 'free')
            ->where('last_login_at', '>=', now()->subDays(90))
            ->where('fraud_flag', false)
            ->where('status', 'active')
            ->get();
    }

    public function createWithWelcome(array $data): User
    {
        $user = new User();
        $user->name = $data['name'];
        $user->email = strtolower(trim($data['email']));
        $user->password = Hash::make($data['password']);
        $user->plan = 'free';
        $user->save();

        Mail::raw("Welcome {$user->name}, your account is ready.", function ($msg) use ($user) {
            $msg->to($user->email)->subject('Welcome to RobustApp');
        });

        Log::info('User created via repository', ['id' => $user->id, 'email' => $user->email]);

        return $user;
    }

    public function getEligibleForUpgrade(): Collection
    {
        return User::query()
            ->where('plan', 'free')
            ->where('created_at', '<=', now()->subDays(30))
            ->whereHas('usage', function ($q) {
                $q->whereRaw('used_quota / total_quota >= 0.8');
            })
            ->where(function ($q) {
                $q->whereNull('upgrade_prompted_at')
                  ->orWhere('upgrade_prompted_at', '<', now()->subDays(7));
            })
            ->get();
    }

    public function markChurned(User $user, string $reason): void
    {
        DB::transaction(function () use ($user, $reason) {
            $user->status = 'churned';
            $user->churned_at = now();
            $user->churn_reason = $reason;
            $user->save();

            $user->subscriptions()->where('status', 'active')->get()->each(function (Subscription $sub) {
                $sub->status = 'cancelled';
                $sub->cancelled_at = now();
                $sub->save();
            });

            Mail::raw("We're sorry to see you go, {$user->name}.", function ($msg) use ($user) {
                $msg->to($user->email)->subject('Your account has been closed');
            });
        });
    }

    public function processSubscriptionRenewal(User $user): bool
    {
        $stripe = new StripeClient(env('STRIPE_KEY'));

        try {
            $charge = $stripe->charges->create([
                'amount' => $user->subscription->amount * 100,
                'currency' => 'usd',
                'customer' => $user->stripe_customer_id,
                'description' => "Renewal for {$user->email}",
            ]);

            $user->subscription->renewed_at = now();
            $user->subscription->next_billing_at = now()->addMonth();
            $user->subscription->save();

            return $charge->status === 'succeeded';
        } catch (\Exception $e) {
            Log::error('Renewal failed', ['user' => $user->id, 'error' => $e->getMessage()]);
            $user->status = 'past_due';
            $user->save();
            return false;
        }
    }

    public function searchByName(string $query, int $limit = 20): Collection
    {
        return User::where('name', 'LIKE', "%{$query}%")
            ->orderBy('name')
            ->limit($limit)
            ->get();
    }
}
