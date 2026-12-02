<?php

declare(strict_types=1);

namespace MyShowcase\Util;

/**
 * Reads myshowcase_collections.feature_flags JSON. Missing keys default to false.
 */
final class FeatureFlags
{
    public const RELEASES_ENABLED = 'releases_enabled';
    public const RELEASES_ALLOW_DRAFTS = 'releases_allow_drafts';
    public const RELEASES_ALLOW_ARCHIVED = 'releases_allow_archived';
    public const RELEASES_TRACK_DOWNLOADS = 'releases_track_downloads';
    public const RELEASES_REQUIRE_OUTPUT_SHA1 = 'releases_require_output_sha1';

    private const DEFAULT_FALSE = '{"releases_enabled":false}';

    /** @param array<string, mixed>|string|null $raw */
    public static function decode(array|string|null $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if ($raw === null || $raw === '') {
            return [];
        }

        $decoded = json_decode((string)$raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    public static function encode(array $flags): string
    {
        return json_encode($flags, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed>|string|null $raw */
    public static function bool(array|string|null $raw, string $key): bool
    {
        $flags = self::decode($raw);

        return !empty($flags[$key]);
    }

    /** @param array<string, mixed> $collectionRow */
    public static function forCollection(array $collectionRow): self
    {
        return new self(self::decode($collectionRow['feature_flags'] ?? null));
    }

    public function __construct(private readonly array $flags)
    {
    }

    public function releasesEnabled(): bool
    {
        return !empty($this->flags[self::RELEASES_ENABLED]);
    }

    public function releasesAllowDrafts(): bool
    {
        return !empty($this->flags[self::RELEASES_ALLOW_DRAFTS]);
    }

    public function releasesAllowArchived(): bool
    {
        return !empty($this->flags[self::RELEASES_ALLOW_ARCHIVED]);
    }

    public function releasesTrackDownloads(): bool
    {
        return !empty($this->flags[self::RELEASES_TRACK_DOWNLOADS]);
    }

    public function releasesRequireOutputSha1(): bool
    {
        return !empty($this->flags[self::RELEASES_REQUIRE_OUTPUT_SHA1]);
    }

    /** @return array<string, bool> */
    public function all(): array
    {
        return [
            self::RELEASES_ENABLED => $this->releasesEnabled(),
            self::RELEASES_ALLOW_DRAFTS => $this->releasesAllowDrafts(),
            self::RELEASES_ALLOW_ARCHIVED => $this->releasesAllowArchived(),
            self::RELEASES_TRACK_DOWNLOADS => $this->releasesTrackDownloads(),
            self::RELEASES_REQUIRE_OUTPUT_SHA1 => $this->releasesRequireOutputSha1(),
        ];
    }

    /** @return array<string, bool> */
    public static function defaultsForForm(): array
    {
        return [
            self::RELEASES_ENABLED => false,
            self::RELEASES_ALLOW_DRAFTS => false,
            self::RELEASES_ALLOW_ARCHIVED => false,
            self::RELEASES_TRACK_DOWNLOADS => false,
            self::RELEASES_REQUIRE_OUTPUT_SHA1 => false,
        ];
    }

    /** @param array<string, mixed> $post */
    public static function fromFormPost(array $post): string
    {
        return self::mergeFormPost($post, null);
    }

    /**
     * Builds storage JSON from ACP checkboxes, updating the five known keys and keeping any others already stored.
     *
     * @param array<string, mixed> $post
     */
    public static function mergeFormPost(array $post, array|string|null $existingRaw): string
    {
        $merged = self::decode($existingRaw);

        foreach (self::defaultsForForm() as $key => $default) {
            $merged[$key] = !empty($post['feature_flag_' . $key]);
        }

        return self::encode($merged);
    }

    /**
     * Merges a JSON import object into the five known flags (missing keys default to false).
     *
     * @param array<string, mixed> $fromFile
     * @return array<string, bool>
     */
    public static function importFlagsArray(array $fromFile): array
    {
        return self::normalizeKnownFlags($fromFile);
    }

    /** @param array<string, mixed> $flags */
    public static function encodeImport(array $flags): string
    {
        return self::encode(self::importFlagsArray($flags));
    }

    /**
     * @param array<string, mixed> $flags
     * @return array<string, bool>
     */
    public static function normalizeKnownFlags(array $flags): array
    {
        $normalized = self::defaultsForForm();

        foreach ($normalized as $key => $default) {
            if (array_key_exists($key, $flags)) {
                $normalized[$key] = !empty($flags[$key]);
            }
        }

        return $normalized;
    }
}