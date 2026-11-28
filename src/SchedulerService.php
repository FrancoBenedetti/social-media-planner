<?php
declare(strict_types=1);

namespace App;

use Throwable;

/**
 * Processes due post_targets claimed from MariaDB.
 */
final class SchedulerService
{
    public function __construct(private readonly PostRepository $posts)
    {
    }

    public function runOnce(int $batchSize = 10): array
    {
        $workerId = bin2hex(random_bytes(8));
        $dueTargets = $this->posts->claimDueTargets($workerId, $batchSize);

        $results = [
            'claimed' => count($dueTargets),
            'published' => 0,
            'failed' => 0,
        ];

        foreach ($dueTargets as $target) {
            try {
                // Platform API adapter dispatch point (Meta Graph, TikTok, LinkedIn, etc.)
                $externalId = $this->publishToPlatform($target);
                $this->posts->markTargetPublished(
                    (int) $target['id'],
                    (int) $target['post_id'],
                    $externalId
                );
                $results['published']++;
            } catch (Throwable $e) {
                $this->posts->markTargetFailed((int) $target['id'], $e->getMessage());
                $results['failed']++;
            }
        }

        return $results;
    }

    private function publishToPlatform(array $target): string
    {
        // Stub adapter: replace with real OAuth REST calls per $target['platform']
        return sprintf('%s_sim_%s', $target['platform'], bin2hex(random_bytes(4)));
    }
}
