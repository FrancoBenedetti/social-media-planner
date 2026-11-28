<?php
declare(strict_types=1);

namespace App\Publishers;

/**
 * Contract for social platform publishing adapters.
 */
interface PublisherInterface
{
    /**
     * Publishes a target post and returns the remote platform post ID.
     */
    public function publish(array $target, array $mediaUrls, string $accessToken): string;
}
