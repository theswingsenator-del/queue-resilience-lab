<?php

namespace App\Upstream;

use JsonException;

/**
 * Pure (no IO): turns an upstream HTTP status + raw body into a validated ParsedProfile, or throws
 * InvalidUpstreamResponse with a reason code. Validating BEFORE we touch stored data is what stops
 * a format change or a garbage body from erasing a good profile.
 *
 * Rules (each is also a line in the README "Decisions" list):
 *  - likes may be at the top level (old format) or in profile.likes (new format).
 *  - both present and different  -> ambiguous_format (we do not guess); both equal -> accepted.
 *  - likes must be a JSON integer >= 0. Reject missing, null, negative, float, bool and strings
 *    (even numeric ones): a type change upstream is a signal to alert on, not to silently coerce.
 *  - revision is required at the top level and must be a positive integer.
 *  - decode with JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING so a huge number never becomes a float;
 *    such a value then fails the integer check rather than being half-read.
 *  - a 2xx body that is not a JSON object is invalid.
 */
class ProfileResponseParser
{
    /** Profile fields worth keeping as "full profile information". */
    private const KEEP = ['username', 'name', 'about', 'avatar_url', 'header_url', 'posts_count', 'photos_count', 'videos_count', 'subscribe_price', 'is_verified', 'location', 'joined_at'];

    public function parse(int $status, string $body): ParsedProfile
    {
        if ($status < 200 || $status >= 300) {
            // Defensive: the caller classifies non-2xx itself and should not reach here with data.
            throw new InvalidUpstreamResponse('non_success_status', "status {$status}");
        }

        try {
            $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new InvalidUpstreamResponse('invalid_json', 'body is not valid JSON');
        }

        if (! is_array($json) || ($json !== [] && array_is_list($json))) {
            // A JSON list ([...]) is an array in PHP but not an object: reject it as not_object
            // rather than letting it fall through to a confusing likes_missing. An empty array ([])
            // is how an empty JSON object decodes, so it is allowed through here.
            throw new InvalidUpstreamResponse('not_object', 'top-level JSON is not an object');
        }

        $profile = (isset($json['profile']) && is_array($json['profile'])) ? $json['profile'] : [];

        $likes = $this->resolveLikes($json, $profile);
        $revision = $this->resolveRevision($json);

        // Prefer the nested profile object (new format); fall back to the top level (old format).
        $fields = $profile !== [] ? $profile : $json;
        $data = [];
        foreach (self::KEEP as $key) {
            if (array_key_exists($key, $fields)) {
                $data[$key] = $fields[$key];
            }
        }
        $data['likes'] = $likes;
        $data['revision'] = $revision;

        return new ParsedProfile(
            likes: $likes,
            revision: $revision,
            // Accept only a string name, trimmed to the display_name column width (255) so an
            // over-long name can never throw a "Data too long" error inside the write transaction.
            displayName: isset($fields['name']) && is_string($fields['name']) ? mb_substr($fields['name'], 0, 255) : null,
            username: isset($fields['username']) && is_string($fields['username']) ? $fields['username'] : null,
            data: $data,
        );
    }

    /**
     * @param  array<string, mixed>  $json
     * @param  array<string, mixed>  $profile
     */
    private function resolveLikes(array $json, array $profile): int
    {
        $top = array_key_exists('likes', $json);
        $nested = array_key_exists('likes', $profile);

        if ($top && $nested) {
            if ($json['likes'] !== $profile['likes']) {
                throw new InvalidUpstreamResponse('ambiguous_format', 'likes differs between top level and profile');
            }
            $value = $json['likes'];
        } elseif ($top) {
            $value = $json['likes'];
        } elseif ($nested) {
            $value = $profile['likes'];
        } else {
            throw new InvalidUpstreamResponse('likes_missing', 'likes is absent');
        }

        return $this->validateLikes($value);
    }

    private function validateLikes(mixed $value): int
    {
        // bool is an int in PHP's eyes, so check it first.
        if (is_bool($value)) {
            throw new InvalidUpstreamResponse('likes_not_integer', 'likes is a boolean');
        }
        if ($value === null) {
            throw new InvalidUpstreamResponse('likes_not_integer', 'likes is null');
        }
        if (is_float($value)) {
            throw new InvalidUpstreamResponse('likes_not_integer', 'likes is a float');
        }
        if (is_string($value)) {
            // Includes huge integers decoded as strings via JSON_BIGINT_AS_STRING, and numeric strings.
            throw new InvalidUpstreamResponse('likes_not_integer', 'likes is a string');
        }
        if (! is_int($value)) {
            throw new InvalidUpstreamResponse('likes_not_integer', 'likes has type '.gettype($value));
        }
        if ($value < 0) {
            throw new InvalidUpstreamResponse('likes_negative', 'likes is negative');
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $json
     */
    private function resolveRevision(array $json): int
    {
        if (! array_key_exists('revision', $json)) {
            throw new InvalidUpstreamResponse('revision_missing', 'revision is absent');
        }
        $value = $json['revision'];
        if (is_bool($value) || ! is_int($value) || $value < 1) {
            throw new InvalidUpstreamResponse('revision_invalid', 'revision must be a positive integer');
        }

        return $value;
    }
}
