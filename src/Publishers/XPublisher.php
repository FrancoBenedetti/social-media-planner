<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Publishes posts to X (Twitter) via X API v2 (/2/tweets).
 */
final class XPublisher implements PublisherInterface
{
    private const API_BASE = 'https://api.x.com/2';

    public function __construct(private readonly HttpClient $http)
    {
    }

    public function publish(array $target, array $mediaUrls, string $accessToken): string
    {
        if (trim($accessToken) === '') {
            throw new PublishException('Missing X OAuth2 access token.', false);
        }

        $caption = trim((string) (!empty($target['custom_caption']) ? $target['custom_caption'] : ($target['base_caption'] ?? '')));
        $hashtags = trim((string) ($target['hashtags'] ?? ''));
        $text = $hashtags !== '' ? "{$caption}\n\n{$hashtags}" : $caption;

        if ($text === '' && $mediaUrls === []) {
            throw new PublishException('X post requires text or media.', false);
        }

        if (mb_strlen($text) > 280) {
            throw new PublishException('X post exceeds 280 character limit.', false);
        }

        $payload = ['text' => $text];
        if (!empty($target['x_media_ids']) && is_array($target['x_media_ids'])) {
            $payload['media'] = ['media_ids' => array_slice($target['x_media_ids'], 0, 4)];
        }

        $res = $this->http->postJson(
            self::API_BASE . '/tweets',
            $payload,
            ["Authorization: Bearer {$accessToken}"]
        );

        $tweetId = (string) ($res['data']['id'] ?? $res['id'] ?? '');
        if ($tweetId === '') {
            throw new PublishException('X API did not return a tweet ID.', true);
        }

        return $tweetId;
    }
}
