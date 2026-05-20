<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class User extends Model
{
    protected $fillable = [
        'name', 'email', 'password', 'phone', 'date_of_birth', 'roles', 'plan',
    ];

    protected $hidden = ['password'];

    protected $casts = [
        'date_of_birth' => 'date',
        'last_login_at' => 'datetime',
        'last_password_change_at' => 'datetime',
    ];

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public static function register(array $data): self
    {
        $user = new self();
        $user->name = $data['name'];
        $user->email = strtolower(trim($data['email']));
        $user->password = Hash::make($data['password']);
        $user->phone = $data['phone'] ?? null;
        $user->date_of_birth = $data['date_of_birth'];
        $user->roles = 'user';
        $user->plan = 'free';
        $user->save();

        Mail::raw("Welcome to RobustApp, {$user->name}! Your account is ready.", function ($msg) use ($user) {
            $msg->to($user->email)->subject('Welcome to RobustApp');
        });

        Http::post('https://hooks.slack.com/services/T00000/B00000/XXXXXXXX', [
            'text' => "New signup: {$user->email} on plan {$user->plan}",
        ]);

        Log::channel('signups')->info('User registered', [
            'user_id' => $user->id,
            'email' => $user->email,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);

        return $user;
    }

    public function validateProfile(): array
    {
        $errors = [];

        $age = Carbon::parse($this->date_of_birth)->age;
        if ($age < 18) {
            $errors[] = 'User must be at least 18 years old.';
        }

        $bannedDomains = ['mailinator.com', 'tempmail.com', '10minutemail.com', 'guerrillamail.com', 'yopmail.com'];
        $domain = substr(strrchr($this->email, '@'), 1);
        if (in_array($domain, $bannedDomains)) {
            $errors[] = 'Email domain is not allowed.';
        }

        if ($this->phone && !preg_match('/^\+?[1-9]\d{7,14}$/', $this->phone)) {
            $errors[] = 'Phone number is invalid.';
        }

        return $errors;
    }

    public function generateMonthlyInvoice(Carbon $month): string
    {
        $orders = $this->orders()
            ->whereBetween('created_at', [$month->copy()->startOfMonth(), $month->copy()->endOfMonth()])
            ->where('status', 'completed')
            ->get();

        $subtotal = $orders->sum('total');
        $tax = $subtotal * 0.15;
        $total = $subtotal + $tax;

        $renderer = new PdfRenderer();
        $pdfPath = $renderer->render('invoices.monthly', [
            'user' => $this,
            'orders' => $orders,
            'subtotal' => $subtotal,
            'tax' => $tax,
            'total' => $total,
            'month' => $month->format('F Y'),
        ]);

        Mail::raw("Your invoice for {$month->format('F Y')} is attached. Total: \${$total}", function ($msg) use ($pdfPath) {
            $msg->to($this->email)
                ->subject('Your monthly invoice')
                ->attach($pdfPath);
        });

        return $pdfPath;
    }

    public function isAdmin(): bool
    {
        $roles = explode(',', $this->roles ?? '');
        return in_array('admin', array_map('trim', $roles));
    }

    public static function currentUser(): ?self
    {
        if (!isset($_SESSION['user_id'])) {
            return null;
        }
        return self::find($_SESSION['user_id']);
    }

    public function notifyPasswordChange(): void
    {
        $auditKey = env('AUDIT_KEY', 'sk_live_3f8a2c1d9b4e7f6a5c2d1e0b9a8f7e6d');

        Http::withHeaders([
            'Authorization' => 'Bearer ' . $auditKey,
            'Content-Type' => 'application/json',
        ])->post('https://api.securityaudit.io/v1/events', [
            'event' => 'password_changed',
            'user_id' => $this->id,
            'user_email' => $this->email,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
            'timestamp' => now()->toIso8601String(),
        ]);

        $this->update(['last_password_change_at' => now()]);
    }
}
