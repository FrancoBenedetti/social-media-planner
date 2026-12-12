<?php
declare(strict_types=1);

namespace App;

use App\Publishers\BlueskyPublisher;
use App\Publishers\DiscordWebhookPublisher;
use App\Publishers\HttpClient;
use App\Publishers\LinkedInPublisher;
use App\Publishers\MastodonPublisher;
use App\Publishers\MetaGraphPublisher;
use App\Publishers\PublishException;
use App\Publishers\PublisherInterface;
use App\Publishers\StubPublisher;
use App\Publishers\TelegramPublisher;
use App\Publishers\TikTokPublisher;
use App\Publishers\XPublisher;
use PDO;
use Throwable;

/**
 * Processes due post_targets claimed from MariaDB and dispatches to platform publishers.
 */
final class SchedulerService
{
    private readonly HttpClient $http;

    public function __construct(
        private readonly PostRepository $posts,
        private readonly string $appKey = '',
        private readonly string $appUrl = '',
        private readonly ?PDO $pdo = null,
        ?HttpClient $http = null
    ) {
        $this->http = $http ?? new HttpClient();
    }

    public function runOnce(int $batchSize = 10): array
    {
        $workerId = bin2hex(random_bytes(8));
        $dueTargets = $this->posts->claimDueTargets($workerId, $batchSize);

        $mediaByPost = [];
        if ($this->pdo !== null && $dueTargets !== []) {
            $postIds = array_values(array_unique(array_map(
                static fn(array $t): int => (int) $t['post_id'],
                $dueTargets
            )));
            $mediaByPost = (new MediaRepository($this->pdo))->listForPosts($postIds);
        }

        $results = [
            'claimed' => count($dueTargets),
            'published' => 0,
            'retried' => 0,
            'failed' => 0,
        ];

        foreach ($dueTargets as $target) {
            try {
                $mediaUrls = $this->buildMediaUrls($mediaByPost[(int) $target['post_id']] ?? []);
                $externalId = $this->publishToPlatform($target, $mediaUrls);
                $this->posts->markTargetPublished(
                    (int) $target['id'],
                    (int) $target['post_id'],
                    $externalId
                );
                $this->dispatchWebhook($target, 'post.published', ['external_post_id' => $externalId]);
                $results['published']++;
            } catch (PublishException $e) {
                $retries = (int) ($target['retry_count'] ?? 0);
                if ($e->isTransient() && $retries < 3) {
                    $this->posts->requeueTargetWithBackoff((int) $target['id'], $e->getMessage(), 300 * ($retries + 1));
                    $results['retried']++;
                } else {
                    $this->posts->markTargetFailed((int) $target['id'], $e->getMessage());
                    $this->dispatchWebhook($target, 'post.failed', ['error' => $e->getMessage()]);
                    $results['failed']++;
                }
            } catch (Throwable $e) {
                $this->posts->markTargetFailed((int) $target['id'], $e->getMessage());
                $this->dispatchWebhook($target, 'post.failed', ['error' => $e->getMessage()]);
                $results['failed']++;
            }
        }

        return $results;
    }

    private function buildMediaUrls(array $assets): array
    {
        $base = rtrim($this->appUrl, '/');
        if ($base === '') {
            return [];
        }
        return array_map(
            static fn(array $a): string => $base . '/' . ltrim((string) $a['file_path'], '/'),
            $assets
        );
    }

    private function publishToPlatform(array $target, array $mediaUrls): string
    {
        $encrypted = (string) ($target['encrypted_access_token'] ?? '');
        if ($encrypted === '' || $this->appKey === '') {
            return (new StubPublisher())->publish($target, $mediaUrls, '');
        }

        $token = Crypto::decrypt($encrypted, $this->appKey);
        $publisher = $this->resolvePublisher((string) ($target['platform'] ?? ''));
        return $publisher->publish($target, $mediaUrls, $token);
    }

    private function dispatchWebhook(array $target, string $event, array $extra = []): void
    {
        if ($this->pdo === null || empty($target['workspace_id'])) {
            return;
        }
        (new WebhookDispatcher($this->pdo, $this->http))->dispatch(
            (int) $target['workspace_id'],
            $event,
            array_merge([
                'post_id' => (int) ($target['post_id'] ?? 0),
                'post_target_id' => (int) ($target['id'] ?? 0),
                'platform' => (string) ($target['platform'] ?? ''),
            ], $extra)
        );
    }

    private function resolvePublisher(string $platform): PublisherInterface
    {
        return match ($platform) {
            'instagram', 'facebook' => new MetaGraphPublisher($this->http),
            'linkedin' => new LinkedInPublisher($this->http),
            'x' => new XPublisher($this->http),
            'tiktok' => new TikTokPublisher($this->http),
            'bluesky' => new BlueskyPublisher($this->http),
            'mastodon' => new MastodonPublisher($this->http),
            'discord' => new DiscordWebhookPublisher($this->http),
            'telegram' => new TelegramPublisher($this->http),
            default => new StubPublisher(),
        };
    }
}
