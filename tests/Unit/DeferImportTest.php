<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

class DeferImportTest extends TestCase
{
    /**
     * The Swoole extension on the server defines its own global defer(), which kills the PHP process (a 502) outside a
     * coroutine. It isn't installed locally or in CI, so only the import can be checked here.
     */
    public function test_defer_is_always_imported_from_laravel(): void
    {
        $root = dirname(__DIR__, 2);
        $files = Finder::create()->files()->name('*.php')->in([$root.'/app', $root.'/routes', $root.'/resources/views']);
        $offenders = [];

        foreach ($files as $file) {
            $callsDefer = preg_match('/(?<![\w>:$\\\\])(?<!function )\\\\?defer\((?!\))/', $file->getContents()) === 1;

            if ($callsDefer && ! str_contains($file->getContents(), 'use function Illuminate\Support\defer;')) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, 'Add "use function Illuminate\Support\defer;" to these files.');
    }
}
