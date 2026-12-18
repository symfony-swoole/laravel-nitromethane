<?php

namespace App\Providers;

use App\Services\LeakyCounter;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LeakyCounter::class);
    }

    public function boot(): void
    {
        // the signed-in user is the X-User header: enough to see whether one request sees another's user
        Auth::viaRequest('header-user', static function (Request $request) {
            $id = $request->header('X-User');

            return $id === null ? null : new GenericUser(['id' => (int) $id, 'name' => 'user ' . $id]);
        });
    }
}
