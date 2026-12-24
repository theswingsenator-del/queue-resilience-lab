<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Refresh\ProfileRefresher;
use App\Upstream\ParsedProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A response with no (string) name must not erase the stored display name: display_name is only
 * written when the parser actually found one.
 */
class RefresherDisplayNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_response_without_a_name_does_not_erase_the_display_name(): void
    {
        $profile = Profile::factory()->withValidData(120000, 10)->create([
            'display_name' => 'Demo Creator',
        ]);

        // A newer revision carrying NO name (displayName null).
        $parsed = new ParsedProfile(121000, 11, null, $profile->username, ['likes' => 121000, 'revision' => 11]);
        $outcome = (new ProfileRefresher)->apply($profile, $profile->account, $parsed, 'rid-dn', 'fixed', 200, now());

        $this->assertSame('success', $outcome);
        $fresh = $profile->fresh();
        $this->assertSame(121000, $fresh->likes, 'likes still move forward');
        $this->assertSame('Demo Creator', $fresh->display_name, 'a missing name must not erase the stored display name');
    }

    public function test_a_response_with_a_name_updates_the_display_name(): void
    {
        $profile = Profile::factory()->withValidData(120000, 10)->create(['display_name' => 'Old Name']);

        $parsed = new ParsedProfile(121000, 11, 'New Name', $profile->username, ['likes' => 121000, 'revision' => 11]);
        (new ProfileRefresher)->apply($profile, $profile->account, $parsed, 'rid-dn2', 'fixed', 200, now());

        $this->assertSame('New Name', $profile->fresh()->display_name);
    }
}
