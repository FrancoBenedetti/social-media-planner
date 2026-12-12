<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Publishes photo and video posts to TikTok via Content Posting API v2
 * with asynchronous publish status confirmation.
 */
final class TikTokPublisher implements PublisherInterface
{
    private const API_BASE = 'https://open.tiktokapis.com/v2';

    public function __construct(
        private readonly HttpClient $http,
        private readonly int $maxPolls = 6,
        private readonly int $pollDelaySeconds = 2
    ) {
    }

    public function publish(array $target, array $mediaUrls, string $accessToken): string
    {
        if (trim($accessToken) === '') {
            throw new PublishException('Missing TikTok OAuth access token.', false);
        }

        if ($mediaUrls === []) {
            throw new PublishException('TikTok requires at least one image or video.', false);
        }

        $caption = trim((string) (!empty($target['custom_caption']) ? $target['custom_caption'] : ($target['base_caption'] ?? '')));
        $hashtags = trim((string) ($target['hashtags'] ?? ''));
        $title = mb_substr($hashtags !== '' ? "{$caption} {$hashtags}" : $caption, 0, 2200);

        $headers = ["Authorization: Bearer {$accessToken}"];
        $firstUrl = (string) $mediaUrls[0];
        $isVideo = (bool) preg_match('/\.(mp4|mov|webm)(\?.*)?$/i', $firstUrl);

        if ($isVideo) {
            $initRes = $this->http->postJson(
                self::API_BASE . '/post/publish/video/init/',
                [
                    'post_info' => [
                        'title' => $title,
                        'privacy_level' => 'PUBLIC_TO_EVERYONE',
                    ],
                    'source_info' => [
                        'source' => 'PULL_FROM_URL',
                        'video_url' => $firstUrl,
                    ],
                ],
                $headers
            );
        } else {
            $initRes = $this->http->postJson(
                self::API_BASE . '/post/publish/content/init/',
                [
                    'post_info' => [
                        'title' => $title,
                        'privacy_level' => 'PUBLIC_TO_EVERYONE',
                    ],
                    'source_info' => [
                        'source' => 'PULL_FROM_URL',
                        'photo_cover_index' => 0,
                        'photo_images' => array_slice($mediaUrls, 0, 35),
                    ],
                    'post_mode' => 'DIRECT_POST',
                    'media_type' => 'PHOTO',
                ],
                $headers
            );
        }

        $publishId = (string) ($initRes['data']['publish_id'] ?? '');
        if ($publishId === '') {
            throw new PublishException('TikTok API did not return a publish_id.', true);
        }

        return $this->confirmPublishStatus($publishId, $headers);
    }

    private function confirmPublishStatus(string $publishId, array $headers): string
    {
        for ($i = 0; $i < $this->maxPolls; $i++) {
            if ($i > 0 && $this->pollDelaySeconds > 0) {
                sleep($this->pollDelaySeconds);
            }

            $statusRes = $this->http->postJson(
                self::API_BASE . '/post/publish/status/fetch/',
                ['publish_id' => $publishId],
                $headers
            );

            $status = (string) ($statusRes['data']['status'] ?? '');
            if ($status === 'PUBLISH_COMPLETE') {
                $postIds = $statusRes['data']['publicaly_available_post_id'] ?? [];
                return !empty($postIds[0]) ? (string) $postIds[0] : $publishId;
            }
            if ($status === 'FAILED') {
                $reason = (string) ($statusRes['data']['fail_reason'] ?? 'TikTok publish failed.');
                throw new PublishException($reason, false);
            }
        }

        throw new PublishException('TikTok publish confirmation timed out while processing.', true);
    }
}
