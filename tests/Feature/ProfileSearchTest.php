<?php

namespace Tests\Feature;

use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileSearchTest extends TestCase
{
    use RefreshDatabase;

    public function test_reindex_only_when_username_or_display_name_change(): void
    {
        $id = Profile::factory()->create(['username' => 'demo_creator', 'display_name' => 'Demo Creator'])->id;

        $profile = Profile::find($id);   // fresh instance: not "recently created"
        $profile->update(['likes' => 121000, 'revision' => 11]);   // what every refresh does
        $this->assertFalse($profile->searchIndexShouldBeUpdated());

        $profile->update(['display_name' => 'Demo C.']);
        $this->assertTrue($profile->searchIndexShouldBeUpdated());

        $profile = Profile::find($id);
        $profile->update(['username' => 'demo_creator_2']);
        $this->assertTrue($profile->searchIndexShouldBeUpdated());

        $this->assertTrue(Profile::factory()->create()->searchIndexShouldBeUpdated());   // new profile
    }

    public function test_search_finds_profiles_by_username_and_display_name(): void
    {
        Profile::factory()->create(['username' => 'demo_creator', 'display_name' => 'Demo Creator']);
        Profile::factory()->create(['username' => 'jules_art', 'display_name' => 'Jules']);

        $this->assertSame(['demo_creator'], Profile::search('demo_creator')->get()->pluck('username')->all());
        $this->assertSame(['jules_art'], Profile::search('Jules')->get()->pluck('username')->all());
        $this->assertCount(0, Profile::search('nobody-here')->get());
    }

    public function test_search_command_prints_matches_and_marks_unknown_likes(): void
    {
        Profile::factory()->create(['username' => 'demo_creator', 'display_name' => 'Demo Creator']);   // likes NULL

        $this->artisan('profiles:search', ['q' => 'demo_creator'])
            ->expectsOutputToContain('demo_creator')
            ->expectsOutputToContain('n/a')
            ->assertSuccessful();

        $this->artisan('profiles:search', ['q' => 'zzz'])
            ->expectsOutputToContain('No profiles found.')
            ->assertSuccessful();
    }
}
