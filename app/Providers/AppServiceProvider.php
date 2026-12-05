<?php

namespace App\Providers;

use App\Http\Middleware\AuthenticateSubmissionApiKey;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\Request;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Blaze\Blaze;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureSearchMacros();
        $this->configureBlaze();
        $this->configureRateLimiting();
    }

    /**
     * The submissions API allows 60 requests a minute per project key.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('submissions-api', function (Request $request): Limit {
            $project = $request->attributes->get(AuthenticateSubmissionApiKey::PROJECT_ATTRIBUTE);

            return Limit::perMinute(60)->by($project instanceof Project ? 'project:'.$project->getKey() : 'ip:'.$request->ip());
        });
    }

    /**
     * Blaze compiles the anonymous Blade components in resources/views/components into PHP functions (Flux's own
     * components opt in themselves). The Livewire single-file components (⚡) in the same directories aren't Blade
     * components, so they stay out. Memoization and folding are off.
     */
    protected function configureBlaze(): void
    {
        $components = resource_path('views/components');
        $optimizer = Blaze::optimize()->in($components);

        $livewireComponents = [
            ...glob($components.'/⚡*.blade.php') ?: [],
            ...glob($components.'/*/⚡*.blade.php') ?: [],
        ];

        foreach ($livewireComponents as $livewireComponent) {
            $optimizer->in($livewireComponent, compile: false);
        }
    }

    /**
     * whereContains() and orWhereContains() match a column containing the user's search text literally: the LIKE
     * wildcards % and _ and the escape character \ in the text are escaped, with an explicit ESCAPE clause so MySQL
     * and SQLite treat them the same. Use them instead of whereLike() for search input.
     *
     * The column goes through the builder like any where() column; the pattern and the escape character are bound to
     * the two placeholders of the "? escape ?" expression.
     */
    protected function configureSearchMacros(): void
    {
        Builder::macro('whereContains', function (string $column, string $search, string $boolean = 'and'): Builder {
            return $this
                ->where($column, 'like', new Expression('? escape ?'), $boolean)
                ->addBinding(['%'.addcslashes($search, '\\%_').'%', '\\'], 'where');
        });

        Builder::macro('orWhereContains', function (string $column, string $search): Builder {
            return $this->whereContains($column, $search, 'or');
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        Model::shouldBeStrict(! $this->app->isProduction());

        Markdown::withSecuredEncoding();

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
