<?php

namespace App\Providers;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Part;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\Rental;
use App\Models\Reservation;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use App\Policies\RecordPolicy;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        ResetPassword::createUrlUsing(fn (User $user, string $token) => rtrim(config('app.frontend_url'), '/').'/reset-password?token='.urlencode($token).'&email='.urlencode($user->email));
        Gate::define('users.administer', fn (User $user) => $user->can('users.manage') || $user->can('users.manage_non_privileged'));
        Gate::define('work_orders.access', fn (User $user) => $user->can('work_orders.view') || $user->can('work_orders.view_assigned'));
        Gate::define('work_orders.change', fn (User $user) => $user->can('work_orders.manage') || $user->can('work_orders.manage_assigned'));
        Gate::before(fn (User $user, string $ability) => $user->is_active && $user->is_platform_admin ? true : null);
        foreach ([WorkOrder::class, Part::class, PurchaseOrder::class, Supplier::class, Invoice::class, Quotation::class, Branch::class, Customer::class, Vehicle::class, Reservation::class, Rental::class, Document::class] as $model) {
            Gate::policy($model, RecordPolicy::class);
        }
        RateLimiter::for('login', fn (Request $request) => [Limit::perMinute(5)->by(mb_strtolower(is_string($request->input('email')) ? $request->input('email') : '').'|'.$request->ip()), Limit::perMinute(30)->by($request->ip())]);
        RateLimiter::for('mail-test', fn (Request $request) => Limit::perMinute(3)->by($request->user()?->id ?? $request->ip()));
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?? $request->ip()));
    }
}
