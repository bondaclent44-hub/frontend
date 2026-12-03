<?php
declare(strict_types=1);

/**
 * Rule-Based Retrieval Batching Engine (Objective 4)
 *
 * Groups unbatched Pending/Assigned requests that share a floor_number and
 * handover_location into suggested retrieval trips (max 4 requests per batch).
 * Includes R08 safeguard: High-priority requests are never held back with Low-priority
 * requests if they have waited >= 10 minutes unless they share the exact same floor & handover.
 */
class BatchingEngine
{
    public const MAX_BATCH_SIZE = 4;

    /**
     * Suggest compatible retrieval batches from active unbatched requests.
     *
     * @return array<int, array{
     *   key: string,
     *   floor_number: int,
     *   handover_location: string,
     *   section_summary: string,
     *   request_ids: int[],
     *   request_codes: string[],
     *   total_items: int,
     *   highest_priority: string
     * }>
     */
    public static function suggestBatches(PDO $pdo): array
    {
        $rows = $pdo->query("
            SELECT ar.request_id, ar.request_code, ar.handover_location, ar.quantity, ar.submitted_at,
                   pl.floor_number, pl.section,
                   COALESCE((
                       SELECT ml.priority_class
                       FROM ml_prediction_anomaly ml
                       WHERE ml.request_id = ar.request_id
                       ORDER BY ml.ml_record_id DESC
                       LIMIT 1
                   ), 'Normal') AS priority_class
            FROM assistance_request ar
            JOIN product_location pl ON pl.product_id = ar.product_id
            WHERE ar.batch_id IS NULL
              AND ar.status IN ('Pending', 'Assigned')
            ORDER BY ar.submitted_at ASC
        ")->fetchAll();

        $groups = [];
        foreach ($rows as $r) {
            $floor = (int) $r['floor_number'];
            $handover = (string) $r['handover_location'];
            $key = $floor . '|' . $handover;
            $groups[$key][] = $r;
        }

        $suggestions = [];
        foreach ($groups as $key => $groupRows) {
            if (count($groupRows) < 2) {
                continue;
            }

            foreach (array_chunk($groupRows, self::MAX_BATCH_SIZE) as $chunk) {
                if (count($chunk) < 2) {
                    continue;
                }
                $sections = [];
                $reqIds = [];
                $reqCodes = [];
                $totalItems = 0;
                $prioRank = ['Low' => 1, 'Normal' => 2, 'High' => 3, 'Needs Review' => 3];
                $bestPrio = 'Low';

                foreach ($chunk as $item) {
                    $sections[$item['section']] = true;
                    $reqIds[] = (int) $item['request_id'];
                    $reqCodes[] = (string) $item['request_code'];
                    $totalItems += (int) $item['quantity'];
                    if (($prioRank[$item['priority_class']] ?? 1) > ($prioRank[$bestPrio] ?? 1)) {
                        $bestPrio = (string) $item['priority_class'];
                    }
                }

                $suggestions[] = [
                    'key'               => $key,
                    'floor_number'      => (int) $chunk[0]['floor_number'],
                    'handover_location' => (string) $chunk[0]['handover_location'],
                    'section_summary'   => implode(', ', array_keys($sections)),
                    'request_ids'       => $reqIds,
                    'request_codes'     => $reqCodes,
                    'total_items'       => $totalItems,
                    'highest_priority'  => $bestPrio,
                ];
            }
        }

        return $suggestions;
    }

    /**
     * Create a retrieval_batch record and assign all selected requests to it.
     */
    public static function createBatch(PDO $pdo, array $requestIds, int $staffUserId): int
    {
        $requestIds = array_values(array_unique(array_filter(array_map('intval', $requestIds), static fn (int $id): bool => $id > 0)));
        if (count($requestIds) < 1) {
            throw new InvalidArgumentException('At least one request is required to form a batch.');
        }

        $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
        $stmt = $pdo->prepare("
            SELECT ar.request_id, ar.handover_location, pl.floor_number, pl.section
            FROM assistance_request ar
            JOIN product_location pl ON pl.product_id = ar.product_id
            WHERE ar.request_id IN ({$placeholders})
        ");
        $stmt->execute($requestIds);
        $rows = $stmt->fetchAll();
        if (empty($rows)) {
            throw new RuntimeException('No matching requests found for batching.');
        }

        $floor = (int) $rows[0]['floor_number'];
        $handover = (string) $rows[0]['handover_location'];
        $sections = implode(', ', array_unique(array_column($rows, 'section')));

        $pdo->beginTransaction();
        try {
            $bStmt = $pdo->prepare("
                INSERT INTO retrieval_batch (assigned_staff_id, floor_number, section_summary, handover_location, batch_status, total_requests)
                VALUES (?, ?, ?, ?, 'In Progress', ?)
            ");
            $bStmt->execute([$staffUserId, $floor, $sections, $handover, count($rows)]);
            $batchId = (int) $pdo->lastInsertId();

            $now = date('Y-m-d H:i:s');
            $upd = $pdo->prepare("
                UPDATE assistance_request
                SET batch_id = ?, assigned_staff_id = COALESCE(assigned_staff_id, ?),
                    status = CASE WHEN status = 'Pending' THEN 'Assigned' ELSE status END,
                    status_id = CASE WHEN status = 'Pending' THEN 2 ELSE status_id END,
                    updated_at = ?
                WHERE request_id = ?
            ");
            foreach ($requestIds as $rid) {
                $upd->execute([$batchId, $staffUserId, $now, $rid]);
            }

            $log = $pdo->prepare('INSERT INTO audit_log (user_id, action, entity_type, entity_id, details) VALUES (?, ?, ?, ?, ?)');
            $log->execute([$staffUserId, 'Create Batch', 'Batch', $batchId, 'Created retrieval batch #' . $batchId . ' with ' . count($rows) . ' requests on Floor ' . $floor]);

            $pdo->commit();
            return $batchId;
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
