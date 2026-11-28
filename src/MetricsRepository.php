<?php
declare(strict_types=1);

namespace App;

use DateInterval;
use DatePeriod;
use DateTimeImmutable;
use PDO;

/**
 * Stores and aggregates Metricool-style account & post analytics per workspace.
 */
final class MetricsRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function upsertChannelDailyMetric(int $channelId, string $metricDate, array $metrics): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO channel_daily_metrics
                (channel_id, metric_date, followers_count, impressions, reach, profile_views, synced_at)
             VALUES
                (:channel_id, :metric_date, :followers_count, :impressions, :reach, :profile_views, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                followers_count = VALUES(followers_count),
                impressions = VALUES(impressions),
                reach = VALUES(reach),
                profile_views = VALUES(profile_views),
                synced_at = UTC_TIMESTAMP()'
        );
        $stmt->execute([
            'channel_id' => $channelId,
            'metric_date' => $metricDate,
            'followers_count' => max(0, (int) ($metrics['followers_count'] ?? 0)),
            'impressions' => max(0, (int) ($metrics['impressions'] ?? 0)),
            'reach' => max(0, (int) ($metrics['reach'] ?? 0)),
            'profile_views' => max(0, (int) ($metrics['profile_views'] ?? 0)),
        ]);
    }

    public function upsertPostMetric(int $postTargetId, array $metrics): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO post_metrics
                (post_target_id, impressions, reach, likes, comments, shares, saves, video_views, synced_at)
             VALUES
                (:post_target_id, :impressions, :reach, :likes, :comments, :shares, :saves, :video_views, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                impressions = VALUES(impressions),
                reach = VALUES(reach),
                likes = VALUES(likes),
                comments = VALUES(comments),
                shares = VALUES(shares),
                saves = VALUES(saves),
                video_views = VALUES(video_views),
                synced_at = UTC_TIMESTAMP()'
        );
        $stmt->execute([
            'post_target_id' => $postTargetId,
            'impressions' => max(0, (int) ($metrics['impressions'] ?? 0)),
            'reach' => max(0, (int) ($metrics['reach'] ?? 0)),
            'likes' => max(0, (int) ($metrics['likes'] ?? 0)),
            'comments' => max(0, (int) ($metrics['comments'] ?? 0)),
            'shares' => max(0, (int) ($metrics['shares'] ?? 0)),
            'saves' => max(0, (int) ($metrics['saves'] ?? 0)),
            'video_views' => max(0, (int) ($metrics['video_views'] ?? 0)),
        ]);
    }

    public function getWorkspaceAnalytics(
        int $workspaceId,
        string $startDate,
        string $endDate,
        ?string $platform = null
    ): array {
        $platformFilter = ($platform !== null && $platform !== '' && $platform !== 'all') ? $platform : null;

        $dailyRows = $this->fetchDailyChannelRows($workspaceId, $startDate, $endDate, $platformFilter);
        $postRows = $this->fetchPublishedPostRows($workspaceId, $startDate, $endDate, $platformFilter);
        $internalHealth = $this->fetchInternalHealth($workspaceId);

        // Build per-channel latest/earliest followers and per-platform aggregates
        $channelFollowersLatest = [];
        $channelFollowersEarliest = [];
        $channelPlatform = [];
        $platformBreakdown = [];
        $dailyByDate = [];

        foreach ($dailyRows as $row) {
            $cid = (int) $row['channel_id'];
            $plat = (string) $row['platform'];
            $date = (string) $row['metric_date'];
            $followers = (int) $row['followers_count'];
            $impressions = (int) $row['impressions'];
            $reach = (int) $row['reach'];

            $channelPlatform[$cid] = $plat;
            if (!isset($channelFollowersEarliest[$cid])) {
                $channelFollowersEarliest[$cid] = $followers;
            }
            $channelFollowersLatest[$cid] = $followers;

            if (!isset($platformBreakdown[$plat])) {
                $platformBreakdown[$plat] = [
                    'platform' => $plat,
                    'followers' => 0,
                    'impressions' => 0,
                    'reach' => 0,
                    'interactions' => 0,
                    'posts_published' => 0,
                ];
            }
            $platformBreakdown[$plat]['impressions'] += $impressions;
            $platformBreakdown[$plat]['reach'] += $reach;

            if (!isset($dailyByDate[$date])) {
                $dailyByDate[$date] = [
                    'channel_followers' => [],
                    'impressions' => 0,
                    'reach' => 0,
                    'interactions' => 0,
                ];
            }
            $dailyByDate[$date]['channel_followers'][$cid] = $followers;
            $dailyByDate[$date]['impressions'] += $impressions;
            $dailyByDate[$date]['reach'] += $reach;
        }

        foreach ($channelFollowersLatest as $cid => $latestFollowers) {
            $plat = $channelPlatform[$cid];
            $platformBreakdown[$plat]['followers'] += $latestFollowers;
        }

        $totalInteractions = 0;
        $totalPostImpressions = 0;
        $totalPostReach = 0;
        $topPosts = [];

        foreach ($postRows as $row) {
            $plat = (string) $row['platform'];
            $impressions = (int) $row['impressions'];
            $reach = (int) $row['reach'];
            $likes = (int) $row['likes'];
            $comments = (int) $row['comments'];
            $shares = (int) $row['shares'];
            $saves = (int) $row['saves'];
            $videoViews = (int) $row['video_views'];
            $interactions = $likes + $comments + $shares + $saves;

            if (!isset($platformBreakdown[$plat])) {
                $platformBreakdown[$plat] = [
                    'platform' => $plat,
                    'followers' => 0,
                    'impressions' => 0,
                    'reach' => 0,
                    'interactions' => 0,
                    'posts_published' => 0,
                ];
            }
            $platformBreakdown[$plat]['interactions'] += $interactions;
            $platformBreakdown[$plat]['posts_published']++;

            $totalInteractions += $interactions;
            $totalPostImpressions += $impressions;
            $totalPostReach += $reach;

            $pubDate = substr((string) $row['published_at'], 0, 10);
            if ($pubDate !== '') {
                if (!isset($dailyByDate[$pubDate])) {
                    $dailyByDate[$pubDate] = [
                        'channel_followers' => [],
                        'impressions' => 0,
                        'reach' => 0,
                        'interactions' => 0,
                    ];
                }
                $dailyByDate[$pubDate]['interactions'] += $interactions;
            }

            $engagementRate = $reach > 0
                ? round(($interactions / $reach) * 100, 2)
                : 0.0;

            $caption = trim((string) (!empty($row['custom_caption']) ? $row['custom_caption'] : ($row['base_caption'] ?? '')));
            $topPosts[] = [
                'post_id' => (int) $row['post_id'],
                'post_target_id' => (int) $row['post_target_id'],
                'title' => $row['title'],
                'caption' => mb_strlen($caption) > 100 ? mb_substr($caption, 0, 97) . '...' : $caption,
                'platform' => $plat,
                'account_name' => $row['account_name'],
                'format_type' => $row['format_type'],
                'published_at' => $row['published_at'],
                'impressions' => $impressions,
                'reach' => $reach,
                'likes' => $likes,
                'comments' => $comments,
                'shares' => $shares,
                'saves' => $saves,
                'video_views' => $videoViews,
                'interactions' => $interactions,
                'engagement_rate' => $engagementRate,
                'thumbnail_url' => $row['thumbnail_url'],
            ];
        }

        usort($topPosts, static function (array $a, array $b): int {
            $cmp = $b['interactions'] <=> $a['interactions'];
            return $cmp !== 0 ? $cmp : ($b['impressions'] <=> $a['impressions']);
        });

        // Build continuous daily time series from startDate to endDate
        $timeSeries = $this->buildContinuousTimeSeries($startDate, $endDate, $dailyByDate);

        $totalFollowers = array_sum($channelFollowersLatest);
        $earliestFollowers = array_sum($channelFollowersEarliest);
        $followersDelta = $totalFollowers - $earliestFollowers;

        $totalAccountImpressions = array_sum(array_column($platformBreakdown, 'impressions'));
        $totalAccountReach = array_sum(array_column($platformBreakdown, 'reach'));
        $effectiveImpressions = $totalAccountImpressions > 0 ? $totalAccountImpressions : $totalPostImpressions;
        $effectiveReach = $totalAccountReach > 0 ? $totalAccountReach : $totalPostReach;

        $engagementRate = $effectiveReach > 0
            ? round(($totalInteractions / $effectiveReach) * 100, 2)
            : ($totalFollowers > 0 ? round(($totalInteractions / $totalFollowers) * 100, 2) : 0.0);

        return [
            'range' => [
                'start' => $startDate,
                'end' => $endDate,
                'platform' => $platformFilter ?? 'all',
            ],
            'summary' => [
                'followers' => $totalFollowers,
                'followers_delta' => $followersDelta,
                'impressions' => $effectiveImpressions,
                'reach' => $effectiveReach,
                'interactions' => $totalInteractions,
                'posts_published' => count($postRows),
                'engagement_rate' => $engagementRate,
            ],
            'platform_breakdown' => array_values($platformBreakdown),
            'time_series' => $timeSeries,
            'top_posts' => $topPosts,
            'internal_health' => $internalHealth,
        ];
    }

    private function fetchDailyChannelRows(
        int $workspaceId,
        string $startDate,
        string $endDate,
        ?string $platform
    ): array {
        $sql = 'SELECT cdm.channel_id, cc.platform, cdm.metric_date,
                       cdm.followers_count, cdm.impressions, cdm.reach, cdm.profile_views
                FROM channel_daily_metrics cdm
                INNER JOIN channel_connections cc ON cc.id = cdm.channel_id
                WHERE cc.workspace_id = :workspace_id
                  AND cdm.metric_date BETWEEN :start_date AND :end_date';
        $params = [
            'workspace_id' => $workspaceId,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ];

        if ($platform !== null) {
            $sql .= ' AND cc.platform = :platform';
            $params['platform'] = $platform;
        }

        $sql .= ' ORDER BY cdm.metric_date ASC, cdm.channel_id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private function fetchPublishedPostRows(
        int $workspaceId,
        string $startDate,
        string $endDate,
        ?string $platform
    ): array {
        $sql = "SELECT p.id AS post_id, p.title, p.base_caption,
                       pt.id AS post_target_id, pt.format_type, pt.custom_caption, pt.published_at,
                       cc.platform, cc.account_name,
                       COALESCE(pm.impressions, 0) AS impressions,
                       COALESCE(pm.reach, 0) AS reach,
                       COALESCE(pm.likes, 0) AS likes,
                       COALESCE(pm.comments, 0) AS comments,
                       COALESCE(pm.shares, 0) AS shares,
                       COALESCE(pm.saves, 0) AS saves,
                       COALESCE(pm.video_views, 0) AS video_views,
                       (SELECT COALESCE(ma.cover_image_path, ma.file_path)
                        FROM media_assets ma
                        WHERE ma.post_id = p.id
                        ORDER BY ma.sort_order ASC, ma.id ASC
                        LIMIT 1) AS thumbnail_url
                FROM post_targets pt
                INNER JOIN posts p ON p.id = pt.post_id
                INNER JOIN channel_connections cc ON cc.id = pt.channel_id
                LEFT JOIN post_metrics pm ON pm.post_target_id = pt.id
                WHERE p.workspace_id = :workspace_id
                  AND pt.publish_status = 'published'
                  AND pt.published_at IS NOT NULL
                  AND DATE(pt.published_at) BETWEEN :start_date AND :end_date";

        $params = [
            'workspace_id' => $workspaceId,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ];

        if ($platform !== null) {
            $sql .= ' AND cc.platform = :platform';
            $params['platform'] = $platform;
        }

        $sql .= ' ORDER BY pt.published_at DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private function fetchInternalHealth(int $workspaceId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT status, COUNT(*) AS cnt
             FROM posts
             WHERE workspace_id = :workspace_id
             GROUP BY status'
        );
        $stmt->execute(['workspace_id' => $workspaceId]);

        $byStatus = [
            'draft' => 0,
            'unscheduled' => 0,
            'pending_approval' => 0,
            'approved' => 0,
            'scheduled' => 0,
            'published' => 0,
            'failed' => 0,
        ];
        foreach ($stmt->fetchAll() as $row) {
            $byStatus[(string) $row['status']] = (int) $row['cnt'];
        }

        return ['by_status' => $byStatus];
    }

    private function buildContinuousTimeSeries(string $startDate, string $endDate, array $dailyByDate): array
    {
        $start = new DateTimeImmutable($startDate);
        $end = (new DateTimeImmutable($endDate))->add(new DateInterval('P1D'));
        $period = new DatePeriod($start, new DateInterval('P1D'), $end);

        $lastKnownFollowersByChannel = [];
        $series = [];

        foreach ($period as $dt) {
            $date = $dt->format('Y-m-d');
            $day = $dailyByDate[$date] ?? null;
            if ($day !== null) {
                foreach ($day['channel_followers'] as $cid => $count) {
                    $lastKnownFollowersByChannel[$cid] = $count;
                }
            }

            $series[] = [
                'date' => $date,
                'followers' => array_sum($lastKnownFollowersByChannel),
                'impressions' => $day !== null ? (int) $day['impressions'] : 0,
                'reach' => $day !== null ? (int) $day['reach'] : 0,
                'interactions' => $day !== null ? (int) $day['interactions'] : 0,
            ];
        }

        return $series;
    }
}
