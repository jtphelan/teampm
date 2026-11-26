<?php

namespace App\Console\Commands;

use App\Actions\Time\StopTimer;
use App\Models\Timer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('time:stop-stale-timers')]
#[Description('Stop timers that have run for more than twelve hours, recording twelve hours each')]
class StopStaleTimers extends Command
{
    /**
     * Stop every timer that started more than twelve hours ago. StopTimer caps the recorded entry at twelve hours, and
     * the cutoff keeps a timer the user restarted in the meantime running.
     */
    public function handle(StopTimer $stopTimer): int
    {
        $cutoff = now()->subMinutes(StopTimer::MAX_MINUTES);
        $stopped = 0;

        Timer::query()
            ->where('started_at', '<', $cutoff)
            ->with('user')
            ->lazyById()
            ->each(function (Timer $timer) use ($stopTimer, $cutoff, &$stopped): void {
                if ($stopTimer->handle($timer->user, startedBefore: $cutoff) !== null) {
                    $stopped++;
                }
            });

        $this->components->info(trans_choice('{0} No stale timers.|{1} Stopped :count stale timer.|[2,*] Stopped :count stale timers.', $stopped));

        return self::SUCCESS;
    }
}
