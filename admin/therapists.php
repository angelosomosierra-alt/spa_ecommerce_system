<?php
require_once '../config.php';
require_once __DIR__ . '/admin_access.php';
enforce_page_access();
redirect_if_not_admin();
require_once __DIR__ . '/../notify.php';
ensure_commission_events_view($conn);

$message = ''; $message_type = '';
if (!empty($_SESSION['therapists_flash'])) {
    $message      = $_SESSION['therapists_flash']['message'];
    $message_type = $_SESSION['therapists_flash']['type'];
    unset($_SESSION['therapists_flash']);
}

// ── CHECK IN EXISTING THERAPIST ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_today'])) {
    verify_csrf_token();
    $actor = null;
    if (is_cashier()) {
        $entered = sanitize_input($_POST['pin'] ?? '');
        if (!ctype_digit($entered) || strlen($entered) !== 4) {
            $message = 'Invalid PIN.'; $message_type = 'danger';
        } else {
            $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
            $ps->bind_param("s", $entered); $ps->execute();
            $pr = $ps->get_result()->fetch_assoc(); $ps->close();
            if (!$pr) { $message = 'Incorrect PIN.'; $message_type = 'danger'; }
            else $actor = ['id' => null, 'name' => $pr['full_name'], 'role' => 'receptionist'];
        }
    }
    if (empty($message)) {
        $time_in = sanitize_input($_POST['time_in'] ?? date('H:i'));
        $tid     = intval($_POST['existing_therapist_id'] ?? 0);
        if ($tid <= 0) {
            $message = "Please select a therapist."; $message_type = "danger";
        } else {
            $chk = $conn->prepare("SELECT id, full_name FROM therapists WHERE id=?");
            $chk->bind_param("i", $tid); $chk->execute();
            $row = $chk->get_result()->fetch_assoc(); $chk->close();
            if (!$row) {
                $message = "Therapist not found."; $message_type = "danger";
            } else {
                $rot  = $conn->query("SELECT IFNULL(MAX(rotation_order),0)+1 AS next_order FROM therapist_attendance WHERE duty_date=CURDATE()")->fetch_assoc()['next_order'];
                $date = date('Y-m-d');
                $stmt = $conn->prepare("INSERT INTO therapist_attendance (therapist_id, duty_date, time_in, rotation_order) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE time_in=VALUES(time_in)");
                $stmt->bind_param("issi", $tid, $date, $time_in, $rot);
                $ok = $stmt->execute(); $stmt->close();
                $message      = $ok ? htmlspecialchars($row['full_name'], ENT_QUOTES, 'UTF-8') . " checked in." : "Error checking in.";
                $message_type = $ok ? "success" : "danger";
                if ($ok) log_activity($conn, 'therapist_login',
                    "{$row['full_name']} clocked in for duty",
                    'therapist', $tid, $actor);
            }
        }
    }
    // PRG: redirect instead of rendering this message on the same POST
    // response, so refreshing (or Back) can't resubmit the form.
    $_SESSION['therapists_flash'] = ['message' => $message, 'type' => $message_type];
    header('Location: therapists.php');
    exit;
}

// ── REORDER ROTATION ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reorder'])) {
    verify_csrf_token();
    $ids = $_POST['rotation_ids'] ?? [];
    foreach ($ids as $order => $aid) {
        $aid   = intval($aid);
        $order = intval($order) + 1;
        if ($aid <= 0) continue;
        $stmt = $conn->prepare("UPDATE therapist_attendance SET rotation_order=? WHERE id=?");
        $stmt->bind_param("ii", $order, $aid); $stmt->execute(); $stmt->close();
    }
    header("Location: therapists.php?reordered=1"); exit();
}

if (isset($_GET['reordered'])) {
    $message = "Rotation order saved."; $message_type = "success";
}

// ── CHECK OUT ────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'check_out') {
    verify_csrf_token();
    $actor = null; $pin_ok = true;
    if (is_cashier()) {
        $entered = sanitize_input($_POST['pin'] ?? '');
        if (!ctype_digit($entered) || strlen($entered) !== 4) {
            $message = 'Invalid PIN.'; $message_type = 'danger'; $pin_ok = false;
        } else {
            $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
            $ps->bind_param("s", $entered); $ps->execute();
            $pr = $ps->get_result()->fetch_assoc(); $ps->close();
            if (!$pr) { $message = 'Incorrect PIN.'; $message_type = 'danger'; $pin_ok = false; }
            else $actor = ['id' => null, 'name' => $pr['full_name'], 'role' => 'receptionist'];
        }
    }
    if ($pin_ok) {
        $aid    = intval($_POST['attendance_id'] ?? 0);
        $timeout = date('H:i:s');
        $co_row = $conn->query("SELECT t.id, t.full_name FROM therapist_attendance ta JOIN therapists t ON t.id=ta.therapist_id WHERE ta.id={$aid} LIMIT 1")->fetch_assoc();
        $stmt   = $conn->prepare("UPDATE therapist_attendance SET time_out=? WHERE id=? AND duty_date=CURDATE()");
        $stmt->bind_param("si", $timeout, $aid); $stmt->execute(); $stmt->close();
        if ($co_row) log_activity($conn, 'therapist_logout',
            "{$co_row['full_name']} clocked out", 'therapist', (int)$co_row['id'], $actor);
        header("Location: therapists.php"); exit();
    }
}

// ── TOGGLE BREAK ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_break') {
    verify_csrf_token();
    $pin_ok = true;
    if (is_cashier()) {
        $entered = sanitize_input($_POST['pin'] ?? '');
        if (!ctype_digit($entered) || strlen($entered) !== 4) {
            $message = 'Invalid PIN.'; $message_type = 'danger'; $pin_ok = false;
        } else {
            $ps = $conn->prepare("SELECT id FROM receptionist_pins WHERE pin = ? LIMIT 1");
            $ps->bind_param("s", $entered); $ps->execute();
            if (!$ps->get_result()->num_rows) { $message = 'Incorrect PIN.'; $message_type = 'danger'; $pin_ok = false; }
            $ps->close();
        }
    }
    if ($pin_ok) {
        $aid  = intval($_POST['attendance_id'] ?? 0);
        $stmt = $conn->prepare("UPDATE therapist_attendance SET is_on_break = !is_on_break WHERE id=? AND duty_date=CURDATE()");
        $stmt->bind_param("i", $aid); $stmt->execute(); $stmt->close();
        header("Location: therapists.php"); exit();
    }
}

// ── REMOVE FROM TODAY ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'remove_today') {
    verify_csrf_token();
    $pin_ok = true;
    if (is_cashier()) {
        $entered = sanitize_input($_POST['pin'] ?? '');
        if (!ctype_digit($entered) || strlen($entered) !== 4) {
            $message = 'Invalid PIN.'; $message_type = 'danger'; $pin_ok = false;
        } else {
            $ps = $conn->prepare("SELECT id FROM receptionist_pins WHERE pin = ? LIMIT 1");
            $ps->bind_param("s", $entered); $ps->execute();
            if (!$ps->get_result()->num_rows) { $message = 'Incorrect PIN.'; $message_type = 'danger'; $pin_ok = false; }
            $ps->close();
        }
    }
    if ($pin_ok) {
        $aid  = intval($_POST['attendance_id'] ?? 0);
        $stmt = $conn->prepare("DELETE FROM therapist_attendance WHERE id=? AND duty_date=CURDATE()");
        $stmt->bind_param("i", $aid); $stmt->execute(); $stmt->close();
        header("Location: therapists.php"); exit();
    }
}

// ── EDIT THERAPIST COMMISSION (AJAX, owner/IT only) ──────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_therapist_commission') {
    verify_csrf_token();
    header('Content-Type: application/json');
    if (!is_full_access()) {
        echo json_encode(['success' => false, 'message' => 'Owner/IT lang ang pwedeng mag-edit ng commission.']);
        exit();
    }
    $new_comm = floatval($_POST['commission'] ?? 0);
    if ($new_comm < 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid na halaga.']);
        exit();
    }

    // ── Package-session commission lives on appointment_sessions, not
    //    appointment_therapists — different table, different update path.
    if (($_POST['source'] ?? '') === 'package_session') {
        $aps_id = intval($_POST['aps_id'] ?? 0);
        if ($aps_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid na halaga.']);
            exit();
        }
        $aps_chk = $conn->prepare("SELECT appointment_id, therapist_id, commission FROM appointment_sessions WHERE id=?");
        $aps_chk->bind_param("i", $aps_id); $aps_chk->execute();
        $aps_row = $aps_chk->get_result()->fetch_assoc(); $aps_chk->close();
        if (!$aps_row) {
            echo json_encode(['success' => false, 'message' => 'Hindi mahanap ang record.']);
            exit();
        }
        $old_comm = floatval($aps_row['commission']);
        $delta    = $new_comm - $old_comm;

        $upd = $conn->prepare("UPDATE appointment_sessions SET commission=? WHERE id=?");
        $upd->bind_param("di", $new_comm, $aps_id); $upd->execute(); $upd->close();

        // Keep the accumulated running total on appointment_therapists in sync —
        // complete_session adds each session's commission into this total, so an
        // edit here must adjust it by the delta, not just update the session row.
        if ($aps_row['therapist_id'] && abs($delta) > 0.00001) {
            $at_adj = $conn->prepare("UPDATE appointment_therapists SET commission = commission + ? WHERE appointment_id=? AND therapist_id=?");
            $at_adj->bind_param("dii", $delta, $aps_row['appointment_id'], $aps_row['therapist_id']);
            $at_adj->execute(); $at_adj->close();
        }

        // Sync to daily_report_session_commission_rows if this session already
        // has its own cross-day report row (see complete_session).
        $synced = false;
        $drscr_chk = $conn->prepare("SELECT id FROM daily_report_session_commission_rows WHERE appointment_session_id=? LIMIT 1");
        $drscr_chk->bind_param("i", $aps_id); $drscr_chk->execute();
        $drscr_row = $drscr_chk->get_result()->fetch_assoc(); $drscr_chk->close();
        if ($drscr_row) {
            $drscr_upd = $conn->prepare("UPDATE daily_report_session_commission_rows SET commission=? WHERE id=?");
            $drscr_upd->bind_param("di", $new_comm, $drscr_row['id']); $drscr_upd->execute(); $drscr_upd->close();
            $synced = true;
        }
        echo json_encode(['success' => true, 'synced_to_report' => $synced]);
        exit();
    }

    $at_id = intval($_POST['at_id'] ?? 0);
    if ($at_id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid na halaga.']);
        exit();
    }
    $at_chk = $conn->prepare("SELECT appointment_id FROM appointment_therapists WHERE id=?");
    $at_chk->bind_param("i", $at_id); $at_chk->execute();
    $at_row = $at_chk->get_result()->fetch_assoc(); $at_chk->close();
    if (!$at_row) {
        echo json_encode(['success' => false, 'message' => 'Hindi mahanap ang record.']);
        exit();
    }
    $upd = $conn->prepare("UPDATE appointment_therapists SET commission=? WHERE id=?");
    $upd->bind_param("di", $new_comm, $at_id); $upd->execute(); $upd->close();
    // Sync to daily_report_spreadsheet_rows if this appointment was already imported
    $ss_chk = $conn->prepare("SELECT id, comm_30, comm_25, comm_20, comm_15
                               FROM daily_report_spreadsheet_rows
                               WHERE source_appointment_id=? LIMIT 1");
    $ss_chk->bind_param("i", $at_row['appointment_id']); $ss_chk->execute();
    $ss_row = $ss_chk->get_result()->fetch_assoc(); $ss_chk->close();
    $synced = false;
    if ($ss_row) {
        // Update only the column that already has a value (the one used for this appt's rate)
        foreach (['comm_30','comm_25','comm_20','comm_15'] as $col) {
            if ((float)$ss_row[$col] > 0) {
                $ss_upd = $conn->prepare("UPDATE daily_report_spreadsheet_rows SET {$col}=? WHERE id=?");
                $ss_upd->bind_param("di", $new_comm, $ss_row['id']); $ss_upd->execute(); $ss_upd->close();
                $synced = true; break;
            }
        }
    }
    echo json_encode(['success' => true, 'synced_to_report' => $synced]);
    exit();
}

// ── FETCH TODAY'S ROSTER ─────────────────────────────────────────────────────
// Uses appointment_therapists junction table (not the old therapist_id column)
$today_roster = $conn->query("
    SELECT
        ta.*,
        t.full_name,
        t.phone,
        t.specialties,

        -- Total active appointments today via junction table
        (SELECT COUNT(*)
         FROM appointment_therapists at2
         JOIN appointments ap ON at2.appointment_id = ap.id
         WHERE at2.therapist_id = t.id
           AND DATE(ap.appointment_date) = CURDATE()
           AND ap.status NOT IN ('declined','completed')
        ) AS today_appts,

        -- is_assigned: currently handling an approved appointment
        (SELECT COUNT(*)
         FROM appointment_therapists at2
         JOIN appointments ap ON at2.appointment_id = ap.id
         WHERE at2.therapist_id = t.id
           AND DATE(ap.appointment_date) = CURDATE()
           AND ap.status = 'approved'
        ) AS is_assigned,

        -- Current appointment: service name
        (SELECT s.name
         FROM appointment_therapists at2
         JOIN appointments ap ON at2.appointment_id = ap.id
         JOIN services s ON ap.service_id = s.id
         WHERE at2.therapist_id = t.id
           AND DATE(ap.appointment_date) = CURDATE()
           AND ap.status = 'approved'
         ORDER BY ap.appointment_date ASC
         LIMIT 1
        ) AS current_service,

        -- Current appointment: scheduled time
        (SELECT ap.appointment_date
         FROM appointment_therapists at2
         JOIN appointments ap ON at2.appointment_id = ap.id
         WHERE at2.therapist_id = t.id
           AND DATE(ap.appointment_date) = CURDATE()
           AND ap.status = 'approved'
         ORDER BY ap.appointment_date ASC
         LIMIT 1
        ) AS current_appt_time,

        -- Current appointment: customer name
        (SELECT u.username
         FROM appointment_therapists at2
         JOIN appointments ap ON at2.appointment_id = ap.id
         JOIN users u ON ap.user_id = u.id
         WHERE at2.therapist_id = t.id
           AND DATE(ap.appointment_date) = CURDATE()
           AND ap.status = 'approved'
         ORDER BY ap.appointment_date ASC
         LIMIT 1
        ) AS current_customer,

        -- Current appointment: people count
        (SELECT ap.people_count
         FROM appointment_therapists at2
         JOIN appointments ap ON at2.appointment_id = ap.id
         WHERE at2.therapist_id = t.id
           AND DATE(ap.appointment_date) = CURDATE()
           AND ap.status = 'approved'
         ORDER BY ap.appointment_date ASC
         LIMIT 1
        ) AS current_people,

        -- Current appointment ID (for link)
        (SELECT ap.id
         FROM appointment_therapists at2
         JOIN appointments ap ON at2.appointment_id = ap.id
         WHERE at2.therapist_id = t.id
           AND DATE(ap.appointment_date) = CURDATE()
           AND ap.status = 'approved'
         ORDER BY ap.appointment_date ASC
         LIMIT 1
        ) AS current_appt_id,

        -- TODAY'S COMMISSION: v_therapist_commission_events — ordinary completed
        -- appointments by appointment_date, package sessions by their own real
        -- completion date (see 2026_09_27_create_therapist_commission_events_view.sql)
        (SELECT IFNULL(SUM(ev.commission), 0)
         FROM v_therapist_commission_events ev
         WHERE ev.therapist_id = t.id
           AND ev.event_date = ta.duty_date
        ) AS today_commission

    FROM therapist_attendance ta
    JOIN therapists t ON ta.therapist_id = t.id
    WHERE ta.duty_date = CURDATE()
    ORDER BY ta.rotation_order ASC, ta.time_in ASC
")->fetch_all(MYSQLI_ASSOC);

// ── STATS ─────────────────────────────────────────────────────────────────────
$on_duty     = count($today_roster);
$on_break    = count(array_filter($today_roster, fn($r) => $r['is_on_break']));
$serving_now = count(array_filter($today_roster, fn($r) => $r['is_assigned'] > 0));
$available   = count(array_filter($today_roster, fn($r) => !$r['is_on_break'] && !$r['is_assigned'] && empty($r['time_out'])));
$total_comm  = array_sum(array_column($today_roster, 'today_commission'));

// Next in rotation: first available (not on break, not assigned, not checked out)
$next = null;
foreach ($today_roster as $r) {
    if (!$r['is_on_break'] && !$r['is_assigned'] && empty($r['time_out'])) {
        $next = $r; break;
    }
}

// ── Fetch all therapists for the check-in dropdown ───────────────────────────
$all_therapists = $conn->query("
    SELECT t.id, t.full_name, t.specialties,
           (SELECT AVG(tr.rating) FROM therapist_ratings tr WHERE tr.therapist_id = t.id) AS avg_rating,
           (SELECT COUNT(*) FROM therapist_ratings tr WHERE tr.therapist_id = t.id) AS total_ratings,
           EXISTS(SELECT 1 FROM therapist_attendance ta WHERE ta.therapist_id=t.id AND ta.duty_date=CURDATE()) AS on_duty_today
    FROM therapists t
    ORDER BY t.full_name ASC
")->fetch_all(MYSQLI_ASSOC);

$page_title = 'Therapists'; $page_icon = ''; $active_page = 'therapists';

// ── Pre-load specialties for all therapists on today's roster ─────────────────
$roster_ids      = array_column($today_roster, 'therapist_id');
$specialties_map = [];
if (!empty($roster_ids)) {
    $ids_in    = implode(',', array_map('intval', $roster_ids));
    $sp_result = $conn->query("
        SELECT ts.therapist_id, c.name AS category_name
        FROM therapist_specialties ts
        JOIN categories c ON ts.category_id = c.id
        WHERE ts.therapist_id IN ($ids_in)
        ORDER BY c.name ASC
    ");
    while ($sp_row = $sp_result->fetch_assoc()) {
        $specialties_map[$sp_row['therapist_id']][] = $sp_row['category_name'];
    }
}

// ── THERAPIST HISTORY ─────────────────────────────────────────────────────────
$history_therapist = null;
$history_records   = [];
if (isset($_GET['history'])) {
    $hist_id = intval($_GET['history']);
    $stmt = $conn->prepare("SELECT id, full_name, phone, specialties, pay_type, fixed_daily_rate FROM therapists WHERE id=?");
    $stmt->bind_param("i", $hist_id); $stmt->execute();
    $history_therapist = $stmt->get_result()->fetch_assoc(); $stmt->close();

    // Filter params
    $hist_status = $_GET['hist_status'] ?? 'worked'; // 'worked' | 'completed_only' | 'all'
    if (!in_array($hist_status, ['worked', 'all', 'completed_only'], true)) $hist_status = 'worked';
    $hist_from = trim($_GET['hist_from'] ?? '');
    $hist_to   = trim($_GET['hist_to']   ?? '');
    if ($hist_from && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hist_from)) $hist_from = '';
    if ($hist_to   && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $hist_to))   $hist_to   = '';

    if ($history_therapist) {
        if ($hist_status === 'completed_only') {
            $status_filter_sql = " AND ap.status = 'completed' ";
        } elseif ($hist_status === 'worked') {
            $status_filter_sql = " AND ap.status IN ('approved','completed') ";
        } else {
            $status_filter_sql = '';
        }
        $date_filter_sql    = '';
        $date_filter_params = [];
        $date_filter_types  = '';
        if ($hist_from) {
            $date_filter_sql     .= " AND DATE(ap.appointment_date) >= ? ";
            $date_filter_params[] = $hist_from;
            $date_filter_types   .= 's';
        }
        if ($hist_to) {
            $date_filter_sql     .= " AND DATE(ap.appointment_date) <= ? ";
            $date_filter_params[] = $hist_to;
            $date_filter_types   .= 's';
        }

        $sql = "
            SELECT
                ap.id            AS appt_id,
                at2.id           AS at_id,
                ap.appointment_date,
                ap.status,
                ap.people_count,
                ap.service_type,
                s.name           AS service_name,
                s.session_time,
                at2.commission,
                at2.notes        AS therapist_notes,
                u.full_name      AS customer_name,
                tr.rating,
                tr.comment       AS feedback_comment
            FROM appointment_therapists at2
            JOIN appointments ap ON at2.appointment_id = ap.id
            JOIN services     s  ON ap.service_id      = s.id
            JOIN users        u  ON ap.user_id          = u.id
            LEFT JOIN therapist_ratings tr
                ON tr.therapist_id   = at2.therapist_id
               AND tr.appointment_id = ap.id
            WHERE at2.therapist_id = ?
              AND NOT EXISTS (SELECT 1 FROM appointment_sessions aps2 WHERE aps2.appointment_id = ap.id)
            $status_filter_sql
            $date_filter_sql
            ORDER BY ap.appointment_date DESC
        ";
        $stmt = $conn->prepare($sql);
        $bind_types  = 'i' . $date_filter_types;
        $bind_values = array_merge([$hist_id], $date_filter_params);
        $stmt->bind_param($bind_types, ...$bind_values);
        $stmt->execute();
        $history_records = $stmt->get_result()->fetch_all(MYSQLI_ASSOC); $stmt->close();

        // ── Session-Count Package sessions: one row per COMPLETED session this
        //    therapist did, dated by that session's own completion. A session is
        //    only ever 'completed' as far as this list goes, so it appears under
        //    every status tab (worked / completed_only / all). Same hist_from/hist_to
        //    range semantics as ordinary rows, applied to the session's own date.
        $sess_date_sql = ''; $sess_params = [$hist_id]; $sess_types = 'i';
        if ($hist_from) { $sess_date_sql .= " AND DATE(COALESCE(aps.completed_at, aps.session_date)) >= ? "; $sess_params[] = $hist_from; $sess_types .= 's'; }
        if ($hist_to)   { $sess_date_sql .= " AND DATE(COALESCE(aps.completed_at, aps.session_date)) <= ? "; $sess_params[] = $hist_to;   $sess_types .= 's'; }
        $sess_stmt = $conn->prepare("
            SELECT
                ap.id AS appt_id,
                aps.id AS aps_id,
                NULL AS at_id,
                COALESCE(aps.completed_at, aps.session_date) AS appointment_date,
                'completed' AS status,
                ap.people_count,
                ap.service_type,
                s.name AS service_name,
                aps.duration_minutes AS session_time,
                aps.commission,
                NULL AS therapist_notes,
                u.full_name AS customer_name,
                NULL AS rating,
                NULL AS feedback_comment,
                'package_session' AS source,
                aps.session_number,
                (SELECT COUNT(*) FROM appointment_sessions aps3 WHERE aps3.appointment_id = ap.id) AS session_total
            FROM appointment_sessions aps
            JOIN appointments ap ON ap.id = aps.appointment_id
            JOIN services s ON s.id = ap.service_id
            JOIN users u ON u.id = ap.user_id
            WHERE aps.therapist_id = ?
              AND aps.status = 'completed'
              AND aps.commission IS NOT NULL
              $sess_date_sql
        ");
        $sess_stmt->bind_param($sess_types, ...$sess_params);
        $sess_stmt->execute();
        $sess_rows = $sess_stmt->get_result()->fetch_all(MYSQLI_ASSOC); $sess_stmt->close();
        if ($sess_rows) {
            $history_records = array_merge($history_records, $sess_rows);
            usort($history_records, fn($a, $b) => strcmp($b['appointment_date'], $a['appointment_date']));
        }
    }
}

require_once 'admin_header.php';
?>

<?php if ($message): ?>
<div class="alert alert-<?php echo $message_type; ?>" style="margin-bottom:1.25rem;"><?php echo $message; ?></div>
<?php endif; ?>

<?php if ($history_therapist):
    $total_sessions = count($history_records);
    // Sum of the visible rows (ordinary rows + package-session rows) so the table
    // and the total always agree. For completed work this equals
    // SUM(v_therapist_commission_events) over the same range (verified in testing).
    $total_earned   = array_sum(array_column($history_records, 'commission'));
    $days_worked    = 0;

    // Fixed-daily-rate therapists earn no commission at all (enforced on save), so
    // their "earned" figure comes from days actually clocked in/out instead.
    if ($history_therapist['pay_type'] === 'fixed') {
        $dw_sql = "SELECT COUNT(*) AS c FROM therapist_attendance
                   WHERE therapist_id = ? AND time_in IS NOT NULL AND time_out IS NOT NULL";
        $dw_params = [$hist_id];
        $dw_types  = 'i';
        if ($hist_from) { $dw_sql .= " AND duty_date >= ?"; $dw_params[] = $hist_from; $dw_types .= 's'; }
        if ($hist_to)   { $dw_sql .= " AND duty_date <= ?"; $dw_params[] = $hist_to;   $dw_types .= 's'; }
        $dw_stmt = $conn->prepare($dw_sql);
        $dw_stmt->bind_param($dw_types, ...$dw_params);
        $dw_stmt->execute();
        $days_worked  = (int)($dw_stmt->get_result()->fetch_assoc()['c'] ?? 0);
        $dw_stmt->close();
        $total_earned = (float)$history_therapist['fixed_daily_rate'] * $days_worked;
    }

    // Cash advance / deductions for the same period
    $ded_sql = "SELECT id, type, amount, label, notes, deduction_date
                FROM therapist_deductions
                WHERE therapist_id = ?";
    $ded_params = [$hist_id];
    $ded_types  = 'i';
    if ($hist_from) { $ded_sql .= " AND deduction_date >= ?"; $ded_params[] = $hist_from; $ded_types .= 's'; }
    if ($hist_to)   { $ded_sql .= " AND deduction_date <= ?"; $ded_params[] = $hist_to;   $ded_types .= 's'; }
    $ded_sql .= " ORDER BY deduction_date DESC";
    $ded_stmt = $conn->prepare($ded_sql);
    $ded_stmt->bind_param($ded_types, ...$ded_params);
    $ded_stmt->execute();
    $deductions = $ded_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $ded_stmt->close();
    $total_ca      = array_sum(array_map(fn($d) => $d['type']==='ca'      ? (float)$d['amount'] : 0, $deductions));
    $total_expense = array_sum(array_map(fn($d) => $d['type']==='expense' ? (float)$d['amount'] : 0, $deductions));
    $net_payroll   = $total_earned - $total_ca - $total_expense;

    // Lifetime average rating from therapist_ratings table
    $avg_stmt = $conn->prepare("SELECT AVG(rating) AS avg_r, COUNT(*) AS total_r FROM therapist_ratings WHERE therapist_id=?");
    $avg_stmt->bind_param("i", $history_therapist['id']); $avg_stmt->execute();
    $avg_row   = $avg_stmt->get_result()->fetch_assoc(); $avg_stmt->close();
    $avg_rating   = $avg_row['avg_r'] ? floatval($avg_row['avg_r']) : null;
    $total_ratings = (int)$avg_row['total_r'];
?>
<div style="margin-bottom:1rem;">
    <a href="therapists.php" class="btn btn-secondary btn-sm">← Back to Roster</a>
</div>

<div class="panel" style="margin-bottom:1.5rem;">
    <div class="panel-body" style="padding:1.25rem;">
        <div style="display:flex;align-items:center;gap:1rem;flex-wrap:wrap;">
            <div style="width:54px;height:54px;border-radius:50%;flex-shrink:0;
                        background:linear-gradient(135deg,var(--gold),var(--rust));
                        display:flex;align-items:center;justify-content:center;
                        font-size:1.3rem;font-weight:700;color:#fff;">
                <?php echo strtoupper(substr($history_therapist['full_name'],0,1)); ?>
            </div>
            <div style="flex:1;">
                <div style="font-size:1.1rem;font-weight:700;color:var(--brown);display:flex;align-items:center;gap:0.5rem;">
                    <?php echo htmlspecialchars($history_therapist['full_name']); ?>
                    <?php if ($history_therapist['pay_type'] === 'fixed'): ?>
                    <span style="font-size:0.68rem;font-weight:700;padding:0.15rem 0.55rem;border-radius:20px;
                                 background:var(--gold);color:#fff;">
                        Fixed ₱<?php echo number_format((float)$history_therapist['fixed_daily_rate'],0); ?>/day
                    </span>
                    <?php endif; ?>
                </div>
                <?php if ($history_therapist['phone']): ?>
                <div style="font-size:0.78rem;color:var(--gray);"><?php echo htmlspecialchars($history_therapist['phone']); ?></div>
                <?php endif; ?>
            </div>
            <div style="display:flex;gap:2rem;flex-wrap:wrap;">
                <div style="text-align:center;">
                    <div style="font-size:1.4rem;font-weight:700;color:var(--gold);"><?php echo $total_sessions; ?></div>
                    <div style="font-size:0.72rem;color:var(--gray);">Total Sessions</div>
                </div>
                <?php if ($history_therapist['pay_type'] === 'fixed'): ?>
                <div style="text-align:center;">
                    <div style="font-size:1.4rem;font-weight:700;color:var(--brown);"><?php echo $days_worked; ?></div>
                    <div style="font-size:0.72rem;color:var(--gray);">Days Worked</div>
                </div>
                <?php endif; ?>
                <div style="text-align:center;">
                    <div style="font-size:1.4rem;font-weight:700;color:#2d8a4e;">₱<?php echo number_format($total_earned,2); ?></div>
                    <div style="font-size:0.72rem;color:var(--gray);">
                        Total Net Sales<?php echo ($hist_from || $hist_to) ? '' : ' (today)'; ?>
                    </div>
                </div>
                <div style="text-align:center;">
                    <div style="font-size:1.4rem;font-weight:700;color:#842029;">₱<?php echo number_format($total_ca + $total_expense,2); ?></div>
                    <div style="font-size:0.72rem;color:var(--gray);">
                        CA / Deductions<?php echo ($hist_from || $hist_to) ? '' : ' (today)'; ?>
                    </div>
                </div>
                <div style="text-align:center;">
                    <div style="font-size:1.4rem;font-weight:700;color:#f59e0b;">
                        <?php echo $avg_rating !== null ? number_format($avg_rating,1).' ★' : '—'; ?>
                    </div>
                    <div style="font-size:0.72rem;color:var(--gray);">
                        Avg Rating<?php echo $total_ratings > 0 ? ' ('.$total_ratings.' reviews)' : ''; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<form method="GET" style="display:flex;gap:0.6rem;align-items:end;flex-wrap:wrap;margin-bottom:1rem;">
    <input type="hidden" name="history" value="<?php echo $hist_id; ?>">
    <input type="hidden" name="hist_status" value="<?php echo htmlspecialchars($hist_status); ?>">
    <div>
        <label style="font-size:0.72rem;font-weight:600;color:var(--gray);display:block;">Payroll Period From</label>
        <input type="date" name="hist_from" value="<?php echo htmlspecialchars($hist_from); ?>"
               style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:8px;">
    </div>
    <div>
        <label style="font-size:0.72rem;font-weight:600;color:var(--gray);display:block;">To</label>
        <input type="date" name="hist_to" value="<?php echo htmlspecialchars($hist_to); ?>"
               style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:8px;">
    </div>
    <button type="submit" class="btn btn-sm btn-primary">Filter</button>
    <?php if ($hist_from || $hist_to): ?>
    <a href="?history=<?php echo $hist_id; ?>&hist_status=<?php echo htmlspecialchars($hist_status); ?>"
       class="btn btn-sm btn-secondary">Clear Dates</a>
    <?php endif; ?>
</form>

<div style="display:flex;gap:0.5rem;margin-bottom:1rem;">
    <a href="?history=<?php echo $hist_id; ?>&hist_status=worked<?php echo !empty($hist_from) ? '&hist_from='.urlencode($hist_from) : ''; ?><?php echo !empty($hist_to) ? '&hist_to='.urlencode($hist_to) : ''; ?>"
       class="btn btn-sm <?php echo $hist_status==='worked' ? 'btn-primary' : 'btn-secondary'; ?>">
       Approved + Completed
    </a>
    <a href="?history=<?php echo $hist_id; ?>&hist_status=completed_only<?php echo !empty($hist_from) ? '&hist_from='.urlencode($hist_from) : ''; ?><?php echo !empty($hist_to) ? '&hist_to='.urlencode($hist_to) : ''; ?>"
       class="btn btn-sm <?php echo $hist_status==='completed_only' ? 'btn-primary' : 'btn-secondary'; ?>">
       Completed Only
    </a>
    <a href="?history=<?php echo $hist_id; ?>&hist_status=all<?php echo !empty($hist_from) ? '&hist_from='.urlencode($hist_from) : ''; ?><?php echo !empty($hist_to) ? '&hist_to='.urlencode($hist_to) : ''; ?>"
       class="btn btn-sm <?php echo $hist_status==='all' ? 'btn-primary' : 'btn-secondary'; ?>">
       All Statuses
    </a>
</div>

<div class="panel">
    <div class="panel-header"><span class="panel-title">Session History (<?php echo $total_sessions; ?>)</span></div>
    <?php if (empty($history_records)): ?>
    <div class="panel-body" style="text-align:center;padding:2.5rem;color:var(--gray);">
        <div style="font-size:2rem;margin-bottom:0.5rem;"></div>No sessions recorded yet.
    </div>
    <?php else: ?>
    <div class="table-wrap" style="border:none;border-radius:0;">
        <table>
            <thead>
                <tr>
                    <th>Service</th>
                    <th>Date & Time</th>
                    <th>Customer</th>
                    <th>Type</th>
                    <th>Duration</th>
                    <th>Status</th>
                    <th>Commission</th>
                    <th>Rating</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($history_records as $rec):
                $sc = ['completed'=>['#d1e7dd','#0a3622'],'assigned'=>['#cfe2ff','#084298'],
                       'declined'=>['#f8d7da','#842029'],'pending'=>['#fff3cd','#664d03']];
                [$sbg,$sfg] = $sc[$rec['status']] ?? ['#e2e3e5','#41464b'];
            ?>
            <tr>
                <td>
                    <div style="font-weight:600;color:var(--brown);"><?php echo htmlspecialchars($rec['service_name']); ?><?php if (($rec['source'] ?? '') === 'package_session'): ?> — Session <?php echo (int)$rec['session_number']; ?> of <?php echo (int)$rec['session_total']; ?> <span style="font-size:0.65rem;background:#fdf4ff;color:#a21caf;border:1px solid #d946ef;padding:0.05rem 0.4rem;border-radius:20px;white-space:nowrap;">Session Package</span><?php endif; ?></div>
                    <?php if ($rec['therapist_notes']): ?>
                    <div style="font-size:0.72rem;color:var(--gray);"><?php echo htmlspecialchars($rec['therapist_notes']); ?></div>
                    <?php endif; ?>
                </td>
                <td style="white-space:nowrap;">
                    <div style="color:var(--brown);"><?php echo date('M d, Y', strtotime($rec['appointment_date'])); ?></div>
                    <div style="font-size:0.75rem;color:var(--gray);"><?php echo date('h:i A', strtotime($rec['appointment_date'])); ?></div>
                </td>
                <td style="color:var(--brown);"><?php echo htmlspecialchars($rec['customer_name']); ?></td>
                <td style="font-size:0.8rem;"><?php echo $rec['service_type']==='home'?'Home':'On-site'; ?></td>
                <td style="color:var(--gray);font-size:0.85rem;"><?php echo $rec['session_time']; ?> min</td>
                <td>
                    <span style="background:<?php echo $sbg; ?>;color:<?php echo $sfg; ?>;
                                 padding:0.2rem 0.65rem;border-radius:20px;font-size:0.75rem;font-weight:600;">
                        <?php echo ucfirst($rec['status']); ?>
                    </span>
                </td>
                <?php $_is_pkg_row = (($rec['source'] ?? '') === 'package_session'); ?>
                <td data-at-id="<?php echo $rec['at_id']; ?>">
                    <?php echo csrf_field(); ?>
                    <span class="comm-display" style="font-weight:700;color:<?php echo $rec['commission'] > 0 ? '#2d8a4e' : 'var(--gray)'; ?>;">
                        <?php echo $rec['commission'] > 0 ? '₱'.number_format($rec['commission'],2) : '—'; ?>
                    </span>
                    <input type="number" class="comm-edit-input" step="0.01"
                           value="<?php echo (float)$rec['commission']; ?>"
                           style="display:none;width:90px;padding:0.3rem;border:1px solid var(--border2);border-radius:6px;">
                    <?php if (is_full_access()): ?>
                    <button type="button" class="comm-edit-btn" onclick="toggleCommEdit(this)"
                            style="margin-left:4px;background:none;border:none;cursor:pointer;font-size:0.85rem;"
                            title="I-edit ang commission">Edit</button>
                    <button type="button" class="comm-save-btn" style="display:none;margin-left:4px;
                            background:none;border:none;cursor:pointer;color:#2d8a4e;font-size:0.85rem;"
                            onclick="saveCommEdit(this, <?php echo $_is_pkg_row ? (int)$rec['aps_id'] : (int)$rec['at_id']; ?>, '<?php echo $_is_pkg_row ? 'package_session' : 'appointment_therapist'; ?>')"
                            title="I-save">Save</button>
                    <button type="button" class="comm-cancel-btn" style="display:none;margin-left:2px;
                            background:none;border:none;cursor:pointer;color:#dc3545;font-size:0.85rem;"
                            onclick="cancelCommEdit(this)" title="Kanselahin">✕</button>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if ($_is_pkg_row): ?>
                    <span style="color:var(--gray);" title="Ratings are collected once per whole package, not per session">—</span>
                    <?php elseif ($rec['rating']): ?>
                    <div><?php for($s=1;$s<=5;$s++) echo '<span style="color:'.($s<=$rec['rating']?'#f59e0b':'#ccc').';">★</span>'; ?></div>
                    <?php if ($rec['feedback_comment']): ?>
                    <div style="font-size:0.7rem;color:var(--gray);max-width:150px;
                                white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"
                         title="<?php echo htmlspecialchars($rec['feedback_comment']); ?>">
                        "<?php echo htmlspecialchars($rec['feedback_comment']); ?>"
                    </div>
                    <?php endif; ?>
                    <?php else: ?>
                    <span style="color:var(--gray);font-size:0.8rem;">No rating</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<div class="panel" style="margin-top:1.5rem;">
    <div class="panel-header"><span class="panel-title">Cash Advance / Deductions (<?php echo count($deductions); ?>)</span></div>
    <?php if (empty($deductions)): ?>
    <div class="panel-body" style="text-align:center;padding:1.5rem;color:var(--gray);">
        No deductions recorded<?php echo ($hist_from || $hist_to) ? ' for this period' : ''; ?>.
    </div>
    <?php else: ?>
    <div class="table-wrap" style="border:none;border-radius:0;">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Label</th>
                    <th>Notes</th>
                    <th style="text-align:right;">Amount</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($deductions as $d): ?>
                <tr>
                    <td><?php echo date('M d, Y', strtotime($d['deduction_date'])); ?></td>
                    <td>
                        <span style="padding:0.2rem 0.6rem;border-radius:20px;font-size:0.72rem;font-weight:600;
                            background:<?php echo $d['type']==='ca' ? '#fff3cd' : '#f8d7da'; ?>;
                            color:<?php echo $d['type']==='ca' ? '#664d03' : '#842029'; ?>;">
                            <?php echo $d['type']==='ca' ? 'Cash Advance' : 'Deduction'; ?>
                        </span>
                    </td>
                    <td><?php echo htmlspecialchars($d['label'] ?? '—'); ?></td>
                    <td style="font-size:0.8rem;color:var(--gray);"><?php echo htmlspecialchars($d['notes'] ?? ''); ?></td>
                    <td style="text-align:right;color:#842029;font-weight:700;">−₱<?php echo number_format($d['amount'],2); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <div class="panel-body" style="border-top:2px solid var(--border2);padding:1rem 1.25rem;">
        <div style="display:flex;justify-content:space-between;font-size:0.95rem;font-weight:800;margin-bottom:0.5rem;">
            <span style="color:var(--brown);">
                Total Net Sales
                <?php if ($history_therapist['pay_type'] === 'fixed'): ?>
                <span style="font-size:0.7rem;font-weight:500;color:var(--gray);">(<?php echo $days_worked; ?> day<?php echo $days_worked === 1 ? '' : 's'; ?>)</span>
                <?php endif; ?>
            </span>
            <span style="color:#2d8a4e;">₱<?php echo number_format($total_earned,2); ?></span>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:0.95rem;font-weight:800;margin-bottom:0.6rem;
                    padding-bottom:0.6rem;border-bottom:1px solid var(--border2);">
            <span style="color:var(--brown);">CA / Deductions</span>
            <span style="color:#842029;">−₱<?php echo number_format($total_ca + $total_expense,2); ?></span>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:0.8rem;margin-bottom:0.25rem;padding-left:0.75rem;">
            <span style="color:var(--gray);">— Cash Advances</span>
            <span style="color:var(--gray);">−₱<?php echo number_format($total_ca,2); ?></span>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:0.8rem;margin-bottom:0.6rem;padding-left:0.75rem;">
            <span style="color:var(--gray);">— Deductions</span>
            <span style="color:var(--gray);">−₱<?php echo number_format($total_expense,2); ?></span>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:1rem;font-weight:800;
                    padding-top:0.6rem;border-top:1px solid var(--border2);">
            <span style="color:var(--brown);">Net Payout</span>
            <span style="color:<?php echo $net_payroll >= 0 ? '#2d8a4e' : '#842029'; ?>;">
                ₱<?php echo number_format($net_payroll,2); ?>
            </span>
        </div>
    </div>
</div>

<script>
function toggleCommEdit(btn) {
    const td = btn.closest('td');
    td.querySelector('.comm-display').style.display = 'none';
    td.querySelector('.comm-edit-input').style.display = 'inline-block';
    td.querySelector('.comm-edit-btn').style.display = 'none';
    td.querySelector('.comm-save-btn').style.display = 'inline-block';
    td.querySelector('.comm-cancel-btn').style.display = 'inline-block';
    td.querySelector('.comm-edit-input').focus();
}

function cancelCommEdit(btn) {
    const td = btn.closest('td');
    const input = td.querySelector('.comm-edit-input');
    // Restore input to its original rendered value (stored as the input's default value)
    input.value = input.defaultValue;
    td.querySelector('.comm-display').style.display = 'inline';
    input.style.display = 'none';
    td.querySelector('.comm-edit-btn').style.display = 'inline-block';
    td.querySelector('.comm-save-btn').style.display = 'none';
    td.querySelector('.comm-cancel-btn').style.display = 'none';
}

function saveCommEdit(btn, recId, source) {
    const td = btn.closest('td');
    const newVal = parseFloat(td.querySelector('.comm-edit-input').value) || 0;
    const csrfInput = td.querySelector('input[name="csrf_token"]');
    const csrfToken = csrfInput ? csrfInput.value : '';
    btn.disabled = true;
    const fd = new FormData();
    fd.append('action', 'edit_therapist_commission');
    if (source === 'package_session') {
        fd.append('source', 'package_session');
        fd.append('aps_id', recId);
    } else {
        fd.append('at_id', recId);
    }
    fd.append('commission', newVal);
    fd.append('csrf_token', csrfToken);
    fetch(window.location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                location.reload();
            } else {
                alert(data.message || 'Hindi na-save.');
                btn.disabled = false;
            }
        })
        .catch(() => { alert('Network error.'); btn.disabled = false; });
}
</script>
<?php require_once 'admin_footer.php'; exit(); endif; ?>

<!-- ── STATS ──────────────────────────────────────────────────────────────── -->
<div class="stats-grid" style="grid-template-columns:repeat(5,1fr);margin-bottom:1.5rem;">
    <div class="stat-card green">
        <div class="stat-icon"></div>
        <div class="stat-number"><?php echo $on_duty; ?></div>
        <div class="stat-label">On Duty</div>
    </div>
    <div class="stat-card" style="border-top-color:var(--green);">
        <div class="stat-icon"></div>
        <div class="stat-number" style="color:var(--green);"><?php echo $available; ?></div>
        <div class="stat-label">Available</div>
    </div>
    <div class="stat-card rust">
        <div class="stat-icon"></div>
        <div class="stat-number"><?php echo $serving_now; ?></div>
        <div class="stat-label">Serving Now</div>
    </div>
    <div class="stat-card amber">
        <div class="stat-icon"></div>
        <div class="stat-number"><?php echo $on_break; ?></div>
        <div class="stat-label">On Break</div>
    </div>
    <div class="stat-card">
        <div class="stat-icon"></div>
        <div class="stat-number">₱<?php echo number_format($total_comm,2); ?></div>
        <div class="stat-label">Today's Commission</div>
    </div>
</div>

<div style="display:grid;grid-template-columns:1.5fr 1fr;gap:1.5rem;margin-bottom:1.5rem;">

<!-- ── TODAY'S ROTATION ROSTER ───────────────────────────────────────────── -->
<div class="panel">
    <div class="panel-header">
        <span class="panel-title">Today's Rotation — <?php echo date('F d, Y (l)'); ?></span>
        <?php if (count($today_roster) > 1): ?>
        <small style="color:var(--gray);font-size:0.73rem;">Drag to reorder · Resets daily</small>
        <?php endif; ?>
    </div>
    <div class="panel-body" style="padding:1rem;">

        <?php if (empty($today_roster)): ?>
        <div style="text-align:center;padding:2rem;color:var(--gray);">
            <div style="font-size:2.5rem;margin-bottom:0.5rem;"></div>
            <p>No therapists added for today yet.</p>
        </div>

        <?php else: ?>
        <div style="background:rgba(201,106,44,0.08);border:1px solid rgba(201,106,44,0.2);
                    border-radius:8px;padding:0.65rem 1rem;margin-bottom:1rem;font-size:0.78rem;color:var(--cream2);">
            <strong style="color:var(--gold);">Rotation queue</strong> —
            the next available therapist (not serving, not on break) is at the top.
            Drag cards to reorder.
        </div>

        <div id="rotationList">
        <?php foreach ($today_roster as $i => $r):

            // Determine status using junction table data
            if (!empty($r['time_out'])) {
                $status      = 'done';
                $statusLabel = 'Done';
                $statusColor = 'var(--amber)';
                $statusBg    = 'var(--amber-dim)';
                $cardBorder  = 'var(--border2)';
            } elseif ($r['is_on_break']) {
                $status      = 'break';
                $statusLabel = 'On Break';
                $statusColor = '#0070f3';
                $statusBg    = '#cfe2ff';
                $cardBorder  = '#0070f3';
            } elseif ($r['is_assigned']) {
                $status      = 'on_service';
                $statusLabel = 'On Service';
                $statusColor = '#fff';
                $statusBg    = '#dc3545';
                $cardBorder  = '#dc3545';
            } else {
                $status      = 'available';
                $statusLabel = 'Available';
                $statusColor = 'var(--green)';
                $statusBg    = 'var(--green-dim)';
                $cardBorder  = 'var(--green)';
            }

            // Highlight the very first available therapist (next in rotation)
            $isNext = ($next && $r['id'] === $next['id']);
        ?>
        <div class="rotation-card" data-id="<?php echo $r['id']; ?>"
             style="border:1px solid <?php echo $cardBorder; ?>;
                    border-radius:10px;padding:0.85rem;margin-bottom:0.6rem;
                    background:<?php echo $isNext ? 'rgba(25,135,84,0.06)' : 'var(--bg3)'; ?>;
                    cursor:grab;
                    <?php echo $status==='done' ? 'opacity:0.55;' : ''; ?>">

            <div style="display:flex;align-items:center;gap:0.75rem;">

                <!-- Queue number -->
                <div data-queue-num
                     style="width:28px;height:28px;border-radius:50%;
                            background:<?php echo $isNext ? 'var(--green)' : 'var(--brown)'; ?>;
                            display:flex;align-items:center;justify-content:center;
                            font-size:0.78rem;font-weight:700;
                            color:<?php echo $isNext ? '#fff' : 'var(--gold)'; ?>;
                            flex-shrink:0;">
                    <?php echo $i + 1; ?>
                </div>

                <?php if (count($today_roster) > 1): ?>
                <!-- Touch-friendly reorder buttons (mirrors drag-and-drop for touchscreens) -->
                <div style="display:flex;flex-direction:column;gap:0.15rem;flex-shrink:0;">
                    <button type="button" class="btn btn-secondary btn-sm move-up-btn"
                            style="font-size:0.6rem;padding:0.1rem 0.4rem;line-height:1;"
                            title="Move up">▲</button>
                    <button type="button" class="btn btn-secondary btn-sm move-down-btn"
                            style="font-size:0.6rem;padding:0.1rem 0.4rem;line-height:1;"
                            title="Move down">▼</button>
                </div>
                <?php endif; ?>

                <!-- Avatar -->
                <div style="width:36px;height:36px;border-radius:50%;
                            background:linear-gradient(135deg,var(--gold),var(--rust));
                            display:flex;align-items:center;justify-content:center;
                            font-size:0.9rem;font-weight:700;color:#fff;flex-shrink:0;">
                    <?php echo strtoupper(substr($r['full_name'], 0, 1)); ?>
                </div>

                <!-- Name + meta -->
                <div style="flex:1;min-width:0;">
                    <div style="display:flex;align-items:center;gap:0.4rem;">
                        <span style="font-weight:700;color:var(--brown);font-size:0.9rem;
                                     white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                            <?php echo htmlspecialchars($r['full_name']); ?>
                        </span>
                        <?php if ($isNext): ?>
                        <span style="font-size:0.65rem;background:var(--green);color:#fff;
                                     padding:0.1rem 0.45rem;border-radius:20px;font-weight:700;
                                     white-space:nowrap;flex-shrink:0;">
                            NEXT
                        </span>
                        <?php endif; ?>
                    </div>
                    <div style="font-size:0.7rem;color:var(--gray);margin-top:0.1rem;">
                        <?php echo htmlspecialchars($r['specialties'] ?: 'General'); ?>
                        &nbsp;·&nbsp; IN <?php echo $r['time_in'] ? date('g:i A', strtotime($r['time_in'])) : '—'; ?>
                        <?php if ($r['today_appts'] > 0): ?>
                        &nbsp;·&nbsp; <span style="color:var(--rust);"><?php echo $r['today_appts']; ?> appt<?php echo $r['today_appts']>1?'s':''; ?> today</span>
                        <?php endif; ?>
                    </div>

                    <!-- ── Specialty category tags ─────────────────────── -->
                    <?php $therapist_cats = $specialties_map[$r['therapist_id']] ?? []; ?>
                    <?php if (!empty($therapist_cats)): ?>
                    <div style="display:flex;flex-wrap:wrap;gap:0.3rem;margin-top:0.4rem;">
                        <?php foreach ($therapist_cats as $cat_name): ?>
                        <span style="background:rgba(201,106,44,0.15);color:var(--brown);
                                     border:1px solid rgba(201,106,44,0.35);
                                     padding:0.1rem 0.5rem;border-radius:20px;
                                     font-size:0.67rem;font-weight:600;white-space:nowrap;">
                            <?php echo htmlspecialchars($cat_name); ?>
                        </span>
                        <?php endforeach; ?>
                    </div>
                    <?php elseif (!empty($r['specialties'])): ?>
                    <div style="margin-top:0.3rem;">
                        <span style="background:rgba(100,100,100,0.1);color:var(--gray);
                                     padding:0.1rem 0.5rem;border-radius:20px;font-size:0.67rem;">
                            <?php echo htmlspecialchars($r['specialties']); ?>
                        </span>
                    </div>
                    <?php endif; ?>

                    <!-- Current assignment detail — only when assigned -->
                    <?php if ($status === 'assigned' && $r['current_service']): ?>
                    <div style="margin-top:0.35rem;display:inline-flex;align-items:center;gap:0.4rem;
                                font-size:0.7rem;background:rgba(169,79,29,0.12);
                                border:1px solid rgba(169,79,29,0.25);
                                border-radius:6px;padding:0.2rem 0.55rem;color:var(--rust);">
                        <span><?php echo htmlspecialchars($r['current_service']); ?></span>
                        <span style="opacity:0.6;">·</span>
                        <span><?php echo date('h:i A', strtotime($r['current_appt_time'])); ?></span>
                        <span style="opacity:0.6;">·</span>
                        <span><?php echo htmlspecialchars($r['current_customer']); ?></span>
                        <?php if ($r['current_people'] > 1): ?>
                        <span style="opacity:0.6;">·</span>
                        <span><?php echo $r['current_people']; ?> pax</span>
                        <?php endif; ?>
                        <?php if ($r['current_appt_id']): ?>
                        <a href="appointments.php?highlight=<?php echo $r['current_appt_id']; ?>"
                           style="color:var(--gold);text-decoration:none;font-weight:700;" title="View appointment">↗</a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Status badge -->
                <span style="background:<?php echo $statusBg; ?>;color:<?php echo $statusColor; ?>;
                             font-size:0.72rem;font-weight:700;padding:0.25rem 0.6rem;
                             border-radius:20px;flex-shrink:0;white-space:nowrap;">
                    <?php echo $statusLabel; ?>
                </span>

                <!-- Actions -->
                <div style="display:flex;gap:0.3rem;flex-shrink:0;">
                    <a href="therapists.php?history=<?php echo $r['therapist_id']; ?>"
                       class="btn btn-secondary btn-sm"
                       style="font-size:0.72rem;padding:0.25rem 0.5rem;"
                       title="View history">History</a>
                    <form method="POST" action="therapists.php" style="display:inline;margin:0;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action"       value="toggle_break">
                        <input type="hidden" name="attendance_id" value="<?php echo $r['id']; ?>">
                        <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
                        <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>"
                                class="btn btn-sm <?php echo $r['is_on_break'] ? 'btn-primary' : 'btn-secondary'; ?>"
                                style="font-size:0.72rem;padding:0.25rem 0.5rem;"
                                title="<?php echo $r['is_on_break'] ? 'End break' : 'Set on break'; ?>"
                                <?php if (is_cashier()): ?>onclick="openPinGate('<?php echo $r['is_on_break'] ? 'End Break' : 'Set Break'; ?>',this.closest('form'))"<?php endif; ?>>
                            Break
                        </button>
                    </form>
                    <form method="POST" action="therapists.php" style="display:inline;margin:0;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action"        value="remove_today">
                        <input type="hidden" name="attendance_id" value="<?php echo $r['id']; ?>">
                        <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
                        <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>"
                                class="btn btn-danger btn-sm" style="font-size:0.72rem;padding:0.25rem 0.5rem;"
                                <?php if (is_cashier()): ?>onclick="uiConfirm('Remove <?php echo htmlspecialchars(addslashes($r['full_name'])); ?> from today?').then(ok=>{if(!ok)return;openPinGate('Remove From Today',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Remove <?php echo htmlspecialchars(addslashes($r['full_name'])); ?> from today?').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>
                            ✕
                        </button>
                    </form>
                </div>
            </div>

            <!-- Checkout row only — commission is now set in Appointments after completion -->
            <div style="display:flex;gap:0.5rem;align-items:center;margin-top:0.65rem;
                        padding-top:0.65rem;border-top:1px solid var(--border2);flex-wrap:wrap;">
                <?php if (empty($r['time_out'])): ?>
                <form method="POST" action="therapists.php" style="display:inline;margin:0;">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action"        value="check_out">
                    <input type="hidden" name="attendance_id" value="<?php echo $r['id']; ?>">
                    <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
                    <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>"
                            class="btn btn-secondary btn-sm" style="font-size:0.75rem;"
                            <?php if (is_cashier()): ?>onclick="uiConfirm('Check out <?php echo htmlspecialchars(addslashes($r['full_name'])); ?>?').then(ok=>{if(!ok)return;openPinGate('Check Out Therapist',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Check out <?php echo htmlspecialchars(addslashes($r['full_name'])); ?>?').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>
                        Out
                    </button>
                </form>
                <?php else: ?>
                <span style="font-size:0.72rem;color:var(--gray);">
                    Checked out <?php echo date('g:i A', strtotime($r['time_out'])); ?>
                </span>
                <?php endif; ?>
            </div>

        </div>
        <?php endforeach; ?>
        </div>

        <form method="POST" id="rotationForm">
        <?php echo csrf_field(); ?>
        <!-- Hidden rotation inputs -->
        <div id="rotationInputs"></div>
        <?php if (count($today_roster) > 1): ?>
        <button type="submit" name="reorder" id="saveRotationBtn"
                class="btn btn-primary btn-sm" style="margin-top:0.75rem;width:100%;">
            Save New Rotation Order
        </button>
        <?php endif; ?>
        </form>
        <?php endif; ?>
    </div>
</div>

<!-- ── RIGHT COLUMN: Add form + Next in rotation ─────────────────────────── -->
<div style="display:flex;flex-direction:column;gap:1.25rem;">

    <!-- Next in Rotation highlight card -->
    <div class="panel">
        <div class="panel-header"><span class="panel-title">Next in Rotation</span></div>
        <div class="panel-body" style="padding:1rem;">
            <?php if ($next): ?>
            <div style="display:flex;align-items:center;gap:0.75rem;
                        background:rgba(25,135,84,0.07);border:1px solid rgba(25,135,84,0.2);
                        border-radius:10px;padding:0.9rem;">
                <div style="width:44px;height:44px;border-radius:50%;
                            background:linear-gradient(135deg,var(--gold),var(--rust));
                            display:flex;align-items:center;justify-content:center;
                            font-size:1.1rem;font-weight:700;color:#fff;flex-shrink:0;">
                    <?php echo strtoupper(substr($next['full_name'], 0, 1)); ?>
                </div>
                <div>
                    <div style="font-weight:700;color:var(--green);font-size:1rem;">
                        <?php echo htmlspecialchars($next['full_name']); ?>
                    </div>
                    <div style="font-size:0.75rem;color:var(--gray);">
                        <?php echo htmlspecialchars($next['specialties'] ?: 'General'); ?>
                        &nbsp;·&nbsp; In since <?php echo $next['time_in'] ? date('g:i A', strtotime($next['time_in'])) : '—'; ?>
                    </div>
                    <div style="font-size:0.72rem;color:var(--green);margin-top:0.2rem;font-weight:600;">
                        Ready for next appointment
                    </div>
                </div>
            </div>
            <?php else: ?>
            <div style="text-align:center;padding:1.25rem;color:var(--gray);font-size:0.85rem;">
                <div style="font-size:1.8rem;margin-bottom:0.4rem;"></div>
                No therapist available right now.<br>
                <small>All are serving, on break, or checked out.</small>
            </div>
            <?php endif; ?>

            <!-- Quick availability summary -->
            <?php if (!empty($today_roster)): ?>
            <div style="margin-top:0.85rem;display:flex;gap:0.5rem;flex-wrap:wrap;">
                <?php foreach ($today_roster as $r):
                    if (!empty($r['time_out'])) { $dot='#888'; $tip='Checked out'; }
                    elseif ($r['is_on_break'])  { $dot='#f59e0b'; $tip='On break'; }
                    elseif ($r['is_assigned'])  { $dot='#dc3545'; $tip='On Service'; }
                    else                        { $dot='var(--green)'; $tip='Available'; }
                ?>
                <div title="<?php echo htmlspecialchars($r['full_name']); ?> — <?php echo $tip; ?>"
                     style="display:flex;align-items:center;gap:0.3rem;font-size:0.72rem;color:var(--gray);
                            background:var(--bg3);border-radius:20px;padding:0.2rem 0.55rem;
                            border:1px solid var(--border2);">
                    <span style="width:7px;height:7px;border-radius:50%;background:<?php echo $dot; ?>;flex-shrink:0;"></span>
                    <?php echo htmlspecialchars(explode(' ', $r['full_name'])[0]); ?>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Quick check-in: tap a name to put them on today's roster -->
    <?php
    $_qc_on = []; // therapist_id => [attendance id, time in, time out, queue position]
    foreach ($today_roster as $_i => $_r) {
        $_qc_on[(int)$_r['therapist_id']] = ['aid' => (int)$_r['id'], 'tin' => $_r['time_in'], 'out' => !empty($_r['time_out']), 'q' => $_i + 1];
    }
    ?>
    <style>
    .qc-tools { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-bottom:10px; }
    .qc-search { position:relative; flex:1 1 160px; min-width:0; margin:0; }
    .qc-search svg { position:absolute; left:10px; top:50%; transform:translateY(-50%); width:15px; height:15px; color:var(--gray); }
    .qc-search input { width:100%; min-height:38px; border:1px solid var(--border2); border-radius:10px; padding:0 10px 0 32px; background:var(--bg3); color:var(--brown); font-size:0.85rem; margin:0; }
    .qc-field { display:flex; align-items:center; gap:6px; font-size:0.75rem; font-weight:700; color:var(--gray); margin:0; }
    .qc-field input { min-height:38px; border:1px solid var(--border2); border-radius:10px; padding:0 8px; background:var(--bg3); color:var(--brown); font-size:0.85rem; margin:0; width:auto; }
    .qc-field input[type=password] { width:74px; text-align:center; letter-spacing:.3em; }
    .qc-hint { font-size:0.75rem; color:var(--gray); margin:0 0 10px; line-height:1.45; }
    .qc-hint b { color:var(--green); }
    .qc-err { background:#FBE3E0; color:#A3261B; border-radius:10px; padding:7px 10px; font-weight:700; font-size:0.8rem; margin-bottom:10px; }
    .qc-names { display:grid; grid-template-columns:repeat(auto-fill, minmax(140px, 1fr)); gap:8px; }
    .qc-nm { display:flex; align-items:center; gap:8px; text-align:left; min-height:58px; padding:8px 10px; border-radius:12px; border:1.5px solid var(--border2); background:var(--bg2, #fff); color:var(--brown); cursor:pointer; font:inherit; transition:background .15s, border-color .15s, transform .1s; width:100%; }
    .qc-nm:hover { border-color:var(--brown); }
    .qc-nm:active { transform:scale(.98); }
    .qc-av { width:34px; height:34px; border-radius:50%; background:var(--bg3); color:var(--brown); display:grid; place-items:center; font-weight:800; font-size:0.8rem; flex:none; }
    .qc-t { min-width:0; }
    .qc-t b { display:block; font-size:0.86rem; line-height:1.2; overflow-wrap:anywhere; }
    .qc-t small { display:block; font-size:0.7rem; color:var(--gray); line-height:1.3; }
    .qc-nm.on { background:var(--green-dim, #DDF1E6); border-color:var(--green, #198754); }
    .qc-nm.on .qc-av { background:var(--green, #198754); color:#fff; }
    .qc-nm.on .qc-t small { color:var(--green, #198754); font-weight:700; }
    .qc-nm.out { background:var(--bg3); border-color:var(--border); cursor:default; }
    .qc-nm.busy { opacity:.55; pointer-events:none; }
    .qc-empty { grid-column:1/-1; text-align:center; color:var(--gray); padding:14px; font-size:0.85rem; }
    .qc-toast { position:fixed; left:50%; bottom:calc(20px + env(safe-area-inset-bottom, 0px)); transform:translateX(-50%); background:#3B2A1A; color:#fff; padding:10px 14px; border-radius:12px; font-weight:700; font-size:0.88rem; z-index:9000; display:flex; gap:12px; align-items:center; max-width:calc(100% - 32px); box-shadow:0 10px 26px rgba(0,0,0,.25); }
    .qc-toast button { background:transparent; border:1px solid rgba(255,255,255,.5); color:#fff; border-radius:8px; padding:4px 10px; font-weight:800; cursor:pointer; }
    #qcPanel [hidden], .qc-toast[hidden] { display:none !important; }
    </style>
    <div class="panel" id="qcPanel">
        <div class="panel-header"><span class="panel-title">Check In for Today</span><small style="color:var(--gray);font-size:0.72rem;">Tap a name</small></div>
        <div class="panel-body" style="padding:1rem;">
            <div class="qc-tools">
                <label class="qc-search"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                    <input type="search" id="qcQ" name="qc_find_<?php echo bin2hex(random_bytes(3)); ?>" placeholder="Find a name…" aria-label="Find a therapist" autocomplete="off" readonly onfocus="this.removeAttribute('readonly');"></label>
                <label class="qc-field">Time in <input type="time" id="qcTime" value="<?php echo date('H:i'); ?>"></label>
                <?php if (is_cashier()): ?><label class="qc-field">Your PIN <input type="password" id="qcPin" maxlength="4" inputmode="numeric" autocomplete="off" aria-label="Your 4-digit PIN"></label><?php endif; ?>
            </div>
            <div class="qc-err" id="qcErr" role="alert" hidden></div>
            <p class="qc-hint">Green = <b>on today's roster</b>. One tap checks them in at the time above.
                New therapist? Add them in <a href="staff.php?tab=therapists" style="color:var(--rust);font-weight:700;">Staff → Therapists</a>.</p>
            <div class="qc-names" id="qcNames">
                <?php foreach ($all_therapists as $th):
                    $tid = (int)$th['id']; $st = $_qc_on[$tid] ?? null;
                    $ini = strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($th['full_name'])), 0, 2))));
                    $cls = $st ? ($st['out'] ? ' out' : ' on') : '';
                    $sub = $st ? ($st['out'] ? 'Checked out' : '✓ In ' . date('g:i A', strtotime($st['tin'])) . ' · #' . $st['q'])
                               : ($th['specialties'] ?: ($th['avg_rating'] ? number_format($th['avg_rating'], 1) . '★' : 'Tap to check in'));
                ?>
                <button type="button" class="qc-nm<?php echo $cls; ?>" data-tid="<?php echo $tid; ?>"
                        data-aid="<?php echo $st ? $st['aid'] : ''; ?>" data-name="<?php echo htmlspecialchars($th['full_name']); ?>"
                        aria-pressed="<?php echo $st && !$st['out'] ? 'true' : 'false'; ?>">
                    <span class="qc-av" aria-hidden="true"><?php echo $st && !$st['out'] ? '✓' : htmlspecialchars($ini); ?></span>
                    <span class="qc-t"><b><?php echo htmlspecialchars($th['full_name']); ?></b><small><?php echo htmlspecialchars(mb_strimwidth($sub, 0, 40, '…')); ?></small></span>
                </button>
                <?php endforeach; ?>
                <?php if (empty($all_therapists)): ?><div class="qc-empty">No therapists yet. Add them in Staff → Therapists.</div><?php endif; ?>
            </div>
            <form id="qcForm" hidden><?php echo csrf_field(); ?></form>
        </div>
    </div>
    <div class="qc-toast" id="qcToast" role="status" hidden><span id="qcToastMsg"></span><button type="button" id="qcUndo">Undo</button></div>
    <script>
    (function () {
        var names = document.getElementById('qcNames'), err = document.getElementById('qcErr');
        var toast = document.getElementById('qcToast'), toastMsg = document.getElementById('qcToastMsg'), undoBtn = document.getElementById('qcUndo');
        var pinEl = document.getElementById('qcPin');
        var csrf = document.querySelector('#qcForm input[name="csrf_token"]').value;
        var reloadTimer = null, toastTimer = null, last = null, pending = 0;

        // Refresh the page a few seconds after the last tap so Today's Rotation,
        // the stats and the live resource grid show the new roster.
        function scheduleReload() {
            clearTimeout(reloadTimer);
            reloadTimer = setTimeout(function () { if (!pending) location.reload(); else scheduleReload(); }, 6000);
        }
        function showErr(m) { err.textContent = m || ''; err.hidden = !m; }
        function showToast(m, canUndo) {
            toastMsg.textContent = m; undoBtn.hidden = !canUndo; toast.hidden = false;
            clearTimeout(toastTimer); toastTimer = setTimeout(function () { toast.hidden = true; last = null; }, 5500);
        }
        function post(fields) {
            var fd = new FormData();
            fd.append('csrf_token', csrf);
            Object.keys(fields).forEach(function (k) { fd.append(k, fields[k]); });
            if (pinEl) fd.append('pin', pinEl.value.trim());
            return fetch('therapists.php', { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) { return r.text(); })
                .then(function (html) { return new DOMParser().parseFromString(html, 'text/html'); });
        }
        function needPin() {
            if (pinEl && !/^\d{4}$/.test(pinEl.value.trim())) { showErr('Type your 4-digit PIN first, then tap the name.'); pinEl.focus(); return true; }
            return false;
        }

        names.addEventListener('click', function (e) {
            var b = e.target.closest('.qc-nm'); if (!b) return;
            var name = b.dataset.name;
            showErr('');
            if (b.classList.contains('out')) { showToast(name + ' already checked out today.'); return; }
            if (b.classList.contains('on')) { showToast(name + ' is already on today\'s roster.'); return; }
            if (needPin()) return;
            b.classList.add('busy'); pending++;
            post({ add_today: '1', existing_therapist_id: b.dataset.tid, time_in: document.getElementById('qcTime').value })
                .then(function (doc) {
                    var bad = doc.querySelector('.alert-danger');
                    var fresh = doc.querySelector('.qc-nm[data-tid="' + b.dataset.tid + '"]');
                    if (bad || !fresh || !fresh.classList.contains('on')) {
                        b.classList.remove('busy');
                        showErr(bad ? bad.textContent.trim() : 'Could not check in ' + name + '. Please try again.');
                        return;
                    }
                    var nb = document.importNode(fresh, true);
                    b.replaceWith(nb);
                    last = nb;
                    showToast(name + ' checked in.', true);
                    scheduleReload();
                })
                .catch(function () { b.classList.remove('busy'); showErr('No connection. ' + name + ' was not checked in.'); })
                .then(function () { pending--; });
        });

        undoBtn.addEventListener('click', function () {
            var b = last; if (!b || !b.dataset.aid) return;
            if (needPin()) return;
            toast.hidden = true; last = null; b.classList.add('busy'); pending++;
            post({ action: 'remove_today', attendance_id: b.dataset.aid })
                .then(function (doc) {
                    var bad = doc.querySelector('.alert-danger');
                    var fresh = doc.querySelector('.qc-nm[data-tid="' + b.dataset.tid + '"]');
                    if (bad || !fresh || fresh.classList.contains('on')) { b.classList.remove('busy'); showErr(bad ? bad.textContent.trim() : 'Could not undo. Use ✕ in Today\'s Rotation.'); return; }
                    b.replaceWith(document.importNode(fresh, true));
                    showToast(b.dataset.name + ' removed from today\'s roster.');
                    scheduleReload();
                })
                .catch(function () { b.classList.remove('busy'); showErr('No connection. Undo did not go through.'); })
                .then(function () { pending--; });
        });

        document.getElementById('qcQ').addEventListener('input', function () {
            var q = this.value.trim().toLowerCase();
            names.querySelectorAll('.qc-nm').forEach(function (b) { b.hidden = q && b.dataset.name.toLowerCase().indexOf(q) < 0; });
        });
    })();
    </script>

</div><!-- end right column -->
</div><!-- end grid -->

<div id="resourceGridContainer" style="margin-bottom:1.5rem;"><?php require_once __DIR__ . '/_resource_grid.php'; echo render_resource_grid_html($conn); ?></div>
<?php include __DIR__ . '/_resource_grid_js.php'; ?>

<script>
// ── Drag to reorder rotation ──────────────────────────────────────────────────
const list    = document.getElementById('rotationList');
const saveBtn = document.getElementById('saveRotationBtn');
const inputs  = document.getElementById('rotationInputs');
let dragging  = null;

if (list) {
    list.addEventListener('dragstart', e => {
        dragging = e.target.closest('.rotation-card');
        if (dragging) dragging.style.opacity = '0.45';
    });
    list.addEventListener('dragend', e => {
        if (dragging) dragging.style.opacity = '';
        dragging = null;
        updateRotationInputs();
        refreshMoveButtons();
    });
    list.addEventListener('dragover', e => {
        e.preventDefault();
        const card = e.target.closest('.rotation-card');
        if (card && card !== dragging) {
            const rect = card.getBoundingClientRect();
            const mid  = rect.top + rect.height / 2;
            if (e.clientY < mid) list.insertBefore(dragging, card);
            else list.insertBefore(dragging, card.nextSibling);
        }
    });
    document.querySelectorAll('.rotation-card').forEach(card => {
        card.setAttribute('draggable', true);
    });

    // Touch-friendly alternative: ▲/▼ buttons swap a card with its neighbor
    list.addEventListener('click', e => {
        const upBtn   = e.target.closest('.move-up-btn');
        const downBtn = e.target.closest('.move-down-btn');
        if (!upBtn && !downBtn) return;
        const card = e.target.closest('.rotation-card');
        if (!card) return;
        if (upBtn) {
            const prev = card.previousElementSibling;
            if (prev) list.insertBefore(card, prev);
        } else {
            const next = card.nextElementSibling;
            if (next) list.insertBefore(next, card);
        }
        updateRotationInputs();
        refreshMoveButtons();
    });
}

// Populate hidden inputs on page load so Save always works
updateRotationInputs();
refreshMoveButtons();

function updateRotationInputs() {
    if (!inputs) return;
    inputs.innerHTML = '';
    document.querySelectorAll('.rotation-card').forEach((card, i) => {
        const inp = document.createElement('input');
        inp.type  = 'hidden';
        inp.name  = 'rotation_ids[]';
        inp.value = card.dataset.id;
        inputs.appendChild(inp);
        // Update visible queue number
        const num = card.querySelector('[data-queue-num]');
        if (num) num.textContent = i + 1;
    });
}

function refreshMoveButtons() {
    const cards = document.querySelectorAll('.rotation-card');
    cards.forEach((card, i) => {
        const up   = card.querySelector('.move-up-btn');
        const down = card.querySelector('.move-down-btn');
        if (up)   up.disabled   = (i === 0);
        if (down) down.disabled = (i === cards.length - 1);
    });
}
</script>


<?php require_once 'admin_footer.php'; ?>