<?php
/**
 * _appt_desk_data.php
 * ─────────────────────────────────────────────────────────────────────────────
 * Read-only data for the Appointments desk view (_appt_desk.php): one JSON
 * snapshot of the bookings on the board, with everything the side panel needs
 * (services + add-ons + package sessions, therapist per person slot, room,
 * bill). The desk never saves anything itself — every change is posted to the
 * existing actions in appointments.php, so payment, commission and package
 * rules stay exactly where they are.
 *
 * Requires: config.php loaded; appointments.php's self-healing schema already
 * run (appointment_sessions, booking_group, session_group_id, resource_id).
 * ─────────────────────────────────────────────────────────────────────────────
 */

if (!function_exists('appt_desk_data')) {
function appt_desk_data(mysqli $conn, int $done_days = 7): array {
    ensure_upgrade_voucher_columns($conn);
    $today    = date('Y-m-d');
    $walkin_uid = get_walkin_customer_id();
    $done_days = max(1, min(366, $done_days));
    $done_from = date('Y-m-d', strtotime('-' . ($done_days - 1) . ' days'));

    // The board holds EVERY open booking (pending / booked / checked in),
    // whatever its date: nothing drops off until it's completed, cancelled or
    // declined. Completed bookings come back for the last $done_days days, for
    // the Completed section (view + Undo complete).
    // Unpaid / Charge to picked at check-in (see checkin_appointment).
    $conn->query("ALTER TABLE appointments ADD COLUMN IF NOT EXISTS owe_method VARCHAR(10) NULL, ADD COLUMN IF NOT EXISTS owe_to VARCHAR(120) NULL");
    // Add-on slip # (database/migrations/2026_10_29_add_slip_number_to_extra_services.sql),
    // added here too so the board still opens where that file wasn't run.
    $conn->query("ALTER TABLE appointment_extra_services ADD COLUMN IF NOT EXISTS slip_number VARCHAR(50) NULL DEFAULT NULL AFTER person_label");
    $stmt = $conn->prepare("
        SELECT a.id, a.user_id, a.status, a.appointment_date, a.people_count, a.customer_note, a.owe_method, a.owe_to,
               a.charged_price, a.advance_payment, a.advance_payment_date, a.advance_payment_method,
               a.resource_id, a.duration_minutes, a.service_id, a.order_item_id, a.rate_type,
               a.session_group_id, a.upgraded_from,
               s.name AS service_name, s.session_time, c.name AS category_name,
               IFNULL(sd.session_count, 1) AS session_count,
               u.full_name AS user_name, u.phone AS user_phone,
               o.id AS order_id, o.customer_name, o.phone AS order_phone, o.total_amount,
               o.discount_type, o.discount_amount, o.final_amount, o.payment_status,
               o.payment_method, o.paymongo_method, o.booking_group, o.slip_number,
               o.completion_discount_type, o.completion_discount_amount, o.voucher_label,
               (SELECT COUNT(DISTINCT o2.customer_name) FROM orders o2
                WHERE o.booking_group IS NOT NULL AND o2.booking_group = o.booking_group) AS group_size
        FROM appointments a
        JOIN services s ON s.id = a.service_id
        LEFT JOIN categories c ON c.id = s.category_id
        LEFT JOIN service_durations sd ON sd.id = a.service_duration_id
        JOIN users u ON u.id = a.user_id
        LEFT JOIN order_items oi ON oi.id = a.order_item_id
        LEFT JOIN orders o ON o.id = oi.order_id
        WHERE (o.id IS NULL OR o.payment_status != 'pending_payment')
          AND (a.session_group_id IS NULL OR a.id = a.session_group_id)
          AND (
                a.status IN ('pending','assigned','approved')
             OR (a.status = 'completed' AND DATE(a.appointment_date) >= ?)
          )
        ORDER BY a.appointment_date ASC
    ");
    $stmt->bind_param("s", $done_from);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    $slots = $extras = $sessions = [];
    // GCash QR payment sent with an online booking (latest per order).
    $manual_pay = [];
    $order_ids = array_values(array_unique(array_filter(array_map(fn($r) => (int)($r['order_id'] ?? 0), $rows))));
    if ($order_ids) {
        ensure_manual_payments_table($conn);
        foreach ($conn->query("SELECT * FROM manual_payments WHERE order_id IN (" . implode(',', $order_ids) . ") ORDER BY id")->fetch_all(MYSQLI_ASSOC) as $m) {
            $manual_pay[(int)$m['order_id']] = [
                'id' => (int)$m['id'], 'amount' => (float)$m['amount'], 'kind' => $m['kind'], 'ref' => $m['reference_no'],
                'status' => $m['status'], 'received' => $m['amount_received'] !== null ? (float)$m['amount_received'] : null,
                'reason' => $m['reject_reason'] ?? '', 'by' => $m['checked_by_name'] ?? '', 'sent' => $m['created_at'],
            ];
        }
    }
    $pkg_components = $pkg_therapists = [];
    if ($ids) {
        $in = implode(',', $ids); // ints only
        foreach ($conn->query("SELECT appointment_id, person_slot, therapist_id FROM appointment_therapists WHERE appointment_id IN ($in) ORDER BY person_slot")->fetch_all(MYSQLI_ASSOC) as $r) {
            $slots[(int)$r['appointment_id']][] = ['slot' => (int)$r['person_slot'], 'therapist_id' => $r['therapist_id'] !== null ? (int)$r['therapist_id'] : null];
        }
        ensure_appointment_package_therapists_table($conn);
        foreach ($conn->query("SELECT appointment_id, component_service_id, therapist_id, person_slot FROM appointment_package_therapists WHERE appointment_id IN ($in)")->fetch_all(MYSQLI_ASSOC) as $r) {
            $pkg_therapists[(int)$r['appointment_id']][] = [
                'service_id' => (int)$r['component_service_id'], 'therapist_id' => (int)$r['therapist_id'], 'slot' => (int)$r['person_slot'],
            ];
        }
        foreach ($conn->query("
            SELECT aes.id, aes.appointment_id, aes.service_id, aes.therapist_id, aes.person_label, aes.charged_price,
                   aes.payment_status, aes.payment_method, aes.session_number, aes.total_sessions, aes.extra_group_id,
                   aes.session_status, aes.therapist_selected, aes.is_upgrade_topup, aes.slip_number, s.name, c.name AS category_name
            FROM appointment_extra_services aes
            JOIN services s ON s.id = aes.service_id
            LEFT JOIN categories c ON c.id = s.category_id
            WHERE aes.appointment_id IN ($in)
            ORDER BY aes.id")->fetch_all(MYSQLI_ASSOC) as $r) {
            $extras[(int)$r['appointment_id']][] = $r;
        }
        foreach ($conn->query("SELECT id, appointment_id, session_number, session_date, therapist_id, status FROM appointment_sessions WHERE appointment_id IN ($in) ORDER BY session_number")->fetch_all(MYSQLI_ASSOC) as $r) {
            $sessions[(int)$r['appointment_id']][] = [
                'id' => (int)$r['id'], 'n' => (int)$r['session_number'], 'status' => $r['status'],
                'date' => $r['session_date'], 'therapist_id' => $r['therapist_id'] !== null ? (int)$r['therapist_id'] : null,
            ];
        }
    }

    // Products/vouchers bought alongside a visit (Scenario 3a): counter
    // sales tagged with the same booking_group + customer_name as this
    // card, always already paid (Sell Product pays on the spot) -- shown
    // read-only, just for visibility of what this guest bought this visit.
    // Products on a visit's bill, still to collect (see visit_products_settle()).
    $products_due = [];
    if (function_exists('visit_products_schema')) visit_products_schema($conn);
    $ids_all = array_map(fn($r) => (int)$r['id'], $rows);
    if ($ids_all) {
        $pq = $conn->query("SELECT visit_appt_id, SUM(final_amount) AS t FROM orders WHERE payment_status = 'unpaid' AND visit_appt_id IN (" . implode(',', $ids_all) . ") GROUP BY visit_appt_id");
        if ($pq) foreach ($pq->fetch_all(MYSQLI_ASSOC) as $pr) $products_due[(int)$pr['visit_appt_id']] = (float)$pr['t'];
    }
    $products_by_group = [];
    $groups = array_values(array_unique(array_filter(array_map(fn($r) => $r['booking_group'] ?? null, $rows))));
    if ($groups) {
        $gstmt = $conn->prepare("
            SELECT o.booking_group, o.customer_name, o.created_at, o.payment_status, p.name, oi.quantity, oi.subtotal
            FROM orders o
            JOIN order_items oi ON oi.order_id = o.id
            JOIN products p ON p.id = oi.product_id
            WHERE o.booking_group IN (" . implode(',', array_fill(0, count($groups), '?')) . ")
            ORDER BY o.created_at
        ");
        $gstmt->bind_param(str_repeat('s', count($groups)), ...$groups);
        $gstmt->execute();
        foreach ($gstmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $key = $r['booking_group'] . '|' . ($r['customer_name'] ?: '');
            $products_by_group[$key][] = ['name' => $r['name'], 'qty' => (int)$r['quantity'], 'amount' => (float)$r['subtotal'], 'paid' => $r['payment_status'] === 'paid'];
        }
        $gstmt->close();
    }

    $qual_cache = [];
    $qual = function (int $sid) use ($conn, &$qual_cache) {
        if (!isset($qual_cache[$sid])) $qual_cache[$sid] = get_booking_qualified_therapist_ids($conn, $sid);
        return $qual_cache[$sid];
    };
    // Multi-component package (service_package_components), not to be
    // confused with a multi-session package (appointment_sessions) -- a
    // single-session booking can still bundle 2+ real services, each
    // possibly handled by a different therapist (see
    // appointment_package_therapists / assign_package_component_therapist).
    $pkg_comp_cache = [];
    $pkg_comp = function (int $sid) use ($conn, $qual, &$pkg_comp_cache) {
        if (!isset($pkg_comp_cache[$sid])) {
            $pkg_comp_cache[$sid] = array_map(fn($c) => [
                'service_id' => (int)$c['component_service_id'], 'name' => $c['name'], 'qual' => $qual((int)$c['component_service_id']),
            ], get_package_components($conn, $sid));
        }
        return $pkg_comp_cache[$sid];
    };

    $out = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        $is_walkin = (int)$r['user_id'] === $walkin_uid;
        $name = $is_walkin ? ($r['customer_name'] ?: 'Walk-in') : ($r['user_name'] ?: ($r['customer_name'] ?: 'Customer'));
        $adv  = (float)$r['advance_payment'];
        $source = !$is_walkin ? 'Online' : (!empty($r['booking_group']) ? 'Book Now' : ($adv > 0 ? 'Calendar' : 'Walk-in'));

        // Add-ons: a multi-session add-on is one row per session sharing an
        // extra_group_id. Shown as one add-on with its sessions.
        $addons = []; $extras_unpaid = 0.0; $extras_all = 0.0; $extras_elig = 0.0;
        $velig = [];
        foreach (array_keys(VOUCHER_SCOPES) as $vs) $velig[$vs] = service_in_voucher_scope($r['category_name'] ?? '', $r['service_name'] ?? '', $vs) ? (float)$r['total_amount'] : 0.0;
        foreach ($extras[$id] ?? [] as $e) {
            $extras_all += (float)$e['charged_price'];
            $e_nodisc = service_discount_excluded($e['category_name'], $e['name']);
            if (!$e_nodisc) $extras_elig += (float)$e['charged_price'];
            foreach (array_keys(VOUCHER_SCOPES) as $vs) if (service_in_voucher_scope($e['category_name'], $e['name'], $vs)) $velig[$vs] += (float)$e['charged_price'];
            if ($e['payment_status'] !== 'paid') $extras_unpaid += (float)$e['charged_price'];
            $key = ((int)$e['total_sessions'] > 1 && $e['extra_group_id']) ? 'g' . $e['extra_group_id'] : 'e' . $e['id'];
            if (!isset($addons[$key])) {
                $addons[$key] = [
                    'id' => (int)$e['id'], 'name' => $e['name'], 'service_id' => (int)$e['service_id'], 'price' => 0.0,
                    'res' => book_now_resource_type($e['category_name']), 'qual' => $qual((int)$e['service_id']),
                    'person' => $e['person_label'], 'rows' => [],
                    'med' => service_is_medical($conn, (int)$e['service_id']),
                    'topup' => !empty($e['is_upgrade_topup']),
                    'nodisc' => $e_nodisc,
                    'slip_aes' => service_uses_aesthetic_slip($e['category_name'] ?? '', $e['name'] ?? ''),
                    'slip' => $e['slip_number'] ?? '',
                ];
            }
            $addons[$key]['price'] += (float)$e['charged_price'];
            $addons[$key]['rows'][] = [
                'id' => (int)$e['id'], 'therapist_id' => $e['therapist_id'] !== null ? (int)$e['therapist_id'] : null,
                'n' => (int)($e['session_number'] ?: 1), 'of' => (int)($e['total_sessions'] ?: 1),
                'status' => $e['session_status'] ?: 'pending', 'paid' => $e['payment_status'] === 'paid',
                'selected' => (bool)$e['therapist_selected'],
            ];
        }

        // Bill, same arithmetic as the Mark Complete window: once the order is
        // paid, only still-unpaid add-ons remain to collect.
        $order_total = (float)$r['total_amount'];
        $bdisc       = (float)$r['discount_amount'];
        $paid        = ($r['payment_status'] ?? '') === 'paid';
        $due = $paid ? $extras_unpaid : max(0.0, $order_total + $extras_all - $bdisc - $adv);
        $prod_due = $products_due[$id] ?? 0.0;
        $due += $prod_due;

        // Where the booking sits on the board: a package goes by its next
        // scheduled session; anything else by its appointment time.
        $when = $r['appointment_date'];
        if ((int)$r['session_count'] > 1) {
            foreach ($sessions[$id] ?? [] as $x) {
                if ($x['status'] !== 'completed') { if (!empty($x['date'])) $when = $x['date']; break; }
            }
        }

        $prod_key = ($r['booking_group'] ?? '') . '|' . ($r['customer_name'] ?: '');
        $products = $products_by_group[$prod_key] ?? [];

        $out[] = [
            'id' => $id,
            'when' => $when,
            'products' => $products,
            'status' => $r['status'],
            'date' => substr($r['appointment_date'], 0, 10),
            'overdue' => $r['status'] !== 'completed' && substr($when, 0, 10) < $today,
            'start' => $r['appointment_date'],
            'name' => $name,
            'phone' => $r['order_phone'] ?: ($is_walkin ? '' : ($r['user_phone'] ?? '')),
            'note' => $r['customer_note'] ?? '',
            'source' => $source,
            'online' => !$is_walkin,
            'people' => max(1, (int)$r['people_count']),
            'rate_type' => $r['rate_type'] ?: 'regular',
            'owe' => $r['owe_method'] ? ['m' => $r['owe_method'], 'to' => $r['owe_to'] ?? ''] : null,
            'upgraded_from' => $r['upgraded_from'] ?? null,
            'slip' => $r['slip_number'] ?? '',
            'slip_aes' => service_uses_aesthetic_slip($r['category_name'] ?? '', $r['service_name'] ?? ''),
            'service' => [
                'id' => (int)$r['service_id'], 'name' => $r['service_name'],
                'mins' => (int)($r['duration_minutes'] ?: $r['session_time'] ?: 60),
                'price' => (float)$r['charged_price'],
                'res' => book_now_resource_type($r['category_name']),
                'qual' => $qual((int)$r['service_id']),
                'med' => service_is_medical($conn, (int)$r['service_id']),
                'nodisc' => service_discount_excluded($r['category_name'] ?? '', $r['service_name'] ?? ''),
                'components' => $pkg_comp((int)$r['service_id']),
            ],
            'slots' => $slots[$id] ?? [],
            'pkg_therapists' => $pkg_therapists[$id] ?? [],
            'resource_id' => $r['resource_id'] !== null ? (int)$r['resource_id'] : null,
            'addons' => array_values($addons),
            'sessions' => ((int)$r['session_count'] > 1) ? ($sessions[$id] ?? []) : [],
            'legacy_two_session' => !empty($r['session_group_id']),
            'group' => $r['booking_group'] ?: null,
            'group_size' => (int)($r['group_size'] ?? 0),
            'bill' => [
                'order_total' => $order_total, 'addons' => $extras_all, 'addons_unpaid' => $extras_unpaid,
                'discount' => $bdisc, 'discount_type' => $r['discount_type'] ?: 'none',
                'completion_discount' => (float)($r['completion_discount_amount'] ?? 0),
                'completion_discount_type' => $r['completion_discount_type'] ?: '',
                'voucher_label' => $r['voucher_label'] ?? '',
                'advance' => $adv, 'advance_method' => $r['advance_payment_method'],
                'advance_today' => $r['advance_payment_date'] === $today,
                'paid' => $paid, 'paid_amount' => $paid ? (float)$r['final_amount'] : 0.0,
                'method' => $r['paymongo_method'] ?: $r['payment_method'],
                'due' => round($due, 2),
                'products_due' => round($prod_due, 2),
                'gcash' => $manual_pay[(int)($r['order_id'] ?? 0)] ?? null, // GCash QR payment sent online
                // What Senior / PWD / Staff / Voucher can apply to (all people).
                'velig' => array_map(fn($v) => round($v, 2), $velig), // each voucher kind
                'eligible' => round((service_discount_excluded($r['category_name'] ?? '', $r['service_name'] ?? '') ? 0.0 : $order_total) + $extras_elig, 2),
            ],
        ];
    }

    $flash = null;
    if (!empty($_SESSION['flash_message'])) {
        $flash = ['message' => $_SESSION['flash_message'], 'type' => $_SESSION['flash_message_type'] ?? 'success'];
        unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);
    }

    return [
        'done_days' => $done_days,
        'today' => $today,
        'now' => date('Y-m-d H:i:s'),
        'appointments' => $out,
        'therapists' => array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['full_name'], 'on' => (bool)$t['on_duty']],
            $conn->query("
                SELECT t.id, t.full_name, (ta.id IS NOT NULL AND (ta.time_out IS NULL OR ta.time_out = '')) AS on_duty
                FROM therapists t
                LEFT JOIN therapist_attendance ta ON ta.therapist_id = t.id AND ta.duty_date = CURDATE()
                ORDER BY on_duty DESC, ta.rotation_order IS NULL, ta.rotation_order, t.full_name
            ")->fetch_all(MYSQLI_ASSOC)),
        'resources' => array_map(fn($x) => ['id' => (int)$x['id'], 'name' => $x['name'], 'type' => $x['type']],
            $conn->query("SELECT id, name, type FROM service_resources WHERE is_active = 1 ORDER BY FIELD(type,'room','chair','head_spa'), sort_order, name")->fetch_all(MYSQLI_ASSOC)),
        'flash' => $flash,
        'cashier' => is_cashier(),
        'full_access' => is_full_access(),
        'products_catalog' => function_exists('sell_product_data') ? sell_product_data($conn)['products'] : [],
    ];
}
}
