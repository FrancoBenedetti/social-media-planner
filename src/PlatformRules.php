<?php
declare(strict_types=1);

namespace App;

/**
 * Centralized platform capability rules (character limits, media counts, video support).
 */
final class PlatformRules
{
    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            $path = dirname(__DIR__) . '/config/platforms.php';
            self::$cache = is_file($path) ? require $path : [];
        }
        return self::$cache;
    }

    public static function forPlatform(string $platform): array
    {
        $all = self::all();
        return $all[$platform] ?? [
            'label' => ucfirst($platform),
            'char_limit' => 2200,
            'max_images' => 10,
            'supports_video' => true,
        ];
    }

    /**
     * Validates a post's caption overrides and media against each selected channel's platform rules.
     *
     * @param array<int, array<string, mixed>> $channels Rows with 'id' and 'platform'
     * @param array<int|string, string> $customCaptions Map of channel_id => caption
     * @param array<int, array<string, mixed>> $mediaAssets Rows with 'media_type'
     * @return string[] Validation error messages
     */
    public static function validatePost(
        array $channels,
        string $baseCaption,
        array $customCaptions = [],
        array $mediaAssets = []
    ): array {
        $errors = [];
        $imageCount = 0;
        $videoCount = 0;

        foreach ($mediaAssets as $asset) {
            if (($asset['media_type'] ?? 'image') === 'video') {
                $videoCount++;
            } else {
                $imageCount++;
            }
        }

        foreach ($channels as $channel) {
            $cid = (int) ($channel['id'] ?? 0);
            $platform = (string) ($channel['platform'] ?? '');
            $rules = self::forPlatform($platform);
            $label = (string) ($rules['label'] ?? ucfirst($platform));

            $override = isset($customCaptions[$cid]) ? trim((string) $customCaptions[$cid]) : '';
            $effective = $override !== '' ? $override : trim($baseCaption);
            $limit = (int) ($rules['char_limit'] ?? 2200);

            if (mb_strlen($effective) > $limit) {
                $errors[] = "{$label} caption exceeds {$limit} characters (" . mb_strlen($effective) . "/{$limit}).";
            }

            if ($videoCount > 0 && empty($rules['supports_video'])) {
                $errors[] = "{$label} does not support video attachments.";
            }

            $maxImages = (int) ($rules['max_images'] ?? 10);
            if ($imageCount > $maxImages) {
                $errors[] = "{$label} supports at most {$maxImages} images (got {$imageCount}).";
            }
        }

        return array_values(array_unique($errors));
    }
}
