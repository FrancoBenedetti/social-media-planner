<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Publishes messages/photos to a Telegram channel or chat via Bot API.
 * Expects external_account_id = chat_id (e.g. @mychannel or -100123456), accessToken = Bot Token.
 */
final class TelegramPublisher implements PublisherInterface
{
    private const API_BASE = 'https://api.telegram.org';

    public function __construct(private readonly HttpClient $http)
    {
    }

    public function publish(array $target, array $mediaUrls, string $accessToken): string
    {
        $chatId = trim((string) ($target['external_account_id'] ?? ''));
        if ($chatId === '' || trim($accessToken) === '') {
            throw new PublishException('Missing Telegram chat_id (external_account_id) or bot token.', false);
        }

        $caption = trim((string) (!empty($target['custom_caption']) ? $target['custom_caption'] : ($target['base_caption'] ?? '')));
        $hashtags = trim((string) ($target['hashtags'] ?? ''));
        $text = $hashtags !== '' ? "{$caption}\n\n{$hashtags}" : $caption;

        if ($mediaUrls !== []) {
            $res = $this->http->postJson(
                self::API_BASE . "/bot{$accessToken}/sendPhoto",
                [
                    'chat_id' => $chatId,
                    'photo' => $mediaUrls[0],
                    'caption' => mb_substr($text, 0, 1024),
                ]
            );
        } else {
            $res = $this->http->postJson(
                self::API_BASE . "/bot{$accessToken}/sendMessage",
                [
                    'chat_id' => $chatId,
                    'text' => mb_substr($text, 0, 4096),
                ]
            );
        }

        return (string) ($res['result']['message_id'] ?? 'telegram_published');
    }
}
