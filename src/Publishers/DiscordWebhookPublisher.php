<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Publishes messages to a Discord channel via Webhook URL.
 * Expects accessToken (or external_account_id) = Discord Webhook URL.
 */
final class DiscordWebhookPublisher implements PublisherInterface
{
    public function __construct(private readonly HttpClient $http)
    {
    }

    public function publish(array $target, array $mediaUrls, string $accessToken): string
    {
        $webhookUrl = trim($accessToken !== '' ? $accessToken : (string) ($target['external_account_id'] ?? ''));
        if (!filter_var($webhookUrl, FILTER_VALIDATE_URL)) {
            throw new PublishException('Missing or invalid Discord webhook URL.', false);
        }

        $caption = trim((string) (!empty($target['custom_caption']) ? $target['custom_caption'] : ($target['base_caption'] ?? '')));
        $hashtags = trim((string) ($target['hashtags'] ?? ''));
        $content = $hashtags !== '' ? "{$caption}\n\n{$hashtags}" : $caption;

        $payload = ['content' => mb_substr($content, 0, 2000)];
        if ($mediaUrls !== []) {
            $payload['embeds'] = array_map(
                static fn(string $url): array => ['image' => ['url' => $url]],
                array_slice($mediaUrls, 0, 4)
            );
        }

        $separator = str_contains($webhookUrl, '?') ? '&' : '?';
        $res = $this->http->postJson($webhookUrl . $separator . 'wait=true', $payload);

        return (string) ($res['id'] ?? 'discord_published');
    }
}
