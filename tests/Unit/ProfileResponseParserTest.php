<?php

namespace Tests\Unit;

use App\Upstream\InvalidUpstreamResponse;
use App\Upstream\ProfileResponseParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pure parser, so a plain unit test (no database). Covers every fixture plus the status/encoding
 * edge cases called out in the incident spec.
 */
class ProfileResponseParserTest extends TestCase
{
    private const FIXTURES = __DIR__.'/../Fixtures/upstream';

    private ProfileResponseParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new ProfileResponseParser;
    }

    private function body(string $file): string
    {
        return (string) file_get_contents(self::FIXTURES."/{$file}");
    }

    public function test_old_format_is_read_from_the_top_level(): void
    {
        $parsed = $this->parser->parse(200, $this->body('old_format_rev10.json'));

        $this->assertSame(120000, $parsed->likes);
        $this->assertSame(10, $parsed->revision);
        $this->assertSame('demo_creator', $parsed->username);
        $this->assertSame('Demo Creator', $parsed->displayName);
        $this->assertSame(120000, $parsed->data['likes']);
        $this->assertArrayHasKey('posts_count', $parsed->data);
    }

    public function test_new_format_is_read_from_the_profile_object(): void
    {
        $parsed = $this->parser->parse(200, $this->body('new_format_rev11.json'));

        $this->assertSame(121000, $parsed->likes);
        $this->assertSame(11, $parsed->revision);
        $this->assertSame('demo_creator', $parsed->username);
    }

    public function test_late_new_format_keeps_its_own_revision(): void
    {
        $parsed = $this->parser->parse(200, $this->body('new_format_rev10_late.json'));

        $this->assertSame(120000, $parsed->likes);
        $this->assertSame(10, $parsed->revision);   // staleness is the refresher's job, not the parser's
    }

    public function test_explicit_zero_is_valid(): void
    {
        $parsed = $this->parser->parse(200, $this->body('likes_zero.json'));

        $this->assertSame(0, $parsed->likes);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidFixtures(): array
    {
        return [
            'missing likes (old shape)' => ['missing_likes_old.json', 'likes_missing'],
            'missing likes (new shape)' => ['missing_likes_new.json', 'likes_missing'],
            'negative likes' => ['likes_negative.json', 'likes_negative'],
            'string likes' => ['likes_string.json', 'likes_not_integer'],
            'float likes' => ['likes_float.json', 'likes_not_integer'],
            'bool likes' => ['likes_bool.json', 'likes_not_integer'],
            'null likes' => ['likes_null.json', 'likes_not_integer'],
            'missing revision' => ['missing_revision.json', 'revision_missing'],
            'ambiguous (two likes)' => ['ambiguous_both.json', 'ambiguous_format'],
            'malformed body' => ['malformed.txt', 'invalid_json'],
            'html error page' => ['html_error_page.html', 'invalid_json'],
        ];
    }

    #[DataProvider('invalidFixtures')]
    public function test_invalid_fixtures_throw_with_their_reason(string $file, string $expectedReason): void
    {
        try {
            $this->parser->parse(200, $this->body($file));
            $this->fail("Expected {$file} to be rejected as {$expectedReason}");
        } catch (InvalidUpstreamResponse $e) {
            $this->assertSame($expectedReason, $e->reason, "wrong reason for {$file}");
        }
    }

    public function test_a_2xx_non_json_body_is_invalid(): void
    {
        $this->expectException(InvalidUpstreamResponse::class);
        $this->parser->parse(200, 'totally not json');
    }

    public function test_ambiguous_equal_values_are_accepted(): void
    {
        // Same likes at both the top level and inside profile: not ambiguous, accept it.
        $body = json_encode(['likes' => 120000, 'profile' => ['likes' => 120000, 'name' => 'A'], 'revision' => 12]);

        $parsed = $this->parser->parse(200, $body);

        $this->assertSame(120000, $parsed->likes);
        $this->assertSame(12, $parsed->revision);
    }

    public function test_huge_likes_decoded_as_a_string_is_rejected_not_coerced(): void
    {
        // JSON_BIGINT_AS_STRING turns this into a string; it must fail the integer check, not become a float.
        $body = '{"likes": 99999999999999999999, "revision": 3}';

        try {
            $this->parser->parse(200, $body);
            $this->fail('Expected a huge likes value to be rejected');
        } catch (InvalidUpstreamResponse $e) {
            $this->assertSame('likes_not_integer', $e->reason);
        }
    }

    public function test_an_over_long_name_is_trimmed_to_the_column_width(): void
    {
        $longName = str_repeat('x', 300);
        $body = json_encode(['likes' => 120000, 'revision' => 7, 'name' => $longName, 'username' => 'u']);

        $parsed = $this->parser->parse(200, $body);

        $this->assertNotNull($parsed->displayName);
        $this->assertSame(255, mb_strlen($parsed->displayName), 'name is trimmed to the display_name width');
    }

    public function test_a_non_string_name_is_ignored(): void
    {
        $body = json_encode(['likes' => 120000, 'revision' => 7, 'name' => ['nested' => 'x'], 'username' => 'u']);

        $parsed = $this->parser->parse(200, $body);

        $this->assertNull($parsed->displayName, 'a non-string name is not used as a display name');
    }

    public function test_a_top_level_json_list_is_rejected_as_not_object(): void
    {
        try {
            $this->parser->parse(200, '[{"likes": 1, "revision": 2}]');
            $this->fail('Expected a JSON list to be rejected');
        } catch (InvalidUpstreamResponse $e) {
            $this->assertSame('not_object', $e->reason, 'a top-level list is not_object, not likes_missing');
        }
    }
}
