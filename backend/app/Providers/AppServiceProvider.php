<?php

namespace App\Providers;

use App\Contracts\GradingProvider;
use App\Services\HttpGradingProvider;
use App\Services\LocalGradingProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(GradingProvider::class, function ($app): GradingProvider {
            return match (config('grading.provider')) {
                'local' => $app->make(LocalGradingProvider::class),
                'http' => $app->make(HttpGradingProvider::class),
                default => throw new LogicException('The configured grading provider is not supported.'),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->assertProductionConfiguration();

        if (
            config('grading.provider') === 'http'
            && (
                ! is_string(config('grading.external.base_url'))
                || trim((string) config('grading.external.base_url')) === ''
                || ! is_string(config('grading.external.bearer_token'))
                || trim((string) config('grading.external.bearer_token')) === ''
            )
        ) {
            throw new LogicException('The external grading provider requires a URL and bearer token.');
        }

        if (
            config('grading.fault_injection.enabled')
            && ! app()->environment(['local', 'testing'])
        ) {
            throw new LogicException('Grading fault injection is restricted to local and testing environments.');
        }

        if (
            config('reporting.fault_injection.enabled')
            && ! app()->environment(['local', 'testing'])
        ) {
            throw new LogicException('Reporting fault injection is restricted to local and testing environments.');
        }

        RateLimiter::for('login', function (Request $request): Limit {
            $email = mb_strtolower(trim((string) $request->input('email')));

            return Limit::perMinute(5)
                ->by(hash('sha256', $email.'|'.$request->ip()));
        });

        RateLimiter::for('reporting', function (Request $request): Limit {
            return Limit::perMinute(30)
                ->by('reporting:'.($request->user()?->getAuthIdentifier() ?? $request->ip()));
        });
    }

    private function assertProductionConfiguration(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        $checks = [
            [! config('app.debug'), 'APP_DEBUG must be false in production.'],
            [config('grading.provider') !== 'local', 'The local grading provider is not permitted in production.'],
            [! config('grading.fault_injection.enabled'), 'Grading fault injection is not permitted in production.'],
            [! config('reporting.fault_injection.enabled'), 'Reporting fault injection is not permitted in production.'],
            [config('session.secure') === true, 'Secure session cookies are required in production.'],
            [str_starts_with((string) config('app.url'), 'https://'), 'APP_URL must use HTTPS in production.'],
            [filter_var(env('REPORTING_DB_TRUST_SERVER_CERTIFICATE', false), FILTER_VALIDATE_BOOL) === false, 'SQL Server certificate trust bypass is not permitted in production.'],
            [in_array((string) env('LOG_STACK', ''), ['stderr', 'errorlog'], true), 'Production logs must be sent to stderr or errorlog.'],
        ];

        foreach ($checks as [$valid, $message]) {
            if (! $valid) {
                throw new LogicException($message);
            }
        }

        $localEndpoint = implode(' ', [
            (string) config('grading.external.base_url'),
            (string) config('queue.connections.grading_sqs.endpoint'),
            (string) env('GRADING_SQS_URL_PREFIX', ''),
        ]);

        if (preg_match('/(?:localhost|127\.0\.0\.1|::1|elasticmq|localstack)/i', $localEndpoint)) {
            throw new LogicException('Local emulator endpoints are not permitted in production.');
        }

        if (env('AWS_ACCESS_KEY_ID') === 'test' || env('GRADING_SQS_ACCESS_KEY') === 'test') {
            throw new LogicException('Fake AWS credentials are not permitted in production.');
        }
    }
}
