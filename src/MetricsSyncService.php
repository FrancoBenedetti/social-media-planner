<?php
declare(strict_types=1);

namespace App;

use App\Publishers\HttpClient;
use PDO;
use Throwable;

/**
 * Syncs account-level and post-level analytics from Meta Graph API & LinkedIn REST API.
 */
final class MetricsSyncService
{
    private const GRAPH_BASE = 'https://graph.facebook.com/v21.0';
    private const LINKEDIN_BASE = 'https://api.linkedin.com/rest';

    private readonly HttpClient $http;
    private readonly MetricsRepository $metricsRepo;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $encryptionKey = '',
        ?HttpClient $http = null,
        ?MetricsRepository $metricsRepo = null
    ) {
        $this->http = $http ?? new HttpClient();
        $this->metricsRepo = $metricsRepo ?? new MetricsRepository($pdo);
    }

    public function syncWorkspace(int $workspaceId): array
    {
        return $this->syncChannelsAndPosts($workspaceId);
    }

    public function syncAll(): array
    {
        return $this->syncChannelsAndPosts(null);
    }

    private function syncChannelsAndPosts(?int $workspaceId): array
    {
        $summary = [
            'channels_synced' => 0,
            'posts_synced' => 0,
            'errors' => [],
        ];

        $channelsSql = "SELECT id, workspace_id, platform, external_account_id, encrypted_access_token
                        FROM channel_connections
                        WHERE status = 'connected'
                          AND platform IN ('instagram', 'facebook', 'linkedin')
                          AND external_account_id IS NOT NULL
                          AND external_account_id <> ''
                          AND encrypted_access_token IS NOT NULL";
        $params = [];
        if ($workspaceId !== null) {
            $channelsSql .= ' AND workspace_id = :workspace_id';
            $params['workspace_id'] = $workspaceId;
        }

        $stmt = $this->pdo->prepare($channelsSql);
        $stmt->execute($params);
        $channels = $stmt->fetchAll();

        $today = gmdate('Y-m-d');
        $channelTokens = [];

        foreach ($channels as $ch) {
            $channelId = (int) $ch['id'];
            $platform = (string) $ch['platform'];
            $externalId = (string) $ch['external_account_id'];

            try {
                $token = $this->decryptToken((string) $ch['encrypted_access_token']);
                $channelTokens[$channelId] = $token;

                $metrics = match ($platform) {
                    'instagram' => $this->fetchInstagramAccountMetrics($externalId, $token),
                    'facebook' => $this->fetchFacebookAccountMetrics($externalId, $token),
                    'linkedin' => $this->fetchLinkedInAccountMetrics($externalId, $token),
                    default => null,
                };

                if ($metrics !== null) {
                    $this->metricsRepo->upsertChannelDailyMetric($channelId, $today, $metrics);
                    $summary['channels_synced']++;
                }
            } catch (Throwable $e) {
                $summary['errors'][] = "Channel {$channelId} ({$platform}): " . $e->getMessage();
            }
        }

        // Sync post-level metrics for recently published targets (last 30 days)
        $postsSql = "SELECT pt.id AS post_target_id, pt.channel_id, pt.external_post_id,
                            cc.platform, cc.external_account_id, cc.encrypted_access_token
                     FROM post_targets pt
                     INNER JOIN posts p ON p.id = pt.post_id
                     INNER JOIN channel_connections cc ON cc.id = pt.channel_id
                     WHERE pt.publish_status = 'published'
                       AND pt.external_post_id IS NOT NULL
                       AND pt.external_post_id <> ''
                       AND pt.published_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)
                       AND cc.platform IN ('instagram', 'facebook', 'linkedin')";
        $postParams = [];
        if ($workspaceId !== null) {
            $postsSql .= ' AND p.workspace_id = :workspace_id';
            $postParams['workspace_id'] = $workspaceId;
        }

        $postStmt = $this->pdo->prepare($postsSql);
        $postStmt->execute($postParams);

        foreach ($postStmt->fetchAll() as $row) {
            $targetId = (int) $row['post_target_id'];
            $channelId = (int) $row['channel_id'];
            $platform = (string) $row['platform'];
            $postId = (string) $row['external_post_id'];
            $accountId = (string) ($row['external_account_id'] ?? '');

            try {
                $token = $channelTokens[$channelId] ?? $this->decryptToken((string) $row['encrypted_access_token']);
                $postMetrics = match ($platform) {
                    'instagram' => $this->fetchInstagramPostMetrics($postId, $token),
                    'facebook' => $this->fetchFacebookPostMetrics($postId, $token),
                    'linkedin' => $this->fetchLinkedInPostMetrics($accountId, $postId, $token),
                    default => null,
                };

                if ($postMetrics !== null) {
                    $this->metricsRepo->upsertPostMetric($targetId, $postMetrics);
                    $summary['posts_synced']++;
                }
            } catch (Throwable $e) {
                $summary['errors'][] = "PostTarget {$targetId} ({$platform}): " . $e->getMessage();
            }
        }

        return $summary;
    }

    private function decryptToken(string $encrypted): string
    {
        if ($this->encryptionKey === '') {
            throw new \RuntimeException('Missing APP_KEY for token decryption.');
        }
        return Crypto::decrypt($encrypted, $this->encryptionKey);
    }

    private function fetchInstagramAccountMetrics(string $igUserId, string $token): array
    {
        $profile = $this->http->getJson(
            self::GRAPH_BASE . "/{$igUserId}?fields=followers_count&access_token=" . rawurlencode($token)
        );
        $followers = (int) ($profile['followers_count'] ?? 0);

        $impressions = 0;
        $reach = 0;
        $profileViews = 0;

        try {
            $insights = $this->http->getJson(
                self::GRAPH_BASE . "/{$igUserId}/insights?metric=impressions,reach,profile_views&period=day&access_token=" . rawurlencode($token)
            );
            foreach (($insights['data'] ?? []) as $metric) {
                $name = $metric['name'] ?? '';
                $values = $metric['values'] ?? [];
                $latest = $values !== [] ? (int) (end($values)['value'] ?? 0) : 0;
                if ($name === 'impressions') {
                    $impressions = $latest;
                } elseif ($name === 'reach') {
                    $reach = $latest;
                } elseif ($name === 'profile_views') {
                    $profileViews = $latest;
                }
            }
        } catch (Throwable) {
            // Accounts under 100 followers or missing insights scope still retain followers_count
        }

        return [
            'followers_count' => $followers,
            'impressions' => $impressions,
            'reach' => $reach,
            'profile_views' => $profileViews,
        ];
    }

    private function fetchFacebookAccountMetrics(string $pageId, string $token): array
    {
        $page = $this->http->getJson(
            self::GRAPH_BASE . "/{$pageId}?fields=followers_count,fan_count&access_token=" . rawurlencode($token)
        );
        $followers = (int) ($page['followers_count'] ?? $page['fan_count'] ?? 0);

        $impressions = 0;
        $reach = 0;
        $profileViews = 0;

        try {
            $insights = $this->http->getJson(
                self::GRAPH_BASE . "/{$pageId}/insights?metric=page_impressions,page_impressions_unique,page_views_total&period=day&access_token=" . rawurlencode($token)
            );
            foreach (($insights['data'] ?? []) as $metric) {
                $name = $metric['name'] ?? '';
                $values = $metric['values'] ?? [];
                $latest = $values !== [] ? (int) (end($values)['value'] ?? 0) : 0;
                if ($name === 'page_impressions') {
                    $impressions = $latest;
                } elseif ($name === 'page_impressions_unique') {
                    $reach = $latest;
                } elseif ($name === 'page_views_total') {
                    $profileViews = $latest;
                }
            }
        } catch (Throwable) {
            // Gracefully keep follower count if page insights are unavailable
        }

        return [
            'followers_count' => $followers,
            'impressions' => $impressions,
            'reach' => $reach,
            'profile_views' => $profileViews,
        ];
    }

    private function fetchLinkedInAccountMetrics(string $authorUrn, string $token): ?array
    {
        // LinkedIn analytics APIs only support organization URNs, not personal profiles
        if (!str_starts_with($authorUrn, 'urn:li:organization:')) {
            return null;
        }

        $headers = [
            "Authorization: Bearer {$token}",
            'LinkedIn-Version: 202405',
            'X-Restli-Protocol-Version: 2.0.0',
        ];
        $encodedUrn = rawurlencode($authorUrn);

        $followers = 0;
        $impressions = 0;
        $profileViews = 0;

        try {
            $followerRes = $this->http->getJson(
                self::LINKEDIN_BASE . "/organizationalEntityFollowerStatistics?q=organizationalEntity&organizationalEntity={$encodedUrn}",
                $headers
            );
            $elem = $followerRes['elements'][0] ?? [];
            foreach (($elem['followerCountsByAssociationType'] ?? []) as $bucket) {
                $counts = $bucket['followerCounts'] ?? [];
                $followers += (int) ($counts['organicFollowerCount'] ?? 0) + (int) ($counts['paidFollowerCount'] ?? 0);
            }
        } catch (Throwable) {
        }

        try {
            $pageRes = $this->http->getJson(
                self::LINKEDIN_BASE . "/organizationPageStatistics?q=organization&organization={$encodedUrn}",
                $headers
            );
            $elem = $pageRes['elements'][0] ?? [];
            $views = $elem['totalPageStatistics']['views']['allPageViews']['pageViews'] ?? 0;
            $profileViews = (int) $views;
        } catch (Throwable) {
        }

        return [
            'followers_count' => $followers,
            'impressions' => $impressions,
            'reach' => 0,
            'profile_views' => $profileViews,
        ];
    }

    private function fetchInstagramPostMetrics(string $mediaId, string $token): array
    {
        $metrics = [
            'impressions' => 0,
            'reach' => 0,
            'likes' => 0,
            'comments' => 0,
            'shares' => 0,
            'saves' => 0,
            'video_views' => 0,
        ];

        $fields = $this->http->getJson(
            self::GRAPH_BASE . "/{$mediaId}?fields=like_count,comments_count&access_token=" . rawurlencode($token)
        );
        $metrics['likes'] = (int) ($fields['like_count'] ?? 0);
        $metrics['comments'] = (int) ($fields['comments_count'] ?? 0);

        try {
            $insights = $this->http->getJson(
                self::GRAPH_BASE . "/{$mediaId}/insights?metric=impressions,reach,shares,saved&access_token=" . rawurlencode($token)
            );
            foreach (($insights['data'] ?? []) as $item) {
                $name = $item['name'] ?? '';
                $val = (int) ($item['values'][0]['value'] ?? 0);
                if ($name === 'impressions') {
                    $metrics['impressions'] = $val;
                } elseif ($name === 'reach') {
                    $metrics['reach'] = $val;
                } elseif ($name === 'shares') {
                    $metrics['shares'] = $val;
                } elseif ($name === 'saved') {
                    $metrics['saves'] = $val;
                }
            }
        } catch (Throwable) {
        }

        return $metrics;
    }

    private function fetchFacebookPostMetrics(string $postId, string $token): array
    {
        $fields = $this->http->getJson(
            self::GRAPH_BASE . "/{$postId}?fields=likes.summary(true),comments.summary(true),shares&access_token=" . rawurlencode($token)
        );

        $impressions = 0;
        $reach = 0;
        try {
            $insights = $this->http->getJson(
                self::GRAPH_BASE . "/{$postId}/insights?metric=post_impressions,post_impressions_unique&access_token=" . rawurlencode($token)
            );
            foreach (($insights['data'] ?? []) as $item) {
                $name = $item['name'] ?? '';
                $val = (int) ($item['values'][0]['value'] ?? 0);
                if ($name === 'post_impressions') {
                    $impressions = $val;
                } elseif ($name === 'post_impressions_unique') {
                    $reach = $val;
                }
            }
        } catch (Throwable) {
        }

        return [
            'impressions' => $impressions,
            'reach' => $reach,
            'likes' => (int) ($fields['likes']['summary']['total_count'] ?? 0),
            'comments' => (int) ($fields['comments']['summary']['total_count'] ?? 0),
            'shares' => (int) ($fields['shares']['count'] ?? 0),
            'saves' => 0,
            'video_views' => 0,
        ];
    }

    private function fetchLinkedInPostMetrics(string $authorUrn, string $postUrn, string $token): ?array
    {
        if (!str_starts_with($authorUrn, 'urn:li:organization:')) {
            return null;
        }

        $headers = [
            "Authorization: Bearer {$token}",
            'LinkedIn-Version: 202405',
            'X-Restli-Protocol-Version: 2.0.0',
        ];
        $orgEncoded = rawurlencode($authorUrn);
        $shareEncoded = rawurlencode($postUrn);

        $res = $this->http->getJson(
            self::LINKEDIN_BASE . "/organizationalEntityShareStatistics?q=organizationalEntity&organizationalEntity={$orgEncoded}&shares=List({$shareEncoded})",
            $headers
        );

        $stats = $res['elements'][0]['totalShareStatistics'] ?? [];
        return [
            'impressions' => (int) ($stats['impressionCount'] ?? 0),
            'reach' => (int) ($stats['uniqueImpressionsCount'] ?? 0),
            'likes' => (int) ($stats['likeCount'] ?? 0),
            'comments' => (int) ($stats['commentCount'] ?? 0),
            'shares' => (int) ($stats['shareCount'] ?? 0),
            'saves' => 0,
            'video_views' => 0,
        ];
    }
}
