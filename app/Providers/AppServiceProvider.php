<?php

namespace App\Providers;

use App\Services\LiveKit\RoomControl;
use App\Services\LiveKit\SdkRoomControl;
use App\Services\LiveKit\SdkWebhookVerifier;
use App\Services\LiveKit\TokenFactory;
use App\Services\LiveKit\WebhookVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(TokenFactory::class, fn () => new TokenFactory(
            (string) config('livekit.api_key'),
            (string) config('livekit.api_secret'),
        ));

        $this->app->bind(RoomControl::class, fn () => new SdkRoomControl(
            (string) config('livekit.url'),
            (string) config('livekit.api_key'),
            (string) config('livekit.api_secret'),
        ));

        $this->app->bind(WebhookVerifier::class, fn () => new SdkWebhookVerifier(
            (string) config('livekit.api_key'),
            (string) config('livekit.api_secret'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
