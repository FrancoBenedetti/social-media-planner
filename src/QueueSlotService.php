<?php
declare(strict_types=1);

namespace App;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/**
 * Manages recurring weekly posting queue slots per channel and finds the next open slot.
 */
final class QueueSlotService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function listSlots(int $channelId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, channel_id, day_of_week, TIME_FORMAT(time_local, "%H:%i") AS time_local, is_active
             FROM channel_queue_slots
             WHERE channel_id = :cid AND is_active = 1
             ORDER BY day_of_week ASC, time_local ASC'
        );
        $stmt->execute(['cid' => $channelId]);
        return $stmt->fetchAll();
    }

    public function saveSlots(int $channelId, array $slots): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM channel_queue_slots WHERE channel_id = :cid')
                ->execute(['cid' => $channelId]);

            $insert = $this->pdo->prepare(
                'INSERT INTO channel_queue_slots (channel_id, day_of_week, time_local, is_active)
                 VALUES (:cid, :dow, :time_local, 1)'
            );

            foreach ($slots as $slot) {
                $dow = (int) ($slot['day_of_week'] ?? -1);
                $time = trim((string) ($slot['time_local'] ?? ''));
                if ($dow < 0 || $dow > 6 || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time)) {
                    throw new InvalidArgumentException('Invalid queue slot day_of_week or time_local.');
                }
                if (strlen($time) === 5) {
                    $time .= ':00';
                }
                $insert->execute([
                    'cid' => $channelId,
                    'dow' => $dow,
                    'time_local' => $time,
                ]);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function findNextAvailableSlot(
        int $channelId,
        string $workspaceTimezone = 'UTC',
        ?DateTimeImmutable $nowUtc = null
    ): ?string {
        $slots = $this->listSlots($channelId);
        if ($slots === []) {
            return null;
        }

        $tz = new DateTimeZone($workspaceTimezone ?: 'UTC');
        $utcTz = new DateTimeZone('UTC');
        $now = ($nowUtc ?? new DateTimeImmutable('now', $utcTz))->setTimezone($tz);

        $slotsByDow = [];
        foreach ($slots as $slot) {
            $slotsByDow[(int) $slot['day_of_week']][] = (string) $slot['time_local'];
        }

        // Fetch existing occupied scheduled_at times for this channel
        $stmt = $this->pdo->prepare(
            "SELECT scheduled_at
             FROM post_targets
             WHERE channel_id = :cid
               AND publish_status IN ('queued', 'processing', 'published')
               AND scheduled_at >= :min_utc"
        );
        $stmt->execute([
            'cid' => $channelId,
            'min_utc' => $now->setTimezone($utcTz)->format('Y-m-d H:i:s'),
        ]);
        $occupied = [];
        foreach ($stmt->fetchAll() as $row) {
            $occupied[substr((string) $row['scheduled_at'], 0, 16)] = true;
        }

        $baseDate = $now->setTime(0, 0, 0);
        for ($dayOffset = 0; $dayOffset < 60; $dayOffset++) {
            $candidateDay = $baseDate->add(new DateInterval("P{$dayOffset}D"));
            $dow = (int) $candidateDay->format('w'); // 0=Sun .. 6=Sat
            if (!isset($slotsByDow[$dow])) {
                continue;
            }
            foreach ($slotsByDow[$dow] as $timeHm) {
                [$hh, $mm] = array_map('intval', explode(':', $timeHm));
                $candidateLocal = $candidateDay->setTime($hh, $mm, 0);
                if ($candidateLocal <= $now) {
                    continue;
                }
                $candidateUtc = $candidateLocal->setTimezone($utcTz);
                $key = $candidateUtc->format('Y-m-d H:i');
                if (!isset($occupied[$key])) {
                    return $candidateUtc->format('Y-m-d H:i:s');
                }
            }
        }

        return null;
    }
}
