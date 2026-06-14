<?php
/**
 * API для работы с корзиной
 * Версия: 3.4
 * ИЗМЕНЕНИЯ v3.4:
 * - FIX: releaseOrderFromSlot совместим с database.php v6.2.0
 *   (booked_sections + available_sections + status=full/active)
 * - FIX: releaseOrderFromSlot fallback — поиск слота по date+time если id не найден (1С пересоздал)
 * - FIX: cancel_order идемпотентен — повторная отмена не ломает счётчики
 * - FIX: cancel_order не вычищает чужие брони из слота
 * - FIX: update_order передаёт массив вариантов order_id в releaseOrderFromSlot
 * - FIX: минимальная сумма заказа 1500 ₽
 */

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

define('ROOT_PATH', dirname(__DIR__));

$logDir = ROOT_PATH . '/data/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}

ini_set('error_log', $logDir . '/cart_api_errors.log');

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

define('EDIT_LIMIT_SEC', 3600);
define('MIN_ORDER_AMOUNT', 1500); // ✅ Минимальная сумма заказа

try {
    $possiblePaths = [
        ROOT_PATH . '/includes/database.php',
        ROOT_PATH . '/database.php',
        __DIR__ . '/../includes/database.php',
        __DIR__ . '/../database.php',
    ];

    $databasePath = null;
    foreach ($possiblePaths as $path) {
        if (file_exists($path)) {
            $databasePath = $path;
            break;
        }
    }

    if (!$databasePath) {
        throw new Exception('Database file not found. Searched: ' . implode(', ', $possiblePaths));
    }

    require_once $databasePath;

    if (!isset($db)) {
        throw new Exception('Database not initialized after requiring: ' . $databasePath);
    }

    $sessionId = getSessionId();
    if (!$sessionId) {
        throw new Exception('Session ID not found');
    }

    error_log("[CART v3.4] {$_SERVER['REQUEST_METHOD']} action=" . ($_GET['action'] ?? '') . " session={$sessionId}");

    $method = $_SERVER['REQUEST_METHOD'];
    $action = $_GET['action'] ?? '';

    switch ($method) {
        case 'GET':    handleGet($db, $sessionId, $action);    break;
        case 'POST':   handlePost($db, $sessionId, $action);   break;
        case 'PUT':    handlePut($db, $sessionId, $action);    break;
        case 'DELETE': handleDelete($db, $sessionId, $action); break;
        default:       throw new Exception('Method not allowed');
    }

} catch (Exception $e) {
    error_log("[CART v3.4] FATAL: " . $e->getMessage());
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error'   => $e->getMessage(),
        'debug'   => [
            'root_path'      => ROOT_PATH ?? 'not defined',
            'current_dir'    => __DIR__,
            'searched_paths' => $possiblePaths ?? [],
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}

// ============================================================
// SESSION
// ============================================================

function getSessionId(): ?string {
    if (isset($_GET['session_id'])) return $_GET['session_id'];

    $input = @file_get_contents('php://input');
    if ($input) {
        $data = @json_decode($input, true);
        if (isset($data['session_id'])) return $data['session_id'];
    }

    if (session_status() === PHP_SESSION_NONE) session_start();
    if (isset($_SESSION['cart_id']))            return $_SESSION['cart_id'];

    $_SESSION['cart_id'] = 'cart_' . uniqid() . '_' . time();
    return $_SESSION['cart_id'];
}

// ============================================================
// РАСЧЁТ СУММЫ
// ============================================================

function calcSubtotal(array $cart): float {
    $subtotal = 0.0;
    foreach ($cart['items'] ?? [] as $item) {
        $subtotal += floatval($item['price'] ?? 0) * intval($item['quantity'] ?? 0);
    }
    return round($subtotal, 2);
}

// ============================================================
// НОРМАЛИЗАЦИЯ КАРТИНКИ
// ============================================================

function normalizeItemImage(?string $image): string {
    if (empty($image)) return '';
    if (str_starts_with($image, 'data:')) {
        error_log("[CART v3.4] normalizeItemImage: SVG placeholder replaced with empty");
        return '';
    }
    return $image;
}

// ============================================================
// ✅ v3.4: ОСВОБОЖДЕНИЕ СЛОТА — совместимо с database.php v6.2.0
//
// database.php использует:
//   booked_sections  = {order_id: section_number, ...}  (объект/ассоц. массив)
//   available_sections = int
//   status: 'active' | 'full' | 'blocked' | 'archived'
//
// book-slot.php использует:
//   booked_orders  = [order_id, ...]  (массив)
//   booked_count   = int
//   status: 'active' | 'available' | 'closed'
//
// Функция корректно работает с ОБОИМИ форматами.
// ============================================================

function releaseOrderFromSlot($db, ?string $slotId, $orderIds): bool {
    $orderIds = array_values(array_unique(array_filter((array)$orderIds, fn($v) => !empty($v))));

    if (empty($orderIds)) {
        error_log("[SLOT RELEASE v3.4.1] ❌ skipped — empty orderIds");
        return false;
    }

    error_log("[SLOT RELEASE v3.4.1] 🔍 start slotId={$slotId} orderIds=" . json_encode($orderIds));

    // ШАГ 1: ищем слот по id
    $slot = null;
    if ($slotId) {
        $slot = $db->find('delivery_slots', $slotId);
        error_log("[SLOT RELEASE v3.4.1] find by id=" . ($slot ? 'FOUND' : 'NOT FOUND'));
    }

    // ШАГ 2: fallback — ищем по данным заказа
    if (!$slot) {
        error_log("[SLOT RELEASE v3.4.1] 🔍 fallback: searching by order data...");

        foreach ($orderIds as $oid) {
            $order = $db->findOne('orders', ['id' => $oid]);
            if (!$order) continue;

            $date           = $order['delivery_date']    ?? null;
            $time           = $order['delivery_time']    ?? null;
            $zoneId         = $order['zone_id'] ?? $order['delivery_zone_id'] ?? null;
            $slotExternalId = $order['slot_external_id'] ?? null;
            $slotBatch      = $order['slot_batch']       ?? null;

            error_log("[SLOT RELEASE v3.4.1] order={$oid} date={$date} time={$time}"
                . " extId={$slotExternalId} batch={$slotBatch}");

            // ── 2а: поиск по external_id ─────────────────────────────
            if ($slotExternalId) {
                $byExtId = $db->findOne('delivery_slots', ['external_id' => $slotExternalId]);
                if ($byExtId) {
                    $slot   = $byExtId;
                    $slotId = $byExtId['id'];
                    error_log("[SLOT RELEASE v3.4.1] ✅ found by external_id={$slotExternalId}: id={$slotId}");
                    break;
                }
            }

            // ── 2б: поиск по batch_number ────────────────────────────
            if ($slotBatch) {
                $byBatch = $db->findOne('delivery_slots', ['batch_number' => $slotBatch]);
                if (!$byBatch) {
                    $byBatch = $db->findOne('delivery_slots', ['batch' => $slotBatch]);
                }
                if ($byBatch) {
                    $slot   = $byBatch;
                    $slotId = $byBatch['id'];
                    error_log("[SLOT RELEASE v3.4.1] ✅ found by batch={$slotBatch}: id={$slotId}");
                    break;
                }
            }

            // ── 2в: поиск по date+time+zone ──────────────────────────
            if (!$date || !$time) continue;

            $candidates = $db->findAll('delivery_slots', ['date' => $date]) ?: [];
            foreach ($candidates as $s) {
                $sTime = $s['time'] ?? $s['time_slot'] ?? '';
                if ($sTime !== $time) continue;
                if ($zoneId && isset($s['zone_id'])
                    && (string)$s['zone_id'] !== (string)$zoneId) continue;

                // Предпочитаем слот с реальной бронью
                if (intval($s['booked_count'] ?? 0) > 0) {
                    $slot   = $s;
                    $slotId = $s['id'];
                    error_log("[SLOT RELEASE v3.4.1] ✅ found by date+time+booked: id={$slotId}");
                    break 2;
                }

                if (!$slot) {
                    $slot   = $s;
                    $slotId = $s['id'];
                }
            }

            if ($slot) {
                error_log("[SLOT RELEASE v3.4.1] ✅ found by date+time (first): id={$slotId}");
                break;
            }
        }
    }

    // ШАГ 3: не найден — нормально после пересоздания 1С
    if (!$slot) {
        error_log("[SLOT RELEASE v3.4.1] ℹ️ slot not found anywhere — likely recreated by 1C");
        return true;
    }

    error_log("[SLOT RELEASE v3.4.1] 📋 slot id={$slot['id']} status={$slot['status']}");

    // Определяем формат хранения брони
    $bookedSectionsData = $slot['booked_sections'] ?? [];
    $bookedOrdersData   = is_array($slot['booked_orders'] ?? null)
        ? ($slot['booked_orders'] ?? [])
        : (json_decode($slot['booked_orders'] ?? '[]', true) ?: []);
    $bookedCount = intval($slot['booked_count'] ?? 0);

    $hasFormatA = isset($slot['booked_sections']) || isset($slot['available_sections']);
    $hasFormatB = isset($slot['booked_orders'])   || isset($slot['booked_count']);

    $useFormatB = $hasFormatB && (
        !empty($bookedOrdersData) ||
        ($bookedCount > 0 && empty($bookedSectionsData))
    );
    $useFormatA = $hasFormatA && !$useFormatB;

    error_log("[SLOT RELEASE v3.4.1] format: A=" . ($useFormatA ? 'YES' : 'no')
        . " B=" . ($useFormatB ? 'YES' : 'no')
        . " bookedSections=" . count($bookedSectionsData)
        . " bookedOrders=" . count($bookedOrdersData)
        . " bookedCount={$bookedCount}");

    $saved   = false;
    $changed = false;

    // ════════════════════════════════════
    // FORMAT A: database.php
    // booked_sections = {order_id: section_num}
    // ════════════════════════════════════
    if ($useFormatA) {
        error_log("[SLOT RELEASE v3.4.1] 📋 FORMAT A: booked_sections");

        $availableSections = intval($slot['available_sections'] ?? 0);
        $totalSections     = intval($slot['total_sections']     ?? 10);

        $foundKey = null;
        foreach ($orderIds as $oid) {
            if (array_key_exists($oid, $bookedSectionsData)) {
                $foundKey = $oid;
                break;
            }
        }

        if ($foundKey !== null) {
            $sectionNum = $bookedSectionsData[$foundKey];
            unset($bookedSectionsData[$foundKey]);
            $slot['booked_sections']    = $bookedSectionsData;
            $slot['available_sections'] = $availableSections + 1;
            $slot['updated_at']         = date('Y-m-d H:i:s');

            if (($slot['status'] ?? '') === 'full' && $slot['available_sections'] > 0) {
                $slot['status'] = 'active';
                unset($slot['closed_at']);
            }

            error_log("[SLOT RELEASE v3.4.1] FORMAT A: removed section={$sectionNum}"
                . " available: {$availableSections}→{$slot['available_sections']}");
            $changed = true;

        } else {
            error_log("[SLOT RELEASE v3.4.1] FORMAT A: ⚠️ not found in booked_sections");

            if ($availableSections < $totalSections) {
                $slot['available_sections'] = $availableSections + 1;
                $slot['updated_at']         = date('Y-m-d H:i:s');

                if (($slot['status'] ?? '') === 'full' && $slot['available_sections'] > 0) {
                    $slot['status'] = 'active';
                    unset($slot['closed_at']);
                }

                error_log("[SLOT RELEASE v3.4.1] FORMAT A: fallback increment"
                    . " {$availableSections}→{$slot['available_sections']}");
                $changed = true;

            } else {
                // available=total но статус closed — принудительно открываем
                if (in_array($slot['status'] ?? '', ['full', 'closed'])) {
                    $slot['status']     = 'active';
                    $slot['updated_at'] = date('Y-m-d H:i:s');
                    unset($slot['closed_at']);
                    error_log("[SLOT RELEASE v3.4.1] FORMAT A: force-opened closed slot");
                    $changed = true;
                } else {
                    error_log("[SLOT RELEASE v3.4.1] FORMAT A: available=total, nothing to do");
                }
            }
        }
    }

    // ════════════════════════════════════
    // FORMAT B: book-slot.php
    // booked_orders = [order_id, ...]
    // ════════════════════════════════════
    elseif ($useFormatB) {
        error_log("[SLOT RELEASE v3.4.1] 📋 FORMAT B: booked_orders");

        $capacity = intval($slot['capacity'] ?? 10);
        $before   = count($bookedOrdersData);

        $bookedOrdersData = array_values(array_filter(
            $bookedOrdersData,
            fn($id) => !in_array($id, $orderIds, true)
        ));
        $after = count($bookedOrdersData);

        if ($after < $before) {
            $newCount = $after;
            error_log("[SLOT RELEASE v3.4.1] FORMAT B: removed before={$before} after={$after}");
        } else {
            $newCount = max(0, $bookedCount - 1);
            error_log("[SLOT RELEASE v3.4.1] FORMAT B: ⚠️ not found, decrement {$bookedCount}→{$newCount}");
        }

        $slot['booked_orders'] = $bookedOrdersData;
        $slot['booked_count']  = $newCount;
        $slot['occupied']      = $newCount;
        $slot['updated_at']    = date('Y-m-d H:i:s');

        $slot['status'] = ($newCount < $capacity) ? 'active' : 'closed';
        if ($newCount < $capacity) unset($slot['closed_at']);

        error_log("[SLOT RELEASE v3.4.1] FORMAT B: count={$newCount} status={$slot['status']}");
        $changed = true;
    }

    // ════════════════════════════════════
    // ФОРМАТ НЕИЗВЕСТЕН
    // ════════════════════════════════════
    else {
        error_log("[SLOT RELEASE v3.4.1] ⚠️ FORMAT UNKNOWN");
        if (in_array($slot['status'] ?? '', ['closed', 'full'])) {
            $slot['status']     = 'active';
            $slot['updated_at'] = date('Y-m-d H:i:s');
            unset($slot['closed_at']);
            $changed = true;
        }
    }

    if ($changed) {
        $saved = (bool)$db->saveWithoutValidation('delivery_slots', $slot, $slot['id']);
        error_log("[SLOT RELEASE v3.4.1] " . ($saved ? "✅ saved" : "❌ save failed")
            . " slot={$slot['id']} status={$slot['status']}");
    } else {
        error_log("[SLOT RELEASE v3.4.1] ℹ️ no changes needed");
        $saved = true;
    }

    return $saved;
}

// ============================================================
// ВАЛИДАЦИЯ АКЦИЙ
// ============================================================

function validatePromotions(array $cart, $db): array {
    $subtotal = calcSubtotal($cart);
    $todayN   = (int)date('N');
    $timeNow  = date('H:i');

    $allPromos  = $db->findAll('promotions') ?: [];
    $promotions = array_filter($allPromos, static function ($p) {
        $a = $p['active'] ?? false;
        return $a === 1 || $a === '1' || $a === true || $a === 'true';
    });

    usort($promotions, fn($a, $b) =>
        intval($a['priority'] ?? 10) - intval($b['priority'] ?? 10)
    );

    $availablePromos = [];

    foreach ($promotions as $promo) {
        $minSum = floatval($promo['min_sum'] ?? 0);
        if ($minSum > 0 && $subtotal < $minSum) continue;

        $rawDays = $promo['days_of_week'] ?? null;
        if (is_string($rawDays))    $days = json_decode($rawDays, true) ?: [];
        elseif (is_array($rawDays)) $days = $rawDays;
        else                        $days = [];
        $days = array_values(array_filter(array_map('intval', (array)$days), fn($d) => $d >= 1 && $d <= 7));
        if (!empty($days) && !in_array($todayN, $days, true)) continue;

        $timeFrom = $promo['time_from'] ?? null;
        $timeTo   = $promo['time_to']   ?? null;
        if (!empty($timeFrom) && !empty($timeTo)) {
            $from = substr($timeFrom, 0, 5);
            $to   = substr($timeTo,   0, 5);
            if ($timeNow < $from || $timeNow > $to) continue;
        }

        $maxUses     = intval($promo['max_uses']     ?? 0);
        $currentUses = intval($promo['current_uses'] ?? 0);
        if ($maxUses > 0 && $currentUses >= $maxUses) continue;

        $availablePromos[] = $promo;
    }

    $giftGroups = [];
    $otherValid = [];

    foreach ($availablePromos as $promo) {
        $type = $promo['type'] ?? 'gift';
        if ($type === 'gift') {
            $groupKey = $promo['group'] ?? mb_substr($promo['name'] ?? '', 0, 20);
            $giftGroups[$groupKey][] = $promo;
        } else {
            $otherValid[] = $promo;
        }
    }

    $gifts             = [];
    $discounts         = [];
    $freeDelivery      = false;
    $appliedPromotions = [];

    foreach ($giftGroups as $groupKey => $levels) {
        usort($levels, fn($a, $b) => floatval($b['min_sum'] ?? 0) - floatval($a['min_sum'] ?? 0));
        $best          = $levels[0];
        $giftProductId = $best['gift_product_id'] ?? null;
        if (empty($giftProductId)) continue;
        $product = $db->find('products', $giftProductId);
        if (!$product) continue;

        $giftEntry = [
            'id'             => $product['id'],
            'name'           => $product['name'],
            'image'          => $product['image'] ?? '/assets/images/placeholder.jpg',
            'promotion_id'   => $best['id'],
            'promotion_name' => $best['name'],
            'min_sum'        => floatval($best['min_sum'] ?? 0),
            'quantity'       => intval($best['gift_quantity'] ?? 1),
        ];

        $gift2Id = $best['gift2_product_id'] ?? null;
        if (!empty($gift2Id)) {
            $product2 = $db->find('products', $gift2Id);
            if ($product2) {
                $giftEntry['gift2'] = [
                    'id'       => $product2['id'],
                    'name'     => $product2['name'],
                    'image'    => $product2['image'] ?? '/assets/images/placeholder.jpg',
                    'quantity' => intval($best['gift2_quantity'] ?? 1),
                ];
            }
        }

        $gifts[]             = $giftEntry;
        $appliedPromotions[] = [
            'id'      => $best['id'],
            'name'    => $best['name'],
            'type'    => 'gift',
            'min_sum' => floatval($best['min_sum'] ?? 0),
            'group'   => $groupKey,
        ];
        error_log("[PROMO VALIDATE] APPLIED gift '{$best['name']}' subtotal={$subtotal}");
    }

    foreach ($otherValid as $promo) {
        $type   = $promo['type'] ?? '';
        $minSum = floatval($promo['min_sum'] ?? 0);
        $name   = $promo['name'] ?? '';

        if ($type === 'free_delivery') {
            $freeDelivery        = true;
            $appliedPromotions[] = ['id' => $promo['id'], 'name' => $name, 'type' => 'free_delivery', 'min_sum' => $minSum];

        } elseif (in_array($type, ['discount', 'bonus'], true)) {
            $discountValue = floatval($promo['discount_value'] ?? 0);
            $discountType  = $promo['discount_type'] ?? 'percent';
            $amount        = $discountType === 'percent'
                ? round($subtotal * $discountValue / 100, 2)
                : min($discountValue, $subtotal);
            $discounts[]         = ['promotion_id' => $promo['id'], 'promotion_name' => $name, 'type' => $discountType, 'value' => $discountValue, 'amount' => $amount];
            $appliedPromotions[] = ['id' => $promo['id'], 'name' => $name, 'type' => $type, 'min_sum' => $minSum];

        } elseif ($type === 'happy_hours') {
            $giftProductId = $promo['gift_product_id'] ?? null;
            if (empty($giftProductId)) continue;
            $product = $db->find('products', $giftProductId);
            if (!$product) continue;
            $gifts[]             = ['id' => $product['id'], 'name' => $product['name'], 'image' => $product['image'] ?? '/assets/images/placeholder.jpg', 'promotion_id' => $promo['id'], 'promotion_name' => $name, 'quantity' => 1];
            $appliedPromotions[] = ['id' => $promo['id'], 'name' => $name, 'type' => 'happy_hours', 'min_sum' => $minSum];
        }
    }

    $totalDiscount = array_sum(array_column($discounts, 'amount'));

    return [
        'subtotal'                     => $subtotal,
        'free_delivery'                => $freeDelivery,
        'gifts'                        => $gifts,
        'discounts'                    => $discounts,
        'total_discount'               => $totalDiscount,
        'total_after'                  => max(0.0, $subtotal - $totalDiscount),
        'applied_promotions'           => $appliedPromotions,
        'promotions_valid_at_subtotal' => $subtotal,
    ];
}

// ============================================================
// GET
// ============================================================

function handleGet($db, $sessionId, $action): void {
    switch ($action) {
        case 'get':
        case '':
            $cart     = $db->getCart($sessionId);
            $subtotal = calcSubtotal($cart);
            error_log("[CART v3.4 GET] session={$sessionId} items=" . count($cart['items'] ?? []) . " subtotal={$subtotal}");
            echo json_encode([
                'success'    => true,
                'cart'       => $cart,
                'subtotal'   => $subtotal,
                'session_id' => $sessionId,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            break;

        case 'count':
            $cart  = $db->getCart($sessionId);
            $count = array_sum(array_column($cart['items'] ?? [], 'quantity'));
            echo json_encode(['success' => true, 'count' => $count], JSON_UNESCAPED_UNICODE);
            break;

        default:
            throw new Exception('Unknown action: ' . $action);
    }
}

// ============================================================
// POST
// ============================================================

function handlePost($db, $sessionId, $action): void {
    $rawInput = file_get_contents('php://input');
    error_log("[CART v3.4 POST] action={$action} input=" . substr($rawInput, 0, 300));

    $input = json_decode($rawInput, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('Invalid JSON: ' . json_last_error_msg());
    }

    switch ($action) {

        // ════════════════════════════════════════════════════
        // update_order v3.4
        // ════════════════════════════════════════════════════
        case 'update_order':
            $orderId = $input['order_id'] ?? null;
            if (!$orderId) throw new Exception('order_id is required');

            error_log("[CART v3.4] UPDATE_ORDER START order_id={$orderId}");

            $order = $db->findOne('orders', ['id' => $orderId]);
            if (!$order) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Заказ не найден'], JSON_UNESCAPED_UNICODE);
                return;
            }

            // ✅ Оба варианта поля slot_id
            $oldSlotId = $order['slot_id'] ?? $order['delivery_slot_id'] ?? null;
            error_log("[CART v3.4] UPDATE_ORDER oldSlotId={$oldSlotId}");

            $editableStatuses = ['new', 'confirmed'];
            $currentStatus    = $order['status'] ?? 'new';
            if (!in_array($currentStatus, $editableStatuses, true)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => "Заказ нельзя редактировать — статус: {$currentStatus}"], JSON_UNESCAPED_UNICODE);
                return;
            }

            $createdAt  = strtotime($order['created_at'] ?? 'now');
            $secondsAgo = time() - $createdAt;
            if ($secondsAgo > EDIT_LIMIT_SEC) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Время редактирования истекло (1 час с момента заказа)'], JSON_UNESCAPED_UNICODE);
                return;
            }

            $customer     = $input['customer']     ?? [];
            $delivery     = $input['delivery']     ?? [];
            $items        = $input['items']        ?? [];
            $amounts      = $input['amounts']      ?? [];
            $cutleryCount = intval($input['cutlery_count'] ?? 0);
            $comment      = $input['comment']      ?? '';
            $promoCode    = $input['promo_code']   ?? null;

            $newSlotId = $delivery['slot_id'] ?? $input['slot_id'] ?? $oldSlotId;
            error_log("[CART v3.4] UPDATE_ORDER newSlotId={$newSlotId} sameSlot=" . ($oldSlotId === $newSlotId ? 'YES' : 'NO'));

            if (empty($customer['phone'] ?? $input['customer_phone'] ?? '')) {
                throw new Exception('customer phone is required');
            }
            if (empty($customer['name'] ?? $input['customer_name'] ?? '')) {
                throw new Exception('customer name is required');
            }
            if (empty($items)) {
                throw new Exception('items cannot be empty');
            }

            // Нормализуем items
            $normalizedItems = array_map(function($item) {
                return [
                    'id'       => $item['id'],
                    'name'     => $item['name'],
                    'price'    => floatval($item['price']),
                    'image'    => normalizeItemImage($item['image'] ?? ''),
                    'quantity' => intval($item['quantity']),
                    'total'    => floatval($item['price']) * intval($item['quantity']),
                ];
            }, $items);

            error_log("[CART v3.4] UPDATE_ORDER items=" . count($normalizedItems));

            $subtotal     = array_sum(array_map(fn($i) => $i['total'], $normalizedItems));
            $deliveryCost = floatval($amounts['delivery'] ?? 0);
            $discount     = floatval($amounts['discount'] ?? 0);
            $total        = $subtotal - $discount + $deliveryCost;

            // ✅ Проверка минимальной суммы
            if ($subtotal < MIN_ORDER_AMOUNT) {
                http_response_code(422);
                echo json_encode([
                    'success' => false,
                    'message' => 'Минимальная сумма заказа — ' . MIN_ORDER_AMOUNT . ' ₽',
                    'min_order_amount' => MIN_ORDER_AMOUNT,
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            $updatedOrder = array_merge($order, [
                'customer_name'    => $customer['name']  ?? $input['customer_name']  ?? $order['customer_name'],
                'customer_phone'   => $customer['phone'] ?? $input['customer_phone'] ?? $order['customer_phone'],
                'customer_email'   => $customer['email'] ?? $input['customer_email'] ?? $order['customer_email'] ?? '',

                'delivery_type'    => $delivery['type']      ?? $input['delivery_type']    ?? $order['delivery_type'],
                'delivery_date'    => $delivery['date']      ?? $input['delivery_date']    ?? $order['delivery_date'],
                'delivery_time'    => $delivery['slot_time'] ?? $delivery['time'] ?? $input['delivery_time'] ?? $order['delivery_time'],
                'delivery_address' => $delivery['address']   ?? $input['delivery_address'] ?? $order['delivery_address'],
                'delivery_cost'    => $deliveryCost,

                'slot_id'          => $newSlotId,
                'delivery_slot_id' => $newSlotId,

                'items'            => json_encode($normalizedItems, JSON_UNESCAPED_UNICODE),

                'subtotal'         => $subtotal,
                'total'            => $total,
                'total_amount'     => $total,
                'discount'         => $discount,

                'cutlery_count'    => $cutleryCount,
                'comment'          => $comment,
                'promo_code'       => $promoCode,

                'customer'         => json_encode($customer, JSON_UNESCAPED_UNICODE),
                'delivery'         => json_encode($delivery, JSON_UNESCAPED_UNICODE),
                'amounts'          => json_encode([
                    'subtotal' => $subtotal,
                    'discount' => $discount,
                    'delivery' => $deliveryCost,
                    'total'    => $total,
                ], JSON_UNESCAPED_UNICODE),

                'updated_at'       => date('Y-m-d H:i:s'),
                'edited_at'        => date('Y-m-d H:i:s'),
                'sync_1c'          => false,
            ]);

           // ✅ saveWithoutValidation — схема БД объявляет delivery_slot_id как int,
// но реальные id слотов из 1С это MD5-строки. Валидация некорректна.
$saved = $db->saveWithoutValidation('orders', $updatedOrder, $orderId);
if (!$saved) throw new Exception('Не удалось сохранить заказ в базе данных');

            error_log("[CART v3.4] UPDATE_ORDER saved OK order_id={$orderId} total={$total}");

            // ✅ Освобождаем старый слот если слот сменился — передаём все варианты id
            if ($oldSlotId && $newSlotId && $oldSlotId !== $newSlotId) {
                error_log("[CART v3.4] SLOT CHANGED — releasing old slot");
                releaseOrderFromSlot($db, $oldSlotId, [
                    $orderId,
                    $order['order_number'] ?? null,
                    $order['number']       ?? null,
                ]);
            } else {
                error_log("[CART v3.4] SLOT UNCHANGED order={$orderId} slot={$oldSlotId}");
            }

            echo json_encode([
                'success'   => true,
                'message'   => 'Заказ успешно обновлён',
                'order_id'  => $orderId,
                'order'     => [
                    'id'               => $orderId,
                    'status'           => $currentStatus,
                    'total'            => $total,
                    'customer_name'    => $updatedOrder['customer_name'],
                    'customer_phone'   => $updatedOrder['customer_phone'],
                    'delivery_type'    => $updatedOrder['delivery_type'],
                    'delivery_address' => $updatedOrder['delivery_address'],
                    'delivery_date'    => $updatedOrder['delivery_date'],
                    'delivery_time'    => $updatedOrder['delivery_time'],
                    'slot_id'          => $newSlotId,
                    'updated_at'       => $updatedOrder['updated_at'],
                ],
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            break;

        // ════════════════════════════════════════════════════
        // cancel_order v3.4
        // ════════════════════════════════════════════════════
        case 'cancel_order':
            $orderId = $input['order_id'] ?? null;
            if (!$orderId) throw new Exception('order_id is required');

            error_log("[CART v3.4] CANCEL_ORDER order_id={$orderId}");

            $order = $db->findOne('orders', ['id' => $orderId]);
            if (!$order) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Заказ не найден'], JSON_UNESCAPED_UNICODE);
                return;
            }

            // ✅ Идемпотентность — повторная отмена не ломает счётчики
            if (($order['status'] ?? '') === 'cancelled') {
                echo json_encode([
                    'success'  => true,
                    'message'  => 'Заказ уже отменён',
                    'order_id' => $orderId,
                ], JSON_UNESCAPED_UNICODE);
                return;
            }

            // ✅ Берём slot_id из обоих возможных полей
            $currentSlotId = $order['slot_id'] ?? $order['delivery_slot_id'] ?? null;
            error_log("[CART v3.4] CANCEL_ORDER currentSlotId={$currentSlotId}");

            // ✅ Освобождаем слот — передаём все варианты id этого заказа
            if ($currentSlotId) {
                releaseOrderFromSlot($db, $currentSlotId, [
                    $orderId,
                    $order['order_number'] ?? null,
                    $order['number']       ?? null,
                ]);
            }

           $order['status']       = 'cancelled';
$order['cancelled_at'] = date('Y-m-d H:i:s');
$order['updated_at']   = date('Y-m-d H:i:s');

// ✅ saveWithoutValidation — избегаем падения из-за delivery_slot_id (MD5 vs int)
$db->saveWithoutValidation('orders', $order, $orderId);

            error_log("[CART v3.4] CANCEL_ORDER done order_id={$orderId}");

            echo json_encode([
                'success'  => true,
                'message'  => 'Заказ отменён',
                'order_id' => $orderId,
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ════════════════════════════════════════════════════
        // add
        // ════════════════════════════════════════════════════
        case 'add':
            $productId  = $input['product_id'] ?? null;
            $quantity   = intval($input['quantity'] ?? 1);
            $customerId = $input['customer_id'] ?? null;

            if (!$productId) throw new Exception('Product ID is required');

            error_log("[CART v3.4] ADD product={$productId} qty={$quantity}");

            $cart     = $db->addToCart($sessionId, $productId, $quantity, $customerId);
            $promoRes = validatePromotions($cart, $db);

            echo json_encode([
                'success'           => true,
                'message'           => 'Товар добавлен в корзину',
                'cart'              => $cart,
                'session_id'        => $sessionId,
                'promotions_result' => $promoRes,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            break;

        // ════════════════════════════════════════════════════
        // sync
        // ════════════════════════════════════════════════════
        case 'sync':
            $items = $input['items'] ?? [];
            error_log("[CART v3.4] SYNC " . count($items) . " items");

            $db->clearCart($sessionId);

            $ok = $fail = 0;
            foreach ($items as $item) {
                try {
                    $db->addToCart($sessionId, $item['id'], $item['quantity'], null);
                    $ok++;
                } catch (Exception $e) {
                    $fail++;
                    error_log("[CART v3.4 SYNC] error item={$item['id']}: " . $e->getMessage());
                }
            }

            $cart     = $db->getCart($sessionId);
            $promoRes = validatePromotions($cart, $db);

            echo json_encode([
                'success'           => true,
                'message'           => 'Корзина синхронизирована',
                'cart'              => $cart,
                'session_id'        => $sessionId,
                'synced'            => $ok,
                'errors'            => $fail,
                'promotions_result' => $promoRes,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            break;

        // ════════════════════════════════════════════════════
        // clear (POST вариант)
        // ════════════════════════════════════════════════════
        case 'clear':
            error_log("[CART v3.4] CLEAR (POST) session={$sessionId}");

            $cart = $db->clearCart($sessionId);
            $emptyPromo = [
                'subtotal' => 0, 'free_delivery' => false, 'gifts' => [],
                'discounts' => [], 'total_discount' => 0, 'total_after' => 0,
                'applied_promotions' => [], 'promotions_valid_at_subtotal' => 0,
            ];

            echo json_encode([
                'success'           => true,
                'message'           => 'Корзина очищена',
                'cart'              => $cart,
                'session_id'        => $sessionId,
                'promotions_result' => $emptyPromo,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            break;

        default:
            throw new Exception('Unknown action: ' . $action);
    }
}

// ============================================================
// PUT
// ============================================================

function handlePut($db, $sessionId, $action): void {
    $input = json_decode(file_get_contents('php://input'), true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('Invalid JSON: ' . json_last_error_msg());
    }

    switch ($action) {
        case 'update':
            $productId = $input['product_id'] ?? null;
            $quantity  = intval($input['quantity'] ?? 1);

            if (!$productId) throw new Exception('Product ID is required');

            error_log("[CART v3.4] UPDATE product={$productId} qty={$quantity}");

            if ($quantity <= 0) {
                $cart = $db->removeFromCart($sessionId, $productId);
                error_log("[CART v3.4] UPDATE→REMOVE product={$productId} (qty=0)");
            } else {
                $cart = $db->updateCartItem($sessionId, $productId, $quantity);
            }

            $promoRes    = validatePromotions($cart, $db);
            $newSubtotal = $promoRes['subtotal'];

            error_log("[CART v3.4] AFTER UPDATE: subtotal={$newSubtotal} gifts=" . count($promoRes['gifts']));

            echo json_encode([
                'success'           => true,
                'message'           => $quantity <= 0 ? 'Товар удалён' : 'Количество обновлено',
                'cart'              => $cart,
                'session_id'        => $sessionId,
                'promotions_result' => $promoRes,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            break;

        default:
            throw new Exception('Unknown action: ' . $action);
    }
}

// ============================================================
// DELETE
// ============================================================

function handleDelete($db, $sessionId, $action): void {
    $input = json_decode(file_get_contents('php://input'), true) ?? [];

    switch ($action) {
        case 'remove':
            $productId = $input['product_id'] ?? $_GET['product_id'] ?? null;
            if (!$productId) throw new Exception('Product ID is required');

            error_log("[CART v3.4] REMOVE product={$productId}");

            $cart     = $db->removeFromCart($sessionId, $productId);
            $promoRes = validatePromotions($cart, $db);

            error_log("[CART v3.4] AFTER REMOVE: subtotal={$promoRes['subtotal']} gifts=" . count($promoRes['gifts']));

            echo json_encode([
                'success'           => true,
                'message'           => 'Товар удалён',
                'cart'              => $cart,
                'session_id'        => $sessionId,
                'promotions_result' => $promoRes,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            break;

        case 'clear':
            error_log("[CART v3.4] CLEAR session={$sessionId}");

            $cart     = $db->clearCart($sessionId);
            $emptyPromo = [
                'subtotal' => 0, 'free_delivery' => false, 'gifts' => [],
                'discounts' => [], 'total_discount' => 0, 'total_after' => 0,
                'applied_promotions' => [], 'promotions_valid_at_subtotal' => 0,
            ];

            echo json_encode([
                'success'           => true,
                'message'           => 'Корзина очищена',
                'cart'              => $cart,
                'session_id'        => $sessionId,
                'promotions_result' => $emptyPromo,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            break;

        default:
            throw new Exception('Unknown action: ' . $action);
    }
}