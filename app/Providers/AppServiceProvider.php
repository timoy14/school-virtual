<?php

namespace App\Providers;

use App\Services\Hierarchy;
use App\Services\LiveKit\RoomControl;
use App\Services\LiveKit\SdkRoomControl;
use App\Services\LiveKit\SdkWebhookVerifier;
use App\Services\LiveKit\TokenFactory;
use App\Services\LiveKit\WebhookVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Memoizes visibility lookups for the duration of one request.
        $this->app->scoped(Hierarchy::class);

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

        // Scoped bindings only reset between real requests; flush the memo whenever a new route is matched (controllers keep their injected instance).
        Event::listen(RouteMatched::class, fn () => $this->app->make(Hierarchy::class)->flush());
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
