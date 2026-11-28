<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Publishes posts to Mastodon via REST API.
 * Expects external_account_id = instance base URL (e.g. https://mastodon.social), accessToken = OAuth Bearer token.
 */
final class MastodonPublisher implements PublisherInterface
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    public function publish(array $target, array $mediaUrls, string $accessToken): string
    {
        $instanceUrl = rtrim(trim((string) ($target['external_account_id'] ?? '')), '/');
        if ($instanceUrl === '' || !filter_var($instanceUrl, FILTER_VALIDATE_URL)) {
            throw new PublishException('Missing or invalid Mastodon instance URL (external_account_id).', false);
        }

        $caption = trim((string) (!empty($target['custom_caption']) ? $target['custom_caption'] : ($target['base_caption'] ?? '')));
        $hashtags = trim((string) ($target['hashtags'] ?? ''));
        $statusText = $hashtags !== '' ? "{$caption}\n\n{$hashtags}" : $caption;

        $res = $this->http->postJson(
            $instanceUrl . '/api/v1/statuses',
            ['status' => mb_substr($statusText, 0, 500)],
            ["Authorization: Bearer {$accessToken}"]
        );

        return (string) ($res['id'] ?? 'mastodon_published');
    }
}
