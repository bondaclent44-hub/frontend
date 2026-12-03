<?php
declare(strict_types=1);

/**
 * Rule-Based Request Validation Engine (Objective 3)
 *
 * Enforces deterministic business rules before a request enters the queue:
 *  1. Product availability & stock sufficiency
 *  2. Quantity limits (per-item max 10, per-request max 20)
 *  3. Duplicate submission detection (same kiosk + same products within 120s)
 *  4. Cooldown interval (30s between submissions from the same kiosk)
 *  5. Active-request cap (max 3 non-terminal requests per kiosk session)
 *  6. Request throttling (max 5 submissions per 10 minutes per kiosk)
 *
 * Ethical safeguard: Every rejection returns a plain-language reason and allows
 * the customer to fall back to "Ask Staff for Help" (staff-assisted request).
 */
class ValidationEngine
{
    public const MAX_QTY_PER_ITEM = 10;
    public const MAX_TOTAL_ITEMS = 20;
    public const DUPLICATE_WINDOW_SECONDS = 120;
    public const COOLDOWN_SECONDS = 30;
    public const MAX_ACTIVE_REQUESTS_PER_KIOSK = 3;
    public const THROTTLE_WINDOW_SECONDS = 600;
    public const THROTTLE_MAX_SUBMISSIONS = 5;

    /**
     * Validate an incoming assistance request against all deterministic rules.
     *
     * @param PDO    $pdo
     * @param string $kioskId
     * @param array  $items List of ['product_id' => int, 'quantity' => int, ...]
     * @param int    $servicePointId
     * @param bool   $isStaffAssisted Staff-assisted requests bypass kiosk rate/cooldown caps
     * @return array{ok: bool, rule: ?string, message: string}
     */
    public static function validate(
        PDO $pdo,
        string $kioskId,
        array $items,
        int $servicePointId,
        bool $isStaffAssisted = false
    ): array {
        if (empty($items)) {
            return [
                'ok'      => false,
                'rule'    => 'empty_basket',
                'message' => 'Your basket is empty. Please add at least one product before submitting.',
            ];
        }

        // 1 & 2. Product availability, stock sufficiency, and quantity limits
        $totalQty = 0;
        $productIds = [];
        $prodStmt = $pdo->prepare('SELECT product_id, product_name, stock_quantity, availability_status, is_active FROM product_location WHERE product_id = ?');

        foreach ($items as $item) {
            $pid = (int) ($item['product_id'] ?? 0);
            $qty = (int) ($item['quantity'] ?? 0);
            if ($pid <= 0 || $qty <= 0) {
                return [
                    'ok'      => false,
                    'rule'    => 'invalid_quantity',
                    'message' => 'Each selected item must have a quantity of at least 1.',
                ];
            }
            if ($qty > self::MAX_QTY_PER_ITEM) {
                return [
                    'ok'      => false,
                    'rule'    => 'quantity_limit_item',
                    'message' => 'You can request up to ' . self::MAX_QTY_PER_ITEM . ' units per item at the kiosk. Please ask a staff member for larger quantities.',
                ];
            }

            $prodStmt->execute([$pid]);
            $product = $prodStmt->fetch();
            if (!$product || (int) $product['is_active'] !== 1) {
                return [
                    'ok'      => false,
                    'rule'    => 'product_unavailable',
                    'message' => 'One of the selected items is no longer available in the catalog.',
                ];
            }
            if ($product['availability_status'] === 'Out of Stock' || (int) $product['stock_quantity'] <= 0) {
                return [
                    'ok'      => false,
                    'rule'    => 'out_of_stock',
                    'message' => "{$product['product_name']} is currently out of stock. You can ask a staff member to check the stockroom.",
                ];
            }
            if ($qty > (int) $product['stock_quantity']) {
                return [
                    'ok'      => false,
                    'rule'    => 'insufficient_stock',
                    'message' => "Only {$product['stock_quantity']} unit(s) of {$product['product_name']} are currently in stock.",
                ];
            }

            $totalQty += $qty;
            $productIds[] = $pid;
        }

        if ($totalQty > self::MAX_TOTAL_ITEMS) {
            return [
                'ok'      => false,
                'rule'    => 'quantity_limit_total',
                'message' => 'A kiosk request can include up to ' . self::MAX_TOTAL_ITEMS . ' total items. Please ask a staff member for assistance with larger orders.',
            ];
        }

        // Staff-assisted requests bypass kiosk session caps/throttling
        if ($isStaffAssisted) {
            return ['ok' => true, 'rule' => null, 'message' => 'Valid'];
        }

        // 3. Active-request cap per kiosk session
        $activeStmt = $pdo->prepare("
            SELECT COUNT(*) FROM assistance_request
            WHERE kiosk_id = ? AND status NOT IN ('Delivered', 'Cancelled')
        ");
        $activeStmt->execute([$kioskId]);
        $activeCount = (int) $activeStmt->fetchColumn();
        if ($activeCount >= self::MAX_ACTIVE_REQUESTS_PER_KIOSK) {
            return [
                'ok'      => false,
                'rule'    => 'active_request_cap',
                'message' => 'You already have ' . self::MAX_ACTIVE_REQUESTS_PER_KIOSK . ' active requests in progress. Please wait for one to be delivered or ask a staff member for help.',
            ];
        }

        // 4. Cooldown interval (last submission from same kiosk)
        $lastStmt = $pdo->prepare('
            SELECT request_id, submitted_at FROM assistance_request
            WHERE kiosk_id = ?
            ORDER BY submitted_at DESC, request_id DESC
            LIMIT 1
        ');
        $lastStmt->execute([$kioskId]);
        $lastReq = $lastStmt->fetch();
        if ($lastReq) {
            $elapsed = time() - strtotime((string) $lastReq['submitted_at']);
            if ($elapsed >= 0 && $elapsed < self::COOLDOWN_SECONDS) {
                $wait = self::COOLDOWN_SECONDS - $elapsed;
                return [
                    'ok'      => false,
                    'rule'    => 'cooldown_active',
                    'message' => "Please wait {$wait} second(s) before submitting another request, or ask a staff member for immediate help.",
                ];
            }
        }

        // 5. Request throttling within window
        $windowStart = date('Y-m-d H:i:s', time() - self::THROTTLE_WINDOW_SECONDS);
        $throttleStmt = $pdo->prepare('
            SELECT COUNT(*) FROM assistance_request
            WHERE kiosk_id = ? AND submitted_at >= ?
        ');
        $throttleStmt->execute([$kioskId, $windowStart]);
        if ((int) $throttleStmt->fetchColumn() >= self::THROTTLE_MAX_SUBMISSIONS) {
            return [
                'ok'      => false,
                'rule'    => 'rate_limited',
                'message' => 'Too many requests were submitted in a short time. Please wait a few minutes or ask a staff member for help.',
            ];
        }

        // 6. Duplicate detection (same product set + same handover point within duplicate window)
        sort($productIds);
        $dupWindow = date('Y-m-d H:i:s', time() - self::DUPLICATE_WINDOW_SECONDS);
        $recentStmt = $pdo->prepare("
            SELECT request_id FROM assistance_request
            WHERE kiosk_id = ? AND service_point_id = ? AND submitted_at >= ? AND status != 'Cancelled'
        ");
        $recentStmt->execute([$kioskId, $servicePointId, $dupWindow]);
        $itemStmt = $pdo->prepare('SELECT product_id FROM request_item WHERE request_id = ? ORDER BY product_id ASC');
        foreach ($recentStmt->fetchAll() as $rec) {
            $itemStmt->execute([(int) $rec['request_id']]);
            $recPids = array_map('intval', $itemStmt->fetchAll(PDO::FETCH_COLUMN));
            if ($recPids === $productIds) {
                return [
                    'ok'      => false,
                    'rule'    => 'duplicate_request',
                    'message' => 'A matching request for these items was already submitted moments ago. Check "Active Requests" or ask staff for help.',
                ];
            }
        }

        return ['ok' => true, 'rule' => null, 'message' => 'Valid'];
    }
}
