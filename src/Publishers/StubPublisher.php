<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Simulated publisher for local development or channels without an OAuth token yet.
 */
final class StubPublisher implements PublisherInterface
{
    public function publish(array $target, array $mediaUrls, string $accessToken): string
    {
        return sprintf('%s_sim_%s', $target['platform'] ?? 'social', bin2hex(random_bytes(4)));
    }
}
