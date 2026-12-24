<?php

namespace Tests\Feature;

use App\Refresh\AccountCooldown;
use Tests\TestCase;

/**
 * The late-success-clears-a-fresh-cooldown race: with 2 calls in flight, a request sent before the
 * limit can return 200 after another got 429. Clearing the cooldown then would wipe a fresh one and
 * restart the escalation, so a success only clears a cooldown it actually started after.
 */
class AccountCooldownRaceTest extends TestCase
{
    public function test_a_success_that_started_before_the_cooldown_does_not_clear_it(): void
    {
        $cooldown = new AccountCooldown(5, 60, 'racetest', 20);
        $accountId = 7777;

        $before = microtime(true) - 1.0;         // a request that started 1s before the 429 landed
        $cooldown->recordRateLimit($accountId);   // the 429 sets the cooldown "now"

        $this->assertNotNull($cooldown->secondsRemaining($accountId), 'the cooldown is set');

        // A late 200 whose request started before the cooldown must NOT clear it.
        $cooldown->clearIfStartedAfter($accountId, $before);
        $this->assertNotNull(
            $cooldown->secondsRemaining($accountId),
            'a pre-limit success must leave a fresh cooldown in place',
        );

        // A success that started after the cooldown was set does clear it.
        $cooldown->clearIfStartedAfter($accountId, microtime(true) + 0.5);
        $this->assertNull($cooldown->secondsRemaining($accountId), 'a later clean success clears the cooldown');
    }

    public function test_two_rate_limits_both_escalate_the_step(): void
    {
        $cooldown = new AccountCooldown(5, 60, 'racetest2', 20);

        $this->assertSame(5, $cooldown->recordRateLimit(8888));    // step 1 -> 5
        $this->assertSame(10, $cooldown->recordRateLimit(8888));   // step 2 -> 10 (atomic increment)
    }
}
