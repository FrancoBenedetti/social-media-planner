<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Publishes posts and optional first comments via LinkedIn Posts REST API.
 */
final class LinkedInPublisher implements PublisherInterface
{
    private const API_BASE = 'https://api.linkedin.com/rest';

    public function __construct(private readonly HttpClient $http)
    {
    }

    public function publish(array $target, array $mediaUrls, string $accessToken): string
    {
        $authorUrn = (string) ($target['external_account_id'] ?? '');
        if ($authorUrn === '') {
            throw new PublishException('Missing LinkedIn author URN (external_account_id).', false);
        }

        $caption = trim((string) (!empty($target['custom_caption']) ? $target['custom_caption'] : ($target['base_caption'] ?? '')));
        $hashtags = trim((string) ($target['hashtags'] ?? ''));
        $commentary = $hashtags !== '' ? "{$caption}\n\n{$hashtags}" : $caption;

        $headers = [
            "Authorization: Bearer {$accessToken}",
            'LinkedIn-Version: 202405',
            'X-Restli-Protocol-Version: 2.0.0',
        ];

        $res = $this->http->postJson(self::API_BASE . '/posts', [
            'author' => $authorUrn,
            'commentary' => $commentary,
            'visibility' => 'PUBLIC',
            'distribution' => [
                'feedDistribution' => 'MAIN_FEED',
                'targetEntities' => [],
                'thirdPartyDistributionChannels' => [],
            ],
            'lifecycleState' => 'PUBLISHED',
        ], $headers);

        $postUrn = (string) ($res['id'] ?? 'urn:li:share:published');
        $firstComment = $target['first_comment'] ?? null;
        if ($firstComment !== null && trim($firstComment) !== '') {
            $encodedUrn = rawurlencode($postUrn);
            $this->http->postJson(self::API_BASE . "/socialActions/{$encodedUrn}/comments", [
                'actor' => $authorUrn,
                'message' => ['text' => trim($firstComment)],
            ], $headers);
        }

        return $postUrn;
    }
}
