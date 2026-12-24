<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * These tests run against the real MySQL "testing" database, because the guarantees they check
 * (unique index, NULL vs 0, unsigned, enum, encryption at rest) belong to the engine.
 */
class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_tests_run_on_the_mysql_testing_database(): void
    {
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame('testing', DB::connection()->getDatabaseName());
        $this->assertStringStartsWith('8.4', DB::selectOne('select version() v')->v);
        // The migrations really ran there.
        $this->assertSame(
            ['accounts', 'profiles', 'refresh_attempts'],
            collect(DB::select('show tables'))->map(fn ($r) => array_values((array) $r)[0])
                ->intersect(['accounts', 'profiles', 'refresh_attempts'])->sort()->values()->all(),
        );
    }

    public function test_account_token_is_encrypted_at_rest_and_hidden(): void
    {
        $account = Account::factory()->create(['api_token' => 'plain-secret-token-123']);

        $raw = DB::table('accounts')->where('id', $account->id)->value('api_token');
        $this->assertStringNotContainsString('plain-secret-token-123', $raw);
        $this->assertSame('plain-secret-token-123', $account->fresh()->api_token);   // decrypts through the cast

        $this->assertArrayNotHasKey('api_token', $account->fresh()->toArray());
        $this->assertStringNotContainsString('plain-secret-token-123', $account->fresh()->toJson());
    }

    public function test_account_slug_is_unique(): void
    {
        Account::factory()->create(['slug' => 'busy-agency']);

        $this->expectException(QueryException::class);
        Account::factory()->create(['slug' => 'busy-agency']);
    }

    public function test_likes_is_nullable_and_zero_is_a_real_value(): void
    {
        $never = Profile::factory()->create();                      // never refreshed
        $zero = Profile::factory()->create(['likes' => 0]);         // a real, explicit zero

        $this->assertNull($never->fresh()->likes);
        $this->assertSame(0, $zero->fresh()->likes);
        $this->assertSame(1, Profile::whereNull('likes')->count());
        $this->assertSame(1, Profile::where('likes', 0)->count());
        $this->assertNull(Profile::factory()->create()->fresh()->revision);
        $this->assertSame(0, Profile::factory()->create()->fresh()->consecutive_failures);
    }

    public function test_likes_and_revision_are_unsigned(): void
    {
        $profile = Profile::factory()->create();

        $this->expectException(QueryException::class);
        DB::table('profiles')->where('id', $profile->id)->update(['likes' => -1]);
    }

    public function test_one_profile_per_account_and_username(): void
    {
        $account = Account::factory()->create();
        $other = Account::factory()->create();

        $first = Profile::createOrFirst(['account_id' => $account->id, 'username' => 'demo_creator'], ['display_name' => 'Demo Creator']);
        $second = Profile::createOrFirst(['account_id' => $account->id, 'username' => 'demo_creator'], ['display_name' => 'Someone Else']);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Profile::where('account_id', $account->id)->count());
        $this->assertSame('Demo Creator', $second->display_name);   // the loser did not overwrite the winner

        // The same username under another account is a different profile.
        Profile::create(['account_id' => $other->id, 'username' => 'demo_creator']);
        $this->assertSame(2, Profile::where('username', 'demo_creator')->count());

        // And the database itself refuses a raw duplicate, whatever the application does.
        $this->expectException(QueryException::class);
        DB::table('profiles')->insert(['account_id' => $account->id, 'username' => 'demo_creator', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_attempt_outcome_and_handler_are_enums(): void
    {
        $profile = Profile::factory()->create();
        $attempt = RefreshAttempt::factory()->create(['profile_id' => $profile->id, 'outcome' => 'stale_revision', 'handler' => 'legacy']);

        $this->assertSame($profile->account_id, $attempt->account_id);
        $this->assertSame('stale_revision', $attempt->fresh()->outcome);

        $this->expectException(QueryException::class);
        DB::table('refresh_attempts')->where('id', $attempt->id)->update(['outcome' => 'completed']);   // not a real outcome
    }

    public function test_required_indexes_exist(): void
    {
        $indexes = fn (string $table) => collect(DB::select(
            'select index_name as index_name, non_unique as non_unique, group_concat(column_name order by seq_in_index) as cols
               from information_schema.statistics
              where table_schema = database() and table_name = ? group by index_name, non_unique',
            [$table],
        ))->mapWithKeys(fn ($r) => [$r->cols => (int) $r->non_unique]);

        $profiles = $indexes('profiles');
        $this->assertSame(0, $profiles['account_id,username']);   // UNIQUE
        $this->assertTrue($profiles->has('next_refresh_at'));
        $this->assertTrue($profiles->has('refresh_queued_at'));

        $attempts = $indexes('refresh_attempts');
        $this->assertTrue($attempts->has('account_id,started_at'));
        $this->assertTrue($attempts->has('profile_id,started_at'));
        $this->assertTrue($attempts->has('refresh_id'));

        $this->assertSame(0, $indexes('accounts')['slug']);       // UNIQUE
    }
}
