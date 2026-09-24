<?php
declare(strict_types=1);
namespace App\Providers;
use App\Support\CurrentTenant;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CurrentTenant::class);
    }

    public function boot(): void {}
}
