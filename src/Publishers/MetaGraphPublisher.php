<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Publishes posts and first comments to Instagram & Facebook via Meta Graph API.
 */
final class MetaGraphPublisher implements PublisherInterface
{
    private const GRAPH_BASE = 'https://graph.facebook.com/v21.0';

    public function __construct(private readonly HttpClient $http)
    {
    }

    public function publish(array $target, array $mediaUrls, string $accessToken): string
    {
        $accountId = (string) ($target['external_account_id'] ?? '');
        if ($accountId === '') {
            throw new PublishException('Missing Meta external_account_id.', false);
        }

        $caption = trim((string) (!empty($target['custom_caption']) ? $target['custom_caption'] : ($target['base_caption'] ?? '')));
        $hashtags = trim((string) ($target['hashtags'] ?? ''));
        $fullText = $hashtags !== '' ? "{$caption}\n\n{$hashtags}" : $caption;

        if (($target['platform'] ?? '') === 'instagram') {
            return $this->publishInstagram($accountId, $fullText, $mediaUrls, $target['first_comment'] ?? null, $accessToken);
        }

        return $this->publishFacebook($accountId, $fullText, $mediaUrls, $accessToken);
    }

    private function publishInstagram(
        string $igUserId,
        string $caption,
        array $mediaUrls,
        ?string $firstComment,
        string $accessToken
    ): string {
        if ($mediaUrls === []) {
            throw new PublishException('Instagram requires at least one image URL.', false);
        }

        if (count($mediaUrls) === 1) {
            $container = $this->http->postJson(self::GRAPH_BASE . "/{$igUserId}/media", [
                'image_url' => $mediaUrls[0],
                'caption' => $caption,
                'access_token' => $accessToken,
            ]);
            $creationId = (string) ($container['id'] ?? '');
        } else {
            $childIds = [];
            foreach ($mediaUrls as $url) {
                $child = $this->http->postJson(self::GRAPH_BASE . "/{$igUserId}/media", [
                    'image_url' => $url,
                    'is_carousel_item' => true,
                    'access_token' => $accessToken,
                ]);
                $childIds[] = (string) ($child['id'] ?? '');
            }
            $carousel = $this->http->postJson(self::GRAPH_BASE . "/{$igUserId}/media", [
                'media_type' => 'CAROUSEL',
                'children' => implode(',', $childIds),
                'caption' => $caption,
                'access_token' => $accessToken,
            ]);
            $creationId = (string) ($carousel['id'] ?? '');
        }

        $published = $this->http->postJson(self::GRAPH_BASE . "/{$igUserId}/media_publish", [
            'creation_id' => $creationId,
            'access_token' => $accessToken,
        ]);
        $mediaId = (string) ($published['id'] ?? $creationId);

        if ($firstComment !== null && trim($firstComment) !== '') {
            $this->http->postJson(self::GRAPH_BASE . "/{$mediaId}/comments", [
                'message' => trim($firstComment),
                'access_token' => $accessToken,
            ]);
        }

        return $mediaId;
    }

    private function publishFacebook(string $pageId, string $message, array $mediaUrls, string $accessToken): string
    {
        if ($mediaUrls !== []) {
            $res = $this->http->postJson(self::GRAPH_BASE . "/{$pageId}/photos", [
                'url' => $mediaUrls[0],
                'caption' => $message,
                'access_token' => $accessToken,
            ]);
            return (string) ($res['post_id'] ?? $res['id'] ?? '');
        }

        $res = $this->http->postJson(self::GRAPH_BASE . "/{$pageId}/feed", [
            'message' => $message,
            'access_token' => $accessToken,
        ]);
        return (string) ($res['id'] ?? '');
    }
}
