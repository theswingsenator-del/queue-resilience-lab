<?php

namespace App\Upstream;

/**
 * A validated profile ready to be stored. Produced only by ProfileResponseParser, so by the time
 * one exists the likes and revision are known-good.
 */
final readonly class ParsedProfile
{
    /**
     * @param  array<string, mixed>  $data  the whitelisted profile fields we keep
     */
    public function __construct(
        public int $likes,
        public int $revision,
        public ?string $displayName,
        public ?string $username,
        public array $data,
    ) {
    }
}
