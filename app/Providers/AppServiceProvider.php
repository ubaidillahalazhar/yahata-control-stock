<?php

namespace App\Providers;

use App\Services\ToolingCalculatorService;
use Carbon\Carbon;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ToolingCalculatorService::class);
    }

    public function boot(): void
    {
        Carbon::setLocale((string) config('app.locale', 'id'));

        // Di belakang proxy hosting (Render dsb.): baca IP asli pengunjung & skema https
        // dari X-Forwarded-*. Wajib benar, karena filter WiFi kantor memakai IP ini.
        $proxies = trim((string) config('office.trusted_proxies'));

        if ($proxies !== '') {
            TrustProxies::at($proxies === '*' ? '*' : array_map('trim', explode(',', $proxies)));
        }

        // APP_URL https (hosting) → semua link/redirect/asset ikut https.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }
    }
}
