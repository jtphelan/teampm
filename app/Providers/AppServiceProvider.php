<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Mail\Markdown;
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
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureSearchMacros();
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
