<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Publishes posts to Bluesky via AT Protocol (createSession + createRecord).
 * Expects external_account_id = handle or DID, accessToken = Bluesky App Password.
 */
final class BlueskyPublisher implements PublisherInterface
{
    private const PDS_BASE = 'https://bsky.social/xrpc';

    public function __construct(private readonly HttpClient $http)
    {
    }

    public function publish(array $target, array $mediaUrls, string $accessToken): string
    {
        $identifier = trim((string) ($target['external_account_id'] ?? $target['account_handle'] ?? ''));
        if ($identifier === '' || trim($accessToken) === '') {
            throw new PublishException('Missing Bluesky handle/DID or app password.', false);
        }

        $session = $this->http->postJson(self::PDS_BASE . '/com.atproto.server.createSession', [
            'identifier' => ltrim($identifier, '@'),
            'password' => $accessToken,
        ]);

        $jwt = (string) ($session['accessJwt'] ?? '');
        $did = (string) ($session['did'] ?? '');
        if ($jwt === '' || $did === '') {
            throw new PublishException('Bluesky session creation failed.', false);
        }

        $caption = trim((string) (!empty($target['custom_caption']) ? $target['custom_caption'] : ($target['base_caption'] ?? '')));
        $hashtags = trim((string) ($target['hashtags'] ?? ''));
        $text = $hashtags !== '' ? "{$caption}\n\n{$hashtags}" : $caption;

        $res = $this->http->postJson(
            self::PDS_BASE . '/com.atproto.repo.createRecord',
            [
                'repo' => $did,
                'collection' => 'app.bsky.feed.post',
                'record' => [
                    '$type' => 'app.bsky.feed.post',
                    'text' => mb_substr($text, 0, 300),
                    'createdAt' => gmdate('c'),
                ],
            ],
            ["Authorization: Bearer {$jwt}"]
        );

        return (string) ($res['uri'] ?? 'at://bsky/published');
    }
}
