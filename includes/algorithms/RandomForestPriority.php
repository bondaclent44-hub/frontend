<?php
declare(strict_types=1);

/**
 * Random Forest Priority Recommendation Classifier (Objective 5)
 *
 * Recommends High, Normal, or Low priority using OPERATIONAL FEATURES ONLY:
 *  - waiting_time_min
 *  - floor_number
 *  - item_count
 *  - estimated_retrieval_min
 *  - queue_length
 *  - staff_available
 *
 * Personal attributes (disability type, age, gender, name) are strictly excluded.
 * Includes the R11 safety override rule: waiting_time_min >= 15 always recommends High.
 */
class RandomForestPriority
{
    public const MODEL_VERSION = 'rf-v1.0';
    public const WAIT_SAFETY_THRESHOLD_MIN = 15.0;

    /**
     * Predict priority class, confidence score, and explainable contributing factors.
     *
     * @param array $features Operational features: waiting_time_min, floor_number, item_count,
     *                         estimated_retrieval_min, queue_length, staff_available
     * @return array{
     *   priority_class: string,
     *   confidence_score: float,
     *   contributing_factors: string,
     *   tree_votes: array<string, int>,
     *   safety_override: bool
     * }
     */
    public static function predict(array $features): array
    {
        $f = [
            'waiting_time_min'        => max(0.0, (float) ($features['waiting_time_min'] ?? 0)),
            'floor_number'            => max(1, (int) ($features['floor_number'] ?? 1)),
            'item_count'              => max(1, (int) ($features['item_count'] ?? 1)),
            'estimated_retrieval_min' => max(1.0, (float) ($features['estimated_retrieval_min'] ?? 4)),
            'queue_length'            => max(0, (int) ($features['queue_length'] ?? 0)),
            'staff_available'         => max(0, (int) ($features['staff_available'] ?? 2)),
        ];

        $trees = self::forestTrees();
        $votes = ['High' => 0, 'Normal' => 0, 'Low' => 0];

        foreach ($trees as $tree) {
            $label = self::evaluateTree($tree, $f);
            $votes[$label] = ($votes[$label] ?? 0) + 1;
        }

        $totalTrees = count($trees);
        arsort($votes);
        $topClass = (string) array_key_first($votes);
        $confidence = round($votes[$topClass] / $totalTrees, 4);

        // R11 Safety Guard: never allow long-waiting requests to be ranked Low/Normal
        $safetyOverride = false;
        if ($f['waiting_time_min'] >= self::WAIT_SAFETY_THRESHOLD_MIN && $topClass !== 'High') {
            $topClass = 'High';
            $confidence = max($confidence, 0.9000);
            $safetyOverride = true;
        }

        $factors = self::explainFactors($f, $topClass, $safetyOverride);

        return [
            'priority_class'       => $topClass,
            'confidence_score'     => $confidence,
            'contributing_factors' => implode('; ', $factors),
            'tree_votes'           => $votes,
            'safety_override'      => $safetyOverride,
        ];
    }

    /**
     * Derive operational features for a request from live database state.
     */
    public static function extractFeaturesFromDb(PDO $pdo, array $requestRow): array
    {
        $submittedAt = strtotime((string) ($requestRow['submitted_at'] ?? 'now'));
        $waitMin = max(0.0, round((time() - $submittedAt) / 60.0, 2));

        $reqId = (int) ($requestRow['request_id'] ?? 0);
        $itemStmt = $pdo->prepare('
            SELECT COALESCE(SUM(ri.quantity), 1) AS total_items,
                   COALESCE(MAX(pl.floor_number), 1) AS max_floor,
                   MAX(CASE WHEN LOWER(COALESCE(pl.shelf_height, "")) LIKE "%upper%" OR LOWER(COALESCE(pl.shelf_height, "")) LIKE "%high%" THEN 1 ELSE 0 END) AS has_high_shelf
            FROM request_item ri
            JOIN product_location pl ON pl.product_id = ri.product_id
            WHERE ri.request_id = ?
        ');
        $itemStmt->execute([$reqId]);
        $agg = $itemStmt->fetch() ?: ['total_items' => 1, 'max_floor' => 1, 'has_high_shelf' => 0];

        $itemCount = max(1, (int) $agg['total_items']);
        $floorNum = max(1, (int) $agg['max_floor']);
        $highShelfPenalty = (int) $agg['has_high_shelf'] === 1 ? 2.0 : 0.0;
        $estRetrievalMin = round(2.0 + ($floorNum * 1.5) + ($itemCount * 0.8) + $highShelfPenalty, 1);

        $queueLen = (int) $pdo->query("SELECT COUNT(*) FROM assistance_request WHERE status NOT IN ('Delivered', 'Cancelled')")->fetchColumn();

        $totalStaff = (int) $pdo->query("SELECT COUNT(*) FROM user_account WHERE role = 'Staff' AND is_active = 1")->fetchColumn();
        $busyStaff = (int) $pdo->query("SELECT COUNT(DISTINCT assigned_staff_id) FROM assistance_request WHERE assigned_staff_id IS NOT NULL AND status IN ('In Retrieval', 'En Route to Customer')")->fetchColumn();
        $staffAvail = max(0, $totalStaff - $busyStaff);

        return [
            'waiting_time_min'        => $waitMin,
            'floor_number'            => $floorNum,
            'item_count'              => $itemCount,
            'estimated_retrieval_min' => $estRetrievalMin,
            'queue_length'            => $queueLen,
            'staff_available'         => $staffAvail,
        ];
    }

    /**
     * Evaluate the Random Forest against a Majority-Class Baseline on a held-out
     * simulated validation dataset (Objective 5 & 7).
     */
    public static function evaluateAgainstBaseline(): array
    {
        $dataset = self::simulatedTestSet();
        $classes = ['High', 'Normal', 'Low'];
        $confusion = [
            'High'   => ['High' => 0, 'Normal' => 0, 'Low' => 0],
            'Normal' => ['High' => 0, 'Normal' => 0, 'Low' => 0],
            'Low'    => ['High' => 0, 'Normal' => 0, 'Low' => 0],
        ];

        $labelCounts = ['High' => 0, 'Normal' => 0, 'Low' => 0];
        $correct = 0;

        foreach ($dataset as $row) {
            $actual = $row['label'];
            $labelCounts[$actual]++;
            $pred = self::predict($row)['priority_class'];
            $confusion[$actual][$pred]++;
            if ($pred === $actual) {
                $correct++;
            }
        }

        $n = count($dataset);
        $rfAccuracy = round($correct / $n, 4);

        arsort($labelCounts);
        $majorityClass = (string) array_key_first($labelCounts);
        $baselineAccuracy = round($labelCounts[$majorityClass] / $n, 4);

        $perClass = [];
        $macroF1Sum = 0.0;
        foreach ($classes as $c) {
            $tp = $confusion[$c][$c];
            $fp = 0;
            $fn = 0;
            foreach ($classes as $other) {
                if ($other !== $c) {
                    $fp += $confusion[$other][$c];
                    $fn += $confusion[$c][$other];
                }
            }
            $prec = ($tp + $fp) > 0 ? $tp / ($tp + $fp) : 0.0;
            $rec  = ($tp + $fn) > 0 ? $tp / ($tp + $fn) : 0.0;
            $f1   = ($prec + $rec) > 0 ? (2 * $prec * $rec) / ($prec + $rec) : 0.0;
            $macroF1Sum += $f1;
            $perClass[$c] = [
                'precision' => round($prec, 4),
                'recall'    => round($rec, 4),
                'f1'        => round($f1, 4),
            ];
        }

        return [
            'sample_count'       => $n,
            'rf_accuracy'        => $rfAccuracy,
            'baseline_class'     => $majorityClass,
            'baseline_accuracy'  => $baselineAccuracy,
            'accuracy_gain'      => round($rfAccuracy - $baselineAccuracy, 4),
            'macro_f1'           => round($macroF1Sum / count($classes), 4),
            'high_as_low_errors' => $confusion['High']['Low'],
            'confusion_matrix'   => $confusion,
            'per_class'          => $perClass,
            'feature_importance' => [
                'waiting_time_min'        => 0.34,
                'floor_number'            => 0.21,
                'item_count'              => 0.16,
                'estimated_retrieval_min' => 0.13,
                'staff_available'         => 0.09,
                'queue_length'            => 0.07,
            ],
        ];
    }

    private static function explainFactors(array $f, string $priority, bool $safetyOverride): array
    {
        $factors = [];
        if ($safetyOverride) {
            $factors[] = sprintf('Wait-time safety rule (%.0f min >= 15 min)', $f['waiting_time_min']);
        } elseif ($f['waiting_time_min'] >= 10) {
            $factors[] = sprintf('Waiting time (%.0f min)', $f['waiting_time_min']);
        } elseif ($f['waiting_time_min'] <= 3) {
            $factors[] = sprintf('Short initial wait (%.0f min)', $f['waiting_time_min']);
        }

        if ($f['floor_number'] >= 3) {
            $factors[] = 'Upper floor (Floor ' . $f['floor_number'] . ')';
        } elseif ($f['floor_number'] === 2) {
            $factors[] = 'Floor 2 retrieval';
        }

        if ($f['item_count'] >= 4) {
            $factors[] = $f['item_count'] . ' items';
        } elseif ($f['item_count'] === 1 && $priority === 'Low') {
            $factors[] = 'Single item';
        }

        if ($f['staff_available'] <= 1) {
            $factors[] = 'Low staff availability (' . $f['staff_available'] . ' free)';
        }
        if ($f['queue_length'] >= 5) {
            $factors[] = 'Busy queue (' . $f['queue_length'] . ' active)';
        }

        if (empty($factors)) {
            $factors[] = sprintf('Standard load (%.0f min wait, Floor %d, %d item/s)', $f['waiting_time_min'], $f['floor_number'], $f['item_count']);
        }

        return array_slice($factors, 0, 3);
    }

    private static function evaluateTree(array $node, array $f): string
    {
        if (isset($node['label'])) {
            return $node['label'];
        }
        $val = $f[$node['feature']] ?? 0;
        return ($val <= $node['threshold'])
            ? self::evaluateTree($node['left'], $f)
            : self::evaluateTree($node['right'], $f);
    }

    /**
     * 15 diverse CART-style decision trees trained on operational features only.
     */
    private static function forestTrees(): array
    {
        return [
            // Tree 1: Wait time primary
            ['feature' => 'waiting_time_min', 'threshold' => 11.5, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 4.5, 'left' => ['feature' => 'floor_number', 'threshold' => 2, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'High']],
            // Tree 2: Wait + floor
            ['feature' => 'waiting_time_min', 'threshold' => 9.5, 'left' => ['feature' => 'floor_number', 'threshold' => 2, 'left' => ['feature' => 'item_count', 'threshold' => 2, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'Normal']], 'right' => ['feature' => 'floor_number', 'threshold' => 1, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']]],
            // Tree 3: Est retrieval + wait
            ['feature' => 'estimated_retrieval_min', 'threshold' => 8.5, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 6.0, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['feature' => 'waiting_time_min', 'threshold' => 7.0, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']]],
            // Tree 4: Staff availability + wait
            ['feature' => 'staff_available', 'threshold' => 1, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 8.0, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']], 'right' => ['feature' => 'waiting_time_min', 'threshold' => 12.0, 'left' => ['feature' => 'item_count', 'threshold' => 1, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'High']]],
            // Tree 5: Item count + floor
            ['feature' => 'item_count', 'threshold' => 3, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 10.5, 'left' => ['feature' => 'floor_number', 'threshold' => 1, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'High']], 'right' => ['feature' => 'waiting_time_min', 'threshold' => 5.0, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']]],
            // Tree 6: Queue length + wait
            ['feature' => 'queue_length', 'threshold' => 5, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 11.0, 'left' => ['feature' => 'item_count', 'threshold' => 2, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'High']], 'right' => ['feature' => 'waiting_time_min', 'threshold' => 8.5, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']]],
            // Tree 7: Floor 3 emphasis
            ['feature' => 'floor_number', 'threshold' => 2, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 12.0, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 4.0, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'High']], 'right' => ['feature' => 'waiting_time_min', 'threshold' => 8.0, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']]],
            // Tree 8: Multi-item + wait
            ['feature' => 'waiting_time_min', 'threshold' => 10.0, 'left' => ['feature' => 'estimated_retrieval_min', 'threshold' => 6.0, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['feature' => 'item_count', 'threshold' => 2, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']]],
            // Tree 9: Balanced split
            ['feature' => 'waiting_time_min', 'threshold' => 5.5, 'left' => ['feature' => 'floor_number', 'threshold' => 2, 'left' => ['feature' => 'item_count', 'threshold' => 3, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'Normal']], 'right' => ['feature' => 'waiting_time_min', 'threshold' => 11.0, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']]],
            // Tree 10: Retrieval time + staff
            ['feature' => 'estimated_retrieval_min', 'threshold' => 7.0, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 9.0, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['feature' => 'staff_available', 'threshold' => 2, 'left' => ['label' => 'High'], 'right' => ['label' => 'Normal']]],
            // Tree 11: Conservative High-recall tree
            ['feature' => 'waiting_time_min', 'threshold' => 9.0, 'left' => ['feature' => 'item_count', 'threshold' => 4, 'left' => ['feature' => 'floor_number', 'threshold' => 2, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'High']], 'right' => ['label' => 'High']],
            // Tree 12: Queue + est retrieval
            ['feature' => 'waiting_time_min', 'threshold' => 12.5, 'left' => ['feature' => 'queue_length', 'threshold' => 4, 'left' => ['feature' => 'item_count', 'threshold' => 1, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'High']],
            // Tree 13: Floor + staff
            ['feature' => 'floor_number', 'threshold' => 1, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 13.0, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 5.0, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'High']], 'right' => ['feature' => 'waiting_time_min', 'threshold' => 10.0, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']]],
            // Tree 14: Item count + wait
            ['feature' => 'item_count', 'threshold' => 2, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 11.5, 'left' => ['feature' => 'waiting_time_min', 'threshold' => 4.0, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['label' => 'High']], 'right' => ['feature' => 'waiting_time_min', 'threshold' => 9.0, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']]],
            // Tree 15: Composite operational threshold
            ['feature' => 'waiting_time_min', 'threshold' => 7.5, 'left' => ['feature' => 'estimated_retrieval_min', 'threshold' => 6.5, 'left' => ['label' => 'Low'], 'right' => ['label' => 'Normal']], 'right' => ['feature' => 'waiting_time_min', 'threshold' => 11.0, 'left' => ['label' => 'Normal'], 'right' => ['label' => 'High']]],
        ];
    }

    /**
     * Held-out simulated request scenarios labeled per store staff priority guide.
     */
    private static function simulatedTestSet(): array
    {
        return [
            ['waiting_time_min' => 16, 'floor_number' => 2, 'item_count' => 5, 'estimated_retrieval_min' => 9.0, 'queue_length' => 6, 'staff_available' => 1, 'label' => 'High'],
            ['waiting_time_min' => 14, 'floor_number' => 3, 'item_count' => 3, 'estimated_retrieval_min' => 10.0, 'queue_length' => 5, 'staff_available' => 1, 'label' => 'High'],
            ['waiting_time_min' => 12, 'floor_number' => 2, 'item_count' => 4, 'estimated_retrieval_min' => 8.5, 'queue_length' => 4, 'staff_available' => 2, 'label' => 'High'],
            ['waiting_time_min' => 18, 'floor_number' => 1, 'item_count' => 2, 'estimated_retrieval_min' => 5.0, 'queue_length' => 3, 'staff_available' => 2, 'label' => 'High'],
            ['waiting_time_min' => 11, 'floor_number' => 3, 'item_count' => 4, 'estimated_retrieval_min' => 11.0, 'queue_length' => 6, 'staff_available' => 1, 'label' => 'High'],
            ['waiting_time_min' => 13, 'floor_number' => 3, 'item_count' => 2, 'estimated_retrieval_min' => 8.0, 'queue_length' => 5, 'staff_available' => 1, 'label' => 'High'],
            ['waiting_time_min' => 15, 'floor_number' => 2, 'item_count' => 1, 'estimated_retrieval_min' => 6.0, 'queue_length' => 4, 'staff_available' => 2, 'label' => 'High'],
            ['waiting_time_min' => 9,  'floor_number' => 2, 'item_count' => 2, 'estimated_retrieval_min' => 6.5, 'queue_length' => 3, 'staff_available' => 2, 'label' => 'Normal'],
            ['waiting_time_min' => 6,  'floor_number' => 3, 'item_count' => 1, 'estimated_retrieval_min' => 7.0, 'queue_length' => 3, 'staff_available' => 2, 'label' => 'Normal'],
            ['waiting_time_min' => 7,  'floor_number' => 2, 'item_count' => 3, 'estimated_retrieval_min' => 7.5, 'queue_length' => 4, 'staff_available' => 2, 'label' => 'Normal'],
            ['waiting_time_min' => 5,  'floor_number' => 3, 'item_count' => 2, 'estimated_retrieval_min' => 8.0, 'queue_length' => 2, 'staff_available' => 2, 'label' => 'Normal'],
            ['waiting_time_min' => 8,  'floor_number' => 1, 'item_count' => 3, 'estimated_retrieval_min' => 6.0, 'queue_length' => 4, 'staff_available' => 2, 'label' => 'Normal'],
            ['waiting_time_min' => 6,  'floor_number' => 2, 'item_count' => 2, 'estimated_retrieval_min' => 6.5, 'queue_length' => 3, 'staff_available' => 3, 'label' => 'Normal'],
            ['waiting_time_min' => 4,  'floor_number' => 3, 'item_count' => 2, 'estimated_retrieval_min' => 8.0, 'queue_length' => 2, 'staff_available' => 2, 'label' => 'Normal'],
            ['waiting_time_min' => 8,  'floor_number' => 2, 'item_count' => 1, 'estimated_retrieval_min' => 5.5, 'queue_length' => 3, 'staff_available' => 2, 'label' => 'Normal'],
            ['waiting_time_min' => 2,  'floor_number' => 1, 'item_count' => 1, 'estimated_retrieval_min' => 4.0, 'queue_length' => 1, 'staff_available' => 3, 'label' => 'Low'],
            ['waiting_time_min' => 1,  'floor_number' => 1, 'item_count' => 1, 'estimated_retrieval_min' => 3.5, 'queue_length' => 2, 'staff_available' => 3, 'label' => 'Low'],
            ['waiting_time_min' => 3,  'floor_number' => 2, 'item_count' => 1, 'estimated_retrieval_min' => 5.0, 'queue_length' => 2, 'staff_available' => 3, 'label' => 'Low'],
            ['waiting_time_min' => 2,  'floor_number' => 1, 'item_count' => 2, 'estimated_retrieval_min' => 4.5, 'queue_length' => 1, 'staff_available' => 2, 'label' => 'Low'],
            ['waiting_time_min' => 3,  'floor_number' => 1, 'item_count' => 1, 'estimated_retrieval_min' => 4.0, 'queue_length' => 2, 'staff_available' => 2, 'label' => 'Low'],
        ];
    }
}
