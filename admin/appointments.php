<?php
require_once '../config.php';
redirect_if_not_admin();
require_once __DIR__ . '/../notify.php';
require_once __DIR__ . '/_book_now.php';
require_once __DIR__ . '/_sell_product.php';
ensure_upgrade_voucher_columns($conn);

// ── Book Now groups: orders.booking_group links every order one Dashboard
//    Book Now booking created (one per guest service), for "Pay for group".
book_now_ensure_schema($conn);
if (($_GET['ajax'] ?? '') === 'group_bill') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['guests' => book_now_group_bill($conn, (string)($_GET['group'] ?? ''))]);
    exit();
}

// ── 2-Session Package linking column — this file references session_group_id
//    directly in SQL (cancel/check-in handlers), so it must self-heal it
//    regardless of whether walkin.php's own copy of this line has run yet.
$conn->query("ALTER TABLE appointments ADD COLUMN IF NOT EXISTS session_group_id INT NULL DEFAULT NULL, ADD INDEX IF NOT EXISTS idx_session_group (session_group_id)");

// ── Session-Count Packages: N-session package support, layered on top of
//    Duration Options. This file reads service_durations.session_count and
//    reads/writes appointment_sessions / daily_report_session_commission_rows
//    directly, so self-heal all three regardless of load order. Completely
//    independent of session_group_id above — that feature stays as-is.
$conn->query("CREATE TABLE IF NOT EXISTS service_durations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    service_id INT NOT NULL,
    duration_minutes INT NOT NULL,
    regular_price DECIMAL(10,2) NOT NULL,
    promo_price DECIMAL(10,2) NOT NULL,
    UNIQUE KEY uq_service_duration (service_id, duration_minutes),
    CONSTRAINT fk_service_durations_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
$conn->query("ALTER TABLE service_durations ADD COLUMN IF NOT EXISTS price_mode ENUM('regular','promo') NOT NULL DEFAULT 'regular' AFTER promo_price");
$conn->query("ALTER TABLE service_durations ADD COLUMN IF NOT EXISTS promo_start_time TIME NULL AFTER price_mode");
$conn->query("ALTER TABLE service_durations ADD COLUMN IF NOT EXISTS promo_end_time TIME NULL AFTER promo_start_time");
$conn->query("ALTER TABLE service_durations ADD COLUMN IF NOT EXISTS session_count INT NOT NULL DEFAULT 1 AFTER duration_minutes");
$_scu_idx  = $conn->query("SHOW INDEX FROM service_durations WHERE Key_name = 'uq_service_duration'");
$_scu_cols = $_scu_idx ? array_column($_scu_idx->fetch_all(MYSQLI_ASSOC), 'Column_name') : [];
if ($_scu_cols && !in_array('session_count', $_scu_cols)) {
    $conn->query("ALTER TABLE service_durations DROP INDEX uq_service_duration, ADD UNIQUE KEY uq_service_duration (service_id, duration_minutes, session_count)");
}
unset($_scu_idx, $_scu_cols);
$conn->query("CREATE TABLE IF NOT EXISTS appointment_sessions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT NOT NULL,
    session_number INT NOT NULL,
    session_date DATETIME NULL,
    therapist_id INT NULL,
    duration_minutes INT NOT NULL,
    status ENUM('not_scheduled','scheduled','checked_in','completed') NOT NULL DEFAULT 'not_scheduled',
    commission DECIMAL(10,2) NULL,
    checked_in_at DATETIME NULL,
    completed_at DATETIME NULL,
    completed_by INT NULL,
    completed_by_name VARCHAR(120) NULL,
    UNIQUE KEY uq_appt_session (appointment_id, session_number),
    CONSTRAINT fk_appt_sessions_appt FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    CONSTRAINT fk_appt_sessions_therapist FOREIGN KEY (therapist_id) REFERENCES therapists(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
$conn->query("CREATE TABLE IF NOT EXISTS daily_report_session_commission_rows (
    id INT AUTO_INCREMENT PRIMARY KEY,
    appointment_id INT NOT NULL,
    appointment_session_id INT NOT NULL,
    report_date DATE NOT NULL,
    therapist_id INT NULL,
    therapist_name VARCHAR(120) NULL,
    service_label VARCHAR(255) NOT NULL,
    customer_name VARCHAR(120) NULL,
    commission DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_drscr_date (report_date),
    CONSTRAINT fk_drscr_appt FOREIGN KEY (appointment_id) REFERENCES appointments(id) ON DELETE CASCADE,
    CONSTRAINT fk_drscr_sess FOREIGN KEY (appointment_session_id) REFERENCES appointment_sessions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// ── Ensure PayMongo columns exist on appointment_extra_services ───────────────
foreach ([
    "paymongo_reference VARCHAR(100) NULL DEFAULT NULL",
    "paymongo_method    VARCHAR(20)  NULL DEFAULT NULL",
    "service_duration_id INT NULL DEFAULT NULL",
    // Session-count packages added as an extra (e.g. a 2-session Exilis-Arms
    // package added on top of a main booking) get one appointment_extra_services
    // row PER SESSION, each its own split of the package price/commission,
    // grouped by extra_group_id (anchored to the first session's own id, same
    // convention as appointments.session_group_id). session_status tracks
    // whether THAT specific session has actually been rendered yet, completely
    // independent of payment_status -- the whole package is paid for together
    // when the appointment itself is paid, same as always; session_status is
    // purely "has this one session happened", so a later session can be marked
    // done on a future visit without re-billing anything.
    "session_number    INT NOT NULL DEFAULT 1",
    "total_sessions    INT NOT NULL DEFAULT 1",
    "extra_group_id    INT NULL DEFAULT NULL",
    "session_status    ENUM('pending','completed') NOT NULL DEFAULT 'completed'",
    "session_completed_by      INT NULL DEFAULT NULL",
    "session_completed_by_name VARCHAR(120) NULL DEFAULT NULL",
    "session_completed_at      DATETIME NULL DEFAULT NULL",
] as $_aes_col) {
    $_col_name = explode(' ', trim($_aes_col))[0];
    $_chk = $conn->query("SHOW COLUMNS FROM appointment_extra_services LIKE '$_col_name'");
    if ($_chk && $_chk->num_rows === 0) {
        $conn->query("ALTER TABLE appointment_extra_services ADD COLUMN $_aes_col");
    }
}
unset($_aes_col, $_col_name, $_chk);

// ── BACKFILL: split pre-existing multi-session extras into session rows ───────
// Any appointment_extra_services row added before the session-splitting
// feature above went live is still sitting as a single total_sessions=1 row
// even though its own service_duration_id points to a session_count>1
// package (e.g. a 2-session Exilis-Arms extra added right before this
// deployed) -- it never got the per-session split, so no session badge or
// Mark Session Complete button shows for it. One-time, idempotent: only
// matches rows still at total_sessions=1 with a qualifying duration, so it's
// a no-op once a row has already been split (by this or the add handler).
$_aes_backfill_q = $conn->query("
    SELECT aes.id, aes.appointment_id, aes.service_id, aes.therapist_id, aes.person_label,
           aes.charged_price, aes.commission, aes.rate_type, aes.payment_method, aes.payment_status,
           aes.notes, aes.added_by, aes.paymongo_reference, aes.paymongo_method, aes.service_duration_id,
           aes.created_at, sd.session_count,
           u.full_name AS added_by_name
    FROM appointment_extra_services aes
    JOIN service_durations sd ON sd.id = aes.service_duration_id
    LEFT JOIN users u ON u.id = aes.added_by
    WHERE aes.total_sessions = 1 AND sd.session_count > 1
");
if ($_aes_backfill_q) {
    foreach ($_aes_backfill_q->fetch_all(MYSQLI_ASSOC) as $_bf) {
        $_bf_n       = (int)$_bf['session_count'];
        $_bf_charged = round((float)$_bf['charged_price'] / $_bf_n, 2);
        $_bf_comm    = round((float)$_bf['commission']    / $_bf_n, 2);
        $_bf_by_name = $_bf['added_by_name'] ?: 'Admin';

        // Session 1 — already rendered (this row existed before the feature,
        // so whatever it represented already happened); attribute it to
        // whoever added it, at the time it was added, same reasoning the add
        // handler itself uses for a fresh session 1.
        $_bf_upd = $conn->prepare("
            UPDATE appointment_extra_services
            SET charged_price=?, commission=?, session_number=1, total_sessions=?,
                extra_group_id=id, session_status='completed',
                session_completed_by=?, session_completed_by_name=?, session_completed_at=?
            WHERE id=?
        ");
        $_bf_upd->bind_param("ddiissi", $_bf_charged, $_bf_comm, $_bf_n, $_bf['added_by'], $_bf_by_name, $_bf['created_at'], $_bf['id']);
        $_bf_upd->execute(); $_bf_upd->close();

        // Sessions 2..N — not yet rendered, same as a fresh add's later sessions.
        for ($_bf_sn = 2; $_bf_sn <= $_bf_n; $_bf_sn++) {
            $_bf_ins = $conn->prepare("
                INSERT INTO appointment_extra_services
                    (appointment_id, service_id, therapist_id, person_label, charged_price, commission,
                     rate_type, payment_method, payment_status, notes, added_by, paymongo_reference, paymongo_method,
                     service_duration_id, session_number, total_sessions, extra_group_id, session_status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
            ");
            $_bf_ins->bind_param("iiisddssssissiiii",
                $_bf['appointment_id'], $_bf['service_id'], $_bf['therapist_id'], $_bf['person_label'],
                $_bf_charged, $_bf_comm, $_bf['rate_type'], $_bf['payment_method'], $_bf['payment_status'],
                $_bf['notes'], $_bf['added_by'], $_bf['paymongo_reference'], $_bf['paymongo_method'],
                $_bf['service_duration_id'], $_bf_sn, $_bf_n, $_bf['id']);
            $_bf_ins->execute(); $_bf_ins->close();
        }
    }
}
unset($_aes_backfill_q, $_bf, $_bf_n, $_bf_charged, $_bf_comm, $_bf_by_name, $_bf_upd, $_bf_sn, $_bf_ins);

// ── Ensure action tracking columns exist ──────────────────────────────────────
foreach ([
    "completed_by      INT NULL DEFAULT NULL",
    "completed_by_name VARCHAR(120) NULL DEFAULT NULL",
    "declined_by       INT NULL DEFAULT NULL",
    "declined_by_name  VARCHAR(120) NULL DEFAULT NULL",
    "cancelled_by      INT NULL DEFAULT NULL",
    "cancelled_by_name VARCHAR(120) NULL DEFAULT NULL",
    "rescheduled_by    INT NULL DEFAULT NULL",
    "rescheduled_by_name VARCHAR(120) NULL DEFAULT NULL",
    "rescheduled_at             DATETIME     NULL DEFAULT NULL",
    "has_therapist_conflict     TINYINT(1)   NOT NULL DEFAULT 0",
    "therapist_conflict_details TEXT         NULL",
] as $col_def) {
    $col_name = explode(' ', trim($col_def))[0];
    $chk = $conn->query("SHOW COLUMNS FROM appointments LIKE '$col_name'");
    if ($chk && $chk->num_rows === 0) {
        $conn->query("ALTER TABLE appointments ADD COLUMN $col_def");
    }
}

// ── Ensure completion-discount columns exist on orders ────────────────────────
foreach ([
    "completion_discount_type   VARCHAR(20)   NOT NULL DEFAULT 'none'",
    "completion_discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00",
    "completion_voucher_type    VARCHAR(10)   NULL DEFAULT NULL",
    "completion_voucher_value   DECIMAL(10,2) NOT NULL DEFAULT 0.00",
] as $_ocd_col) {
    $_ocd_name = explode(' ', trim($_ocd_col))[0];
    $_ocd_chk  = $conn->query("SHOW COLUMNS FROM orders LIKE '$_ocd_name'");
    if ($_ocd_chk && $_ocd_chk->num_rows === 0) {
        $conn->query("ALTER TABLE orders ADD COLUMN $_ocd_col");
    }
}
unset($_ocd_col, $_ocd_name, $_ocd_chk);

// ── Allow NULL on appointment_therapists.therapist_id so "Any Available"
//    (therapist_id=NULL) can be stored without violating the FK constraint ────
$_at_chk = $conn->query("SHOW COLUMNS FROM appointment_therapists LIKE 'therapist_id'");
if ($_at_chk) {
    $_at_col = $_at_chk->fetch_assoc();
    if ($_at_col && $_at_col['Null'] === 'NO') {
        $conn->query("ALTER TABLE appointment_therapists MODIFY COLUMN therapist_id INT(11) NULL DEFAULT NULL");
    }
}
unset($_at_chk, $_at_col);

// ── Allow NULL on appointment_extra_services.therapist_id (same FK reason) ────
$_aes_tid_chk = $conn->query("SHOW COLUMNS FROM appointment_extra_services LIKE 'therapist_id'");
if ($_aes_tid_chk) {
    $_aes_tid_col = $_aes_tid_chk->fetch_assoc();
    if ($_aes_tid_col && $_aes_tid_col['Null'] === 'NO') {
        $conn->query("ALTER TABLE appointment_extra_services MODIFY COLUMN therapist_id INT(11) NULL DEFAULT NULL");
    }
}
unset($_aes_tid_chk, $_aes_tid_col);

// ── Add 'swiper' to orders.payment_method enum if not already present ─────────
$_pm_col = $conn->query("SHOW COLUMNS FROM orders LIKE 'payment_method'");
if ($_pm_col) {
    $_pm_row = $_pm_col->fetch_assoc();
    if ($_pm_row && strpos($_pm_row['Type'], 'swiper') === false) {
        $conn->query("ALTER TABLE orders MODIFY COLUMN payment_method ENUM('cash','online','gcash','maya','qrph','bank','card','bpi_debit','bpi_credit','onsite','swiper') NULL DEFAULT NULL");
    }
}
unset($_pm_col, $_pm_row);

// ── Add person_slot to appointment_therapists for per-slot independent saves ──
$_ps_chk = $conn->query("SHOW COLUMNS FROM appointment_therapists LIKE 'person_slot'");
if ($_ps_chk && $_ps_chk->num_rows === 0) {
    $conn->query("ALTER TABLE appointment_therapists ADD COLUMN person_slot INT NOT NULL DEFAULT 1");
}
unset($_ps_chk);

// ── Add therapist_selected flag to appointment_extra_services ─────────────────
// Distinguishes "Any Available (NULL, intentionally chosen)" from
// "untouched default NULL" so approve_pending can verify all extras were set.
$_ts_chk = $conn->query("SHOW COLUMNS FROM appointment_extra_services LIKE 'therapist_selected'");
if ($_ts_chk && $_ts_chk->num_rows === 0) {
    $conn->query("ALTER TABLE appointment_extra_services ADD COLUMN therapist_selected TINYINT(1) NOT NULL DEFAULT 0");
}
unset($_ts_chk);


// ── AJAX: VERIFY PIN (for approve modal) ─────────────────────────────────────
if (isset($_POST['verify_pin_only'])) {
    header('Content-Type: application/json');
    $uid  = (int)($_SESSION['user_id'] ?? 0);
    $role = $_SESSION['admin_role'] ?? '';
    if ($role !== 'cashier') {
        echo json_encode(['ok' => true, 'name' => $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin']);
        exit();
    }
    $entered = trim($_POST['pin'] ?? '');
    if (!ctype_digit($entered) || strlen($entered) !== 4) {
        echo json_encode(['ok' => false, 'error' => 'Invalid PIN format.']); exit();
    }
    // FIXED: Bug 1 — query receptionist_pins by entered PIN, not users.cashier_pin
    $stmt = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
    $stmt->bind_param("s", $entered); $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc(); $stmt->close();
    if (!$row) {
        echo json_encode(['ok' => false, 'error' => 'Incorrect PIN. Try again.']); exit();
    }
    echo json_encode(['ok' => true, 'name' => $row['full_name']]);
    exit();
}

// ── APPROVAL EMAIL FUNCTION ───────────────────────────────────────────────────
function send_approval_email($conn, $appt_id) {
    $stmt = $conn->prepare("
        SELECT a.*, s.name AS service_name, s.session_time,
               u.full_name, u.email,
               t.full_name AS therapist_name
        FROM appointments a
        JOIN services s ON s.id = a.service_id
        JOIN users u    ON u.id = a.user_id
        LEFT JOIN appointment_therapists at2 ON at2.appointment_id = a.id
        LEFT JOIN therapists t ON t.id = at2.therapist_id
        WHERE a.id = ?
        LIMIT 1
    ");
    $stmt->bind_param("i", $appt_id);
    $stmt->execute();
    $appt = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // The shared walk-in account's address is not a real customer's.
    if (!$appt || empty($appt['email']) || (int)$appt['user_id'] === get_walkin_customer_id()) return false;

    try {
        require_once __DIR__ . '/../_mailer.php';
        $mail = make_mailer();
        $mail->addAddress($appt['email'], $appt['full_name']);
        $mail->isHTML(true);

        $appt_date     = date('F d, Y', strtotime($appt['appointment_date']));
        $appt_time     = date('h:i A',  strtotime($appt['appointment_date']));
        $therapist_txt = $appt['therapist_name'] ? htmlspecialchars($appt['therapist_name']) : 'To be assigned';
        $svc_type      = $appt['service_type'] === 'home' ? 'Home Service' : 'On-site';

        $mail->Subject = 'Your Appointment is Confirmed — Recovery Iloilo';
        $mail->Body    = "
        <div style='font-family:Georgia,serif;max-width:580px;margin:0 auto;background:#fff;'>
            <div style='background:linear-gradient(135deg,#3B2A1A,#C96A2C);padding:2rem;text-align:center;'>
                <h1 style='color:#FAF3E8;margin:0;font-size:1.6rem;letter-spacing:0.05em;'>RECOVERY ILOILO</h1>
                <p style='color:#EAD8C0;margin:0.4rem 0 0;font-size:0.9rem;letter-spacing:0.1em;'>MASSAGE · THERAPY · PAMPER</p>
            </div>
            <div style='padding:2rem;'>
                <h2 style='color:#C96A2C;margin:0 0 0.5rem;font-size:1.3rem;'>Appointment Confirmed!</h2>
                <p style='color:#3B2A1A;margin:0 0 1.5rem;'>
                    Hi <strong>" . htmlspecialchars($appt['full_name']) . "</strong>,<br>
                    Your appointment has been approved. You may now proceed to the spa.
                </p>
                <div style='background:#FAF3E8;border-radius:12px;padding:1.25rem;border:1px solid #EAD8C0;margin-bottom:1.5rem;'>
                    <table style='width:100%;border-collapse:collapse;'>
                        <tr>
                            <td style='padding:0.5rem 0;color:#888;font-size:0.85rem;width:40%;'>Service</td>
                            <td style='padding:0.5rem 0;color:#3B2A1A;font-weight:600;'>" . htmlspecialchars($appt['service_name']) . "</td>
                        </tr>
                        <tr>
                            <td style='padding:0.5rem 0;color:#888;font-size:0.85rem;border-top:1px solid #EAD8C0;'>Date</td>
                            <td style='padding:0.5rem 0;color:#3B2A1A;font-weight:600;border-top:1px solid #EAD8C0;'>{$appt_date}</td>
                        </tr>
                        <tr>
                            <td style='padding:0.5rem 0;color:#888;font-size:0.85rem;border-top:1px solid #EAD8C0;'>Time</td>
                            <td style='padding:0.5rem 0;color:#3B2A1A;font-weight:600;border-top:1px solid #EAD8C0;'>{$appt_time}</td>
                        </tr>
                        <tr>
                            <td style='padding:0.5rem 0;color:#888;font-size:0.85rem;border-top:1px solid #EAD8C0;'>Duration</td>
                            <td style='padding:0.5rem 0;color:#3B2A1A;font-weight:600;border-top:1px solid #EAD8C0;'>" . $appt['session_time'] . " minutes</td>
                        </tr>
                        <tr>
                            <td style='padding:0.5rem 0;color:#888;font-size:0.85rem;border-top:1px solid #EAD8C0;'>Therapist</td>
                            <td style='padding:0.5rem 0;color:#3B2A1A;font-weight:600;border-top:1px solid #EAD8C0;'>{$therapist_txt}</td>
                        </tr>
                        <tr>
                            <td style='padding:0.5rem 0;color:#888;font-size:0.85rem;border-top:1px solid #EAD8C0;'>Type</td>
                            <td style='padding:0.5rem 0;color:#3B2A1A;font-weight:600;border-top:1px solid #EAD8C0;'>{$svc_type}</td>
                        </tr>
                    </table>
                </div>
                <div style='background:#fff8f2;border-left:4px solid #C96A2C;padding:1rem;border-radius:0 8px 8px 0;margin-bottom:1.5rem;'>
                    <strong style='color:#C96A2C;'>Important Reminders:</strong>
                    <ul style='color:#3B2A1A;margin:0.5rem 0 0;padding-left:1.2rem;font-size:0.88rem;line-height:1.8;'>
                        <li>Please arrive <strong>15–20 minutes early</strong> to prepare for your session</li>
                        <li>Wear comfortable, loose-fitting clothing</li>
                        <li>Keep your phone on silent during your session</li>
                        <li>Stay well-hydrated before your appointment</li>
                    </ul>
                </div>
                <p style='color:#888;font-size:0.82rem;text-align:center;'>
                    Questions? Call us at <strong>09853359998</strong><br>
                    G&amp;R Bldg., M.H Del Pilar, Molo, Iloilo City
                </p>
            </div>
            <div style='background:#3B2A1A;padding:1rem;text-align:center;'>
                <p style='color:#EAD8C0;margin:0;font-size:0.78rem;'>© " . date('Y') . " Recovery Iloilo. All rights reserved.</p>
            </div>
        </div>";

        $mail->AltBody = "Your " . $appt['service_name'] . " appointment on {$appt_date} at {$appt_time} has been confirmed. Please arrive 15-20 minutes early. See you soon!";
        $mail->send();
        return true;
    } catch (\Exception $e) {
        error_log('[MAIL] Approval email failed for appt #' . $appt_id . ': '
            . (isset($mail) ? $mail->ErrorInfo : $e->getMessage()));
        return false;
    }
}

// ── Desk view data (default view; see _appt_desk.php). Read-only JSON, and it
//    hands back the flash message an action just set, so it must run before
//    the flash is consumed below.
// Service catalogue for the desk's "Add service" picker: the same list Book
// Now uses (duration options incl. multi-session, qualified therapists,
// Doctor flag). Adding still goes through add_extra_service.
if (($_GET['ajax'] ?? '') === 'desk_catalog') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['services' => book_now_data($conn)['services']]);
    exit();
}

if (($_GET['ajax'] ?? '') === 'desk_data') {
    require_once __DIR__ . '/_appt_desk_data.php';
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(appt_desk_data($conn, (int)($_GET['done_days'] ?? 7)));
    exit();
}

// ── Flash message retrieval (PRG pattern) ────────────────────────────────────
$message = '';
$message_type = 'success';
if (!empty($_SESSION['flash_message'])) {
    $message      = $_SESSION['flash_message'];
    $message_type = $_SESSION['flash_message_type'] ?? 'success';
    unset($_SESSION['flash_message'], $_SESSION['flash_message_type']);
}

// ═══════════════════════════════════════════════════════════════════════════
// ACTION: ASSIGN THERAPIST
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'assign_therapist') {
    verify_csrf_token();
    $appt_id        = intval($_POST['appt_id']);
    $therapist_id   = intval($_POST['therapist_id']);
    $commission     = floatval($_POST['commission'] ?? 0);
    $notes          = sanitize_input($_POST['notes'] ?? '');
    $people_handled = max(1, intval($_POST['people_handled'] ?? 1));

    $s = $conn->prepare("SELECT people_count FROM appointments WHERE id=?");
    $s->bind_param("i",$appt_id); $s->execute();
    $people = (int)($s->get_result()->fetch_assoc()['people_count'] ?? 1); $s->close();

    $d = $conn->prepare("SELECT id FROM appointment_therapists WHERE appointment_id=? AND therapist_id=?");
    $d->bind_param("ii",$appt_id,$therapist_id); $d->execute();
    $is_dup = $d->get_result()->num_rows > 0; $d->close();

    // Use SUM(people_handled) for the people-budget check, not COUNT(*)
    $c = $conn->prepare("SELECT COALESCE(SUM(people_handled), 0) AS sum_ph FROM appointment_therapists WHERE appointment_id=?");
    $c->bind_param("i",$appt_id); $c->execute();
    $filled_sum = (int)$c->get_result()->fetch_assoc()['sum_ph']; $c->close();
    $budget_remaining = $people - $filled_sum;

    if ($is_dup) {
        $message = "This therapist is already assigned."; $message_type = "danger";
    } elseif ($people_handled > $budget_remaining) {
        $message = $budget_remaining <= 0
            ? "All {$people} people are already covered for this appointment."
            : "Cannot assign {$people_handled} — only {$budget_remaining} person(s) unassigned.";
        $message_type = "danger";
    } else {
        // ── Proper overlap conflict check ─────────────────────────────────────
        $appt_info = $conn->prepare("
            SELECT a.appointment_date, a.service_type, s.session_time
            FROM appointments a JOIN services s ON s.id = a.service_id
            WHERE a.id = ?
        ");
        $appt_info->bind_param("i", $appt_id); $appt_info->execute();
        $ai = $appt_info->get_result()->fetch_assoc(); $appt_info->close();

        $ai_buffer  = ($ai['service_type'] ?? '') === 'home' ? 30 : 0;
        $ai_session = intval($ai['session_time'] ?? 60);
        $ai_date    = $ai['appointment_date'];

        $conf = $conn->prepare("
            SELECT COUNT(*) AS cnt
            FROM appointment_therapists at2
            JOIN appointments a2 ON at2.appointment_id = a2.id
            JOIN services     s2 ON a2.service_id = s2.id
            WHERE at2.therapist_id = ?
              AND a2.id     != ?
              AND a2.status IN ('approved','assigned','pending')
              AND (a2.appointment_date - INTERVAL IF(a2.service_type='home',30,0) MINUTE)
                    < (? + INTERVAL ? MINUTE)
              AND (a2.appointment_date + INTERVAL (s2.session_time * IFNULL(at2.people_handled,1) + IF(a2.service_type='home',30,0)) MINUTE)
                    > (? - INTERVAL ? MINUTE)
        ");
        // new slot duration = session_time × people_handled (back-to-back model)
        $ai_end_mins = ($ai_session * $people_handled) + $ai_buffer;
        $conf->bind_param("iisisi",
            $therapist_id, $appt_id,
            $ai_date, $ai_end_mins,
            $ai_date, $ai_buffer
        );
        $conf->execute();
        $conf_count = (int)$conf->get_result()->fetch_assoc()['cnt']; $conf->close();

        if ($conf_count > 0) {
            $t_end   = date('h:i A', strtotime($ai_date . ' +' . $ai_end_mins . ' minutes'));
            $t_start = date('h:i A', strtotime($ai_date . ' -' . $ai_buffer . ' minutes'));
            $message = "Therapist is already booked during {$t_start}–{$t_end}" . ($ai_buffer ? " (incl. travel buffer)" : "") . ".";
            $message_type = "danger";
        } else {
            $ins = $conn->prepare("INSERT INTO appointment_therapists (appointment_id, therapist_id, notes, commission, people_handled) VALUES (?,?,?,?,?)");
            $ins->bind_param("iisdi",$appt_id,$therapist_id,$notes,$commission,$people_handled);
            $ok = $ins->execute(); $ins->close();
            if ($ok) {
                // Recompute informational conflict flag for this appointment
                require_once __DIR__ . '/availability.php';
                $_cf_all = [];
                // Primary-service therapists
                $_cf_pq = $conn->prepare("SELECT therapist_id FROM appointment_therapists WHERE appointment_id=?");
                $_cf_pq->bind_param("i", $appt_id); $_cf_pq->execute();
                foreach ($_cf_pq->get_result()->fetch_all(MYSQLI_ASSOC) as $_cft)
                    foreach (get_therapist_conflicts((int)$_cft['therapist_id'], $ai_date, $appt_id, $conn) as $_c)
                        $_cf_all[] = $_c;
                $_cf_pq->close();
                // Extra-service therapists
                $_cf_eq = $conn->prepare("SELECT DISTINCT therapist_id FROM appointment_extra_services WHERE appointment_id=? AND therapist_id IS NOT NULL");
                $_cf_eq->bind_param("i", $appt_id); $_cf_eq->execute();
                foreach ($_cf_eq->get_result()->fetch_all(MYSQLI_ASSOC) as $_cft)
                    foreach (get_therapist_conflicts((int)$_cft['therapist_id'], $ai_date, $appt_id, $conn) as $_c)
                        $_cf_all[] = $_c;
                $_cf_eq->close();
                $_has_cf   = !empty($_cf_all) ? 1 : 0;
                $_cf_json  = $_has_cf ? json_encode($_cf_all) : null;
                $_cf_upd   = $conn->prepare("UPDATE appointments SET has_therapist_conflict=?, therapist_conflict_details=? WHERE id=?");
                $_cf_upd->bind_param("isi", $_has_cf, $_cf_json, $appt_id);
                $_cf_upd->execute(); $_cf_upd->close();
            }
            $message = $ok ? "Therapist assigned." : "Failed.";
            $message_type = $ok ? "success" : "danger";
        }
    }
}

// ── REMOVE THERAPIST ──────────────────────────────────────────────────────────
if (isset($_GET['remove_assign'])) {
    $at_id = intval($_GET['remove_assign']);
    $r = $conn->prepare("DELETE FROM appointment_therapists WHERE id=?");
    $r->bind_param("i",$at_id); $r->execute(); $r->close();
    $message = "Therapist removed."; $message_type = "success";
}

// ═══════════════════════════════════════════════════════════════════════════
// ACTION: ADD EXTRA SERVICE
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_extra_service') {
    verify_csrf_token();
    $es_appt_id      = intval($_POST['appt_id']        ?? 0);
    $es_service_id   = intval($_POST['extra_svc_id']    ?? 0);
    $es_therapist_id = intval($_POST['extra_therapist'] ?? 0);
    $es_person_label = sanitize_input($_POST['person_label']  ?? 'Person 1');
    $extra_pm        = sanitize_input($_POST['extra_payment_method'] ?? 'cash');
    if (!in_array($extra_pm, ['cash','gcash','maya','qrph','card','swiper'])) $extra_pm = 'cash';
    $es_pm_ref       = sanitize_input($_POST['paymongo_reference'] ?? '');
    $es_pm_method    = sanitize_input($_POST['paymongo_method']    ?? '');
    $es_notes        = sanitize_input($_POST['extra_notes']   ?? '');
    $es_added_by     = intval($_SESSION['user_id']            ?? 0);
    $es_price_raw    = $_POST['extra_price']                  ?? '';

    // Load appointment (status, rate_type, partner_id)
    $es_chk = $conn->prepare("
        SELECT a.status, a.rate_type, a.partner_id
        FROM appointments a
        WHERE a.id = ?
    ");
    $es_chk->bind_param("i", $es_appt_id); $es_chk->execute();
    $es_appt = $es_chk->get_result()->fetch_assoc(); $es_chk->close();

    $es_ok = true;
    $blocked_statuses = ['completed','declined','cancelled','refund_requested'];
    if (!$es_appt || in_array($es_appt['status'], $blocked_statuses)) {
        $message = "Cannot add services to a " . ($es_appt ? $es_appt['status'] : 'unknown') . " appointment.";
        $message_type = "danger"; $es_ok = false;
    } elseif (!$es_service_id) {
        $message = "Please select a service."; $message_type = "danger"; $es_ok = false;
    }

    if ($es_ok) {
        $es_svc_s = $conn->prepare("SELECT id, name, price, home_service_fee, home_service_price FROM services WHERE id = ?");
        $es_svc_s->bind_param("i", $es_service_id); $es_svc_s->execute();
        $es_svc = $es_svc_s->get_result()->fetch_assoc(); $es_svc_s->close();
        if (!$es_svc) { $message = "Service not found."; $message_type = "danger"; $es_ok = false; }
    }

    if ($es_ok) {
        // Compute base price from appointment's rate_type
        $es_rate_type  = $es_appt['rate_type']  ?? 'regular';
        $es_partner_id = intval($es_appt['partner_id'] ?? 0);
        $es_reg_price  = floatval($es_svc['price']);
        $es_home_fee   = floatval($es_svc['home_service_fee'] ?? 0);

        // Duration/session-count variant — the modal lets staff pick which of a
        // service's service_durations rows to add (e.g. a 2-session package's
        // own total, not just its default single-session price). Falls back to
        // the service's first/default row (same convention used everywhere
        // else) when none was posted, so a stale client that predates this
        // picker still behaves exactly as before.
        $es_duration_id = intval($_POST['extra_duration_id'] ?? 0);
        if ($es_duration_id > 0) {
            $es_dur_q = $conn->prepare("SELECT id, session_count, regular_price, promo_price, price_mode, promo_start_time, promo_end_time
                                         FROM service_durations WHERE id = ? AND service_id = ? LIMIT 1");
            $es_dur_q->bind_param("ii", $es_duration_id, $es_service_id); $es_dur_q->execute();
            $es_duration = $es_dur_q->get_result()->fetch_assoc(); $es_dur_q->close();
            if (!$es_duration) { $es_duration_id = 0; } // posted id didn't belong to this service — ignore it
        }
        if (!$es_duration_id) {
            $es_dur_q = $conn->prepare("SELECT id, session_count, regular_price, promo_price, price_mode, promo_start_time, promo_end_time
                                         FROM service_durations WHERE service_id = ?
                                         ORDER BY duration_minutes, session_count LIMIT 1");
            $es_dur_q->bind_param("i", $es_service_id); $es_dur_q->execute();
            $es_duration = $es_dur_q->get_result()->fetch_assoc(); $es_dur_q->close();
            $es_duration_id = $es_duration ? (int)$es_duration['id'] : 0;
        }
        $es_session_count = $es_duration ? max(1, (int)($es_duration['session_count'] ?? 1)) : 1;
        // Promo-aware "active right now" price, same convention as the main
        // booking flow (walkin.php) -- whatever get_active_duration_price()
        // says RIGHT NOW (promo window live or not) is what gets charged,
        // never the raw services.price column directly.
        $es_active_price = $es_duration ? get_active_duration_price($es_duration)['price'] : $es_reg_price;
        // The chosen variant's own regular price (e.g. a 2-session package's
        // full total) is the correct fallback/base from here on, not the
        // plain services.price, which is only ever the single-session rate.
        if ($es_duration) $es_reg_price = (float)$es_duration['regular_price'];

        switch ($es_rate_type) {
            case 'home':       $es_base = floatval($es_svc['home_service_price'] ?? 0); break;
            case 'influencer': $es_base = 0.00; break;
            case 'hotel':
                $es_base = $es_active_price;
                if ($es_partner_id > 0) {
                    $es_pr = $conn->prepare("SELECT price FROM partner_rates WHERE partner_id=? AND service_id=?");
                    $es_pr->bind_param("ii", $es_partner_id, $es_service_id); $es_pr->execute();
                    $es_pr_row = $es_pr->get_result()->fetch_assoc(); $es_pr->close();
                    if ($es_pr_row) $es_base = floatval($es_pr_row['price']);
                }
                break;
            default: $es_base = $es_active_price;
        }
        // Use admin-supplied price if valid, else fall back to rate-computed base
        $es_charged = (is_numeric($es_price_raw) && floatval($es_price_raw) >= 0)
            ? round(floatval($es_price_raw), 2)
            : $es_base;
    }

    // ── Qualification check ───────────────────────────────────────────────────
    // Package service (e.g. "Package 2" = Express Head Spa + Foot Massage) --
    // qualification is tested against every real component, not the
    // package's own id/category. See get_booking_qualified_therapist_ids().
    if ($es_ok && $es_therapist_id > 0 && empty($_POST['override'])) {
        $es_qualified_ids = get_booking_qualified_therapist_ids($conn, $es_service_id);
        if (!in_array($es_therapist_id, $es_qualified_ids, true)) {
            $message = "The selected therapist is not qualified for this service.";
            $message_type = "danger"; $es_ok = false;
        }
    }

    if ($es_ok) {
        // ── Commission auto-calc (walkin.php formula) ─────────────────────────
        $es_commission = 0.00;
        // Package service (bundles 2+ real services under one combined price,
        // e.g. "Package 2" = Express Head Spa + Foot Massage) -- commission is
        // the SUM of each component's own standalone commission, not one rate
        // applied to this service's own price. See services.php's Package
        // Components picker.
        $es_pkg_components = get_package_components($conn, $es_service_id);
        if ($es_therapist_id > 0 && !empty($es_pkg_components)) {
            $es_commission = compute_package_commission($conn, $es_service_id, $es_therapist_id)['total'];
        } elseif ($es_therapist_id > 0) {
            $es_cm = $conn->prepare("SELECT commission_percent, influencer_flat_rate
                                     FROM therapist_commission
                                     WHERE therapist_id=? AND service_id=? LIMIT 1");
            $es_cm->bind_param("ii", $es_therapist_id, $es_service_id); $es_cm->execute();
            $es_cm_row = $es_cm->get_result()->fetch_assoc(); $es_cm->close();
            if ($es_cm_row) {
                if ($es_rate_type === 'influencer') {
                    $es_commission = floatval($es_cm_row['influencer_flat_rate']);
                } elseif ($es_rate_type === 'hotel') {
                    $es_reg_q = $conn->prepare("SELECT price FROM services WHERE id=? LIMIT 1");
                    $es_reg_q->bind_param("i", $es_service_id); $es_reg_q->execute();
                    $es_reg_price = floatval($es_reg_q->get_result()->fetch_assoc()['price'] ?? 0); $es_reg_q->close();
                    $es_commission = round($es_reg_price * floatval($es_cm_row['commission_percent']) / 100, 2);
                } else {
                    // Commission always bases on the service's promo price when one
                    // is defined (service_durations.promo_price), regardless of
                    // whether that promo window is active right now or what the
                    // customer was actually charged -- same rule the rest of the
                    // system already applies via get_commission_base_price().
                    $es_comm_base = get_commission_base_price($es_service_id, $es_duration_id ?: null, $es_reg_price);
                    $es_commission = round($es_comm_base * floatval($es_cm_row['commission_percent']) / 100, 2);
                }
            }
        }

        // ── INSERT — all bind_param values are plain local variables ──────────
        // A multi-session duration variant (e.g. a 2-session package) splits
        // evenly into one row PER SESSION: each its own slice of the charged
        // price and commission, grouped by extra_group_id. Every session,
        // including session 1, starts 'pending' -- nothing has actually been
        // rendered yet at the moment the extra is merely added (adding it to
        // a not-yet-checked-in, possibly future-dated appointment shouldn't
        // claim it already happened). advance_extra_sessions() (see the
        // ACTIONS block below) marks the earliest pending session of each
        // group 'completed' whenever the appointment/session it's attached
        // to actually completes; staff can also mark one done sooner by hand
        // via the Mark Session Complete button, same as any later session.
        $es_pay_status = 'unpaid';
        $es_new_id = 0;
        $es_duration_id_param = $es_duration_id > 0 ? $es_duration_id : null;
        $es_split_charged = round($es_charged / $es_session_count, 2);
        if (service_is_medical($conn, $es_service_id)) $es_commission = 0.0; // doctor: paid by accounting
        $es_split_comm    = round($es_commission / $es_session_count, 2);
        $es_group_id = null;
        for ($es_sess_n = 1; $es_sess_n <= $es_session_count; $es_sess_n++) {
            $es_sess_status            = 'pending';
            $es_sess_completed_by      = null;
            $es_sess_completed_by_name = null;
            $es_sess_completed_at      = null;
            if ($es_therapist_id > 0) {
                $es_ins = $conn->prepare("INSERT INTO appointment_extra_services (appointment_id, service_id, therapist_id, person_label, charged_price, commission, rate_type, payment_method, payment_status, notes, added_by, paymongo_reference, paymongo_method, service_duration_id, session_number, total_sessions, extra_group_id, session_status, session_completed_by, session_completed_by_name, session_completed_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $es_ins->bind_param("iiisddssssissiiiisiss", $es_appt_id, $es_service_id, $es_therapist_id, $es_person_label, $es_split_charged, $es_split_comm, $es_rate_type, $extra_pm, $es_pay_status, $es_notes, $es_added_by, $es_pm_ref, $es_pm_method, $es_duration_id_param, $es_sess_n, $es_session_count, $es_group_id, $es_sess_status, $es_sess_completed_by, $es_sess_completed_by_name, $es_sess_completed_at);
            } else {
                $es_ins = $conn->prepare("INSERT INTO appointment_extra_services (appointment_id, service_id, therapist_id, person_label, charged_price, commission, rate_type, payment_method, payment_status, notes, added_by, paymongo_reference, paymongo_method, service_duration_id, session_number, total_sessions, extra_group_id, session_status, session_completed_by, session_completed_by_name, session_completed_at) VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $es_ins->bind_param("iisddssssissiiiisiss", $es_appt_id, $es_service_id, $es_person_label, $es_split_charged, $es_split_comm, $es_rate_type, $extra_pm, $es_pay_status, $es_notes, $es_added_by, $es_pm_ref, $es_pm_method, $es_duration_id_param, $es_sess_n, $es_session_count, $es_group_id, $es_sess_status, $es_sess_completed_by, $es_sess_completed_by_name, $es_sess_completed_at);
            }
            $es_ins->execute();
            $es_row_id = (int)$conn->insert_id;
            $es_ins->close();
            if ($es_sess_n === 1) {
                $es_new_id = $es_row_id;
                $es_group_id = $es_row_id;
                if ($es_session_count > 1) {
                    $conn->query("UPDATE appointment_extra_services SET extra_group_id = {$es_group_id} WHERE id = {$es_group_id}");
                }
            }
        }

        // A therapist picked while adding counts as chosen (Confirm booking
        // requires every add-on to have one chosen).
        if ($es_therapist_id > 0) {
            $es_sel = $conn->prepare("UPDATE appointment_extra_services SET therapist_selected = 1 WHERE appointment_id = ? AND therapist_id IS NOT NULL AND therapist_selected = 0");
            $es_sel->bind_param("i", $es_appt_id); $es_sel->execute(); $es_sel->close();
        }
        $message = $es_session_count > 1
            ? "Extra service added for {$es_person_label} ({$es_session_count} sessions — mark each one done as it happens)."
            : "Extra service added for {$es_person_label}.";
        $message_type = "success";
    }

    // AJAX path — return JSON instead of falling through to PRG redirect
    if (!empty($_POST['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode([
            'success'  => ($message_type === 'success'),
            'message'  => $message,
            'extra_id' => $es_new_id,
            'name'     => ($es_ok && isset($es_svc)) ? ($es_svc['name'] ?? '') : '',
            'price'    => ($es_ok && isset($es_charged)) ? $es_charged : 0.0,
        ]);
        exit();
    }
}

// ── ADD PRODUCT TO BOOKING — counter sale tagged to this visit's booking_group
//    (Scenario 3a: buy a product/voucher after/alongside an appointment),
//    so it shows up as a read-only line on the same card in the Desk. The
//    sale itself is unchanged from Sell Product -- paid immediately, its own
//    order -- this only tags it so it's attributed to the same visit.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_product_to_booking') {
    verify_csrf_token();
    $apb_appt_id = intval($_POST['appt_id'] ?? 0);
    $apb_items   = json_decode($_POST['items'] ?? '[]', true);
    $apb_method  = sanitize_input($_POST['payment_method'] ?? 'cash');
    if (!in_array($apb_method, ['cash', 'gcash', 'maya', 'qrph', 'card', 'swiper'], true)) $apb_method = 'cash';

    $apb_link = sell_product_booking_group_for_appointment($conn, $apb_appt_id);
    // Before the visit is done the product goes on its bill (To collect);
    // after it, it is paid on the spot as before.
    $apb_st = $conn->prepare("SELECT status FROM appointments WHERE id = ?");
    $apb_st->bind_param("i", $apb_appt_id); $apb_st->execute();
    $apb_open = in_array($apb_st->get_result()->fetch_assoc()['status'] ?? '', ['pending', 'assigned', 'approved'], true); $apb_st->close();
    if (!$apb_link['ok']) {
        $message = $apb_link['message']; $message_type = 'danger';
    } else {
        $apb_res = sell_product_save($conn, is_array($apb_items) ? $apb_items : [], $apb_link['customer_name'], '', 'none', 0.0, $apb_method, $apb_link['booking_group'], $apb_open ? $apb_appt_id : null);
        $message = $apb_res['message'];
        $message_type = $apb_res['ok'] ? 'success' : 'danger';
    }

    if (!empty($_POST['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => ($message_type === 'success'), 'message' => $message]);
        exit();
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// ACTION: REMOVE EXTRA SERVICE
// ═══════════════════════════════════════════════════════════════════════════
if (isset($_GET['remove_extra'])) {
    $extra_id = intval($_GET['remove_extra']);
    $redir_filter = in_array($_GET['filter'] ?? '', ['all','pending','assigned',
        'approved','completed','declined','cancelled'])
        ? $_GET['filter'] : 'all';
    $del = $conn->prepare("DELETE FROM appointment_extra_services WHERE id=?");
    $del->bind_param("i", $extra_id);
    $del->execute();
    $del->close();
    header("Location: appointments.php?filter={$redir_filter}&range=" . urlencode($_GET['range'] ?? ''));
    exit();
}

// ═══════════════════════════════════════════════════════════════════════════
// ACTION: RESCHEDULE
// ═══════════════════════════════════════════════════════════════════════════
// ── EDIT APPOINTMENT ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit_appointment') {
    verify_csrf_token();

    // Receptionist PIN check for edit
    $pr_edit = null;
    if (is_cashier()) {
        $entered_pin = trim($_POST['pin'] ?? '');
        $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
        $ps->bind_param("s", $entered_pin); $ps->execute();
        $pr_edit = $ps->get_result()->fetch_assoc(); $ps->close();
        if (!$pr_edit) {
            $message = "Incorrect PIN. Edit action cancelled."; $message_type = "danger";
            goto skip_edit;
        }
    }

    $appt_id        = intval($_POST['appt_id'] ?? 0);
    $booking_date   = sanitize_input($_POST['booking_date'] ?? '');
    $service_type   = in_array($_POST['service_type']??'',['regular','home','hotel','influencer'])
                      ? $_POST['service_type'] : 'regular';
    $people_count   = max(1, intval($_POST['people_count'] ?? 1));
    $notes          = sanitize_input($_POST['notes'] ?? '');
    $new_service_id = intval($_POST['new_service_id'] ?? 0);

    if ($appt_id && $booking_date) {
        // Fetch current appointment to get service_id, partner_id, and session_time for overlap check
        $cur = $conn->prepare("SELECT a.service_id, a.partner_id, s.session_time FROM appointments a JOIN services s ON s.id = a.service_id WHERE a.id=?");
        $cur->bind_param("i", $appt_id); $cur->execute();
        $cur_row = $cur->get_result()->fetch_assoc(); $cur->close();

        // Resolve final service_id (may have changed)
        $use_service_id   = $cur_row['service_id'] ?? 0;
        $use_session_time = intval($cur_row['session_time'] ?? 60);
        $new_svc_data     = null;
        if ($new_service_id > 0 && $cur_row) {
            $svc_q = $conn->prepare("SELECT session_time, price, home_service_fee, home_service_price FROM services WHERE id=?");
            $svc_q->bind_param("i", $new_service_id); $svc_q->execute();
            $new_svc_data = $svc_q->get_result()->fetch_assoc(); $svc_q->close();
            if ($new_svc_data) {
                $use_service_id   = $new_service_id;
                $use_session_time = intval($new_svc_data['session_time']);
            }
        }

        // Moved up so the overlap check below can use it before the UPDATE runs
        $reassign_id = intval($_POST['reassign_therapist_id'] ?? 0);

        // Validate availability using engine
        if ($cur_row) {
            require_once __DIR__ . '/availability.php';
            $engine = new AvailabilityEngine($conn);
            $check  = $engine->checkSlot(
                $use_service_id, $booking_date,
                $people_count, $service_type, $appt_id,
                0, AvailabilityEngine::ADMIN_CLOSE_HOUR
            );
            if (!$check['available']) {
                $message = 'Cannot edit: ' . ($check['reason'] ?? 'Slot not available.');
                $message_type = 'danger';
                goto skip_edit;
            }

            // Per-therapist overlap check — prevents double-booking the reassigned therapist
            if ($reassign_id > 0) {
                $ra_buffer   = ($service_type === 'home') ? 30 : 0;
                $ra_session  = $use_session_time;
                $ra_end_mins = ($ra_session * max(1, $people_count)) + $ra_buffer;

                $conf = $conn->prepare("
                    SELECT COUNT(*) AS cnt
                    FROM appointment_therapists at2
                    JOIN appointments a2 ON at2.appointment_id = a2.id
                    JOIN services     s2 ON a2.service_id = s2.id
                    WHERE at2.therapist_id = ?
                      AND a2.id     != ?
                      AND a2.status IN ('approved','assigned','pending')
                      AND (a2.appointment_date - INTERVAL IF(a2.service_type='home',30,0) MINUTE)
                            < (? + INTERVAL ? MINUTE)
                      AND (a2.appointment_date + INTERVAL (s2.session_time * IFNULL(at2.people_handled,1) + IF(a2.service_type='home',30,0)) MINUTE)
                            > (? - INTERVAL ? MINUTE)
                ");
                $conf->bind_param("iisisi",
                    $reassign_id, $appt_id,
                    $booking_date, $ra_end_mins,
                    $booking_date, $ra_buffer
                );
                $conf->execute();
                $conf_count = (int)$conf->get_result()->fetch_assoc()['cnt']; $conf->close();

                if ($conf_count > 0) {
                    $ra_t_end   = date('h:i A', strtotime($booking_date . ' +' . $ra_end_mins . ' minutes'));
                    $ra_t_start = date('h:i A', strtotime($booking_date . ' -' . $ra_buffer . ' minutes'));
                    $message = "Therapist is already booked during {$ra_t_start}–{$ra_t_end}" . ($ra_buffer ? " (incl. travel buffer)" : "") . ".";
                    $message_type = "danger";
                    goto skip_edit;
                }
            }
        }

        $editor_name = (is_cashier() && !empty($pr_edit['full_name']))
            ? $pr_edit['full_name']
            : ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin');
        $editor_id   = (int)$_SESSION['user_id'];

        // Compute new charged_price (per-person × people_count)
        if (!$new_svc_data) {
            $svc_q2 = $conn->prepare("SELECT price, home_service_fee, home_service_price FROM services WHERE id=?");
            $svc_q2->bind_param("i", $use_service_id); $svc_q2->execute();
            $new_svc_data = $svc_q2->get_result()->fetch_assoc(); $svc_q2->close();
        }
        $new_charged_price = 0.0;
        if ($new_svc_data) {
            $per_person = floatval($new_svc_data['price']);
            switch ($service_type) {
                case 'home':
                    $per_person = floatval($new_svc_data['home_service_price'] ?? 0);
                    break;
                case 'influencer':
                    $per_person = 0.0;
                    break;
                case 'hotel':
                    $pit = intval($cur_row['partner_id'] ?? 0);
                    if ($pit > 0) {
                        $pr_q = $conn->prepare("SELECT price FROM partner_rates WHERE partner_id=? AND service_id=?");
                        $pr_q->bind_param("ii", $pit, $use_service_id); $pr_q->execute();
                        $pr_r = $pr_q->get_result()->fetch_assoc(); $pr_q->close();
                        if ($pr_r) $per_person = floatval($pr_r['price']);
                    }
                    break;
            }
            $new_charged_price = round($per_person * $people_count, 2);
        }

        $upd = $conn->prepare("UPDATE appointments SET appointment_date=?, service_id=?, charged_price=?, service_type=?, people_count=?, customer_note=?, rescheduled_by=?, rescheduled_by_name=?, rescheduled_at=NOW() WHERE id=?");
        $upd->bind_param("sidsissii", $booking_date, $use_service_id, $new_charged_price, $service_type, $people_count, $notes, $editor_id, $editor_name, $appt_id);
        $upd->execute(); $upd->close();

        // Therapist reassignment (optional)
        if ($reassign_id > 0) {
            $del_at = $conn->prepare("DELETE FROM appointment_therapists WHERE appointment_id=?");
            $del_at->bind_param("i", $appt_id); $del_at->execute(); $del_at->close();

            $ra_people = max(1, $people_count);
            $ra_notes  = 'Reassigned by admin';
            $ra_comm   = 0.00;
            $ins_at = $conn->prepare("INSERT INTO appointment_therapists
                (appointment_id, therapist_id, notes, commission, people_handled)
                VALUES (?, ?, ?, ?, ?)");
            $ins_at->bind_param("iisdi", $appt_id, $reassign_id, $ra_notes, $ra_comm, $ra_people);
            $ins_at->execute(); $ins_at->close();

            $conn->query("UPDATE appointments SET status='pending'
                WHERE id={$appt_id} AND status='assigned'");
        }

        $message = 'Appointment updated.'; $message_type = 'success';
        $_actor_edit = (is_cashier() && !empty($pr_edit['full_name']))
            ? ['id' => null, 'name' => $pr_edit['full_name'], 'role' => 'receptionist']
            : null;
        log_activity($conn, 'appointment_edited',
            "Edited appointment #{$appt_id}",
            'appointment', $appt_id, $_actor_edit);
    }
    skip_edit:;
}

// ── ADD SERVICE TO EXISTING ORDER ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_service_to_order') {
    verify_csrf_token();
    $order_id     = intval($_POST['order_id'] ?? 0);
    $service_id   = intval($_POST['service_id'] ?? 0);
    $booking_date = sanitize_input($_POST['booking_date'] ?? '');
    $people_count = max(1, intval($_POST['people_count'] ?? 1));

    if ($order_id && $service_id && $booking_date) {
        $svc_s = $conn->prepare("SELECT * FROM services WHERE id=?");
        $svc_s->bind_param("i",$service_id); $svc_s->execute();
        $svc = $svc_s->get_result()->fetch_assoc(); $svc_s->close();
        $ord_s = $conn->prepare("SELECT user_id FROM orders WHERE id=?");
        $ord_s->bind_param("i",$order_id); $ord_s->execute();
        $ord = $ord_s->get_result()->fetch_assoc(); $ord_s->close();

        if ($svc && $ord) {
            $conn->begin_transaction();
            try {
                $oi = $conn->prepare("INSERT INTO order_items (order_id,service_id,quantity,price,subtotal) VALUES (?,?,1,?,?)");
                $oi->bind_param("iidd",$order_id,$service_id,$svc['price'],$svc['price']); $oi->execute();
                $new_oi_id = $oi->insert_id; $oi->close();
                $conn->query("UPDATE orders SET total_amount=total_amount+{$svc['price']}, final_amount=final_amount+{$svc['price']} WHERE id=$order_id");
                $appt_ins = $conn->prepare("INSERT INTO appointments (user_id,service_id,order_item_id,appointment_date,status,people_count,service_type,charged_price) VALUES (?,?,?,?,'pending',?,'regular',?)");
                $appt_ins->bind_param("iiisid",$ord['user_id'],$service_id,$new_oi_id,$booking_date,$people_count,$svc['price']);
                $appt_ins->execute(); $appt_ins->close();
                $conn->commit();
                $message = 'Service added to order.'; $message_type = 'success';
            } catch (Throwable $e) {
                $conn->rollback();
                $message = 'Failed: ' . $e->getMessage(); $message_type = 'danger';
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reschedule') {
    verify_csrf_token();

    // Receptionist PIN check for reschedule
    $pr_rs = null;
    if (is_cashier()) {
        $entered_pin = trim($_POST['pin'] ?? '');
        $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
        $ps->bind_param("s", $entered_pin); $ps->execute();
        $pr_rs = $ps->get_result()->fetch_assoc(); $ps->close();
        if (!$pr_rs) {
            $message = "Incorrect PIN. Reschedule action cancelled."; $message_type = "danger";
            goto skip_reschedule;
        }
    }

    $appt_id  = intval($_POST['appt_id'] ?? 0);
    $new_date = sanitize_input($_POST['new_date'] ?? '');
    $new_time = sanitize_input($_POST['new_time'] ?? '');

    if ($appt_id && $new_date && $new_time) {
        $new_datetime = $new_date . ' ' . $new_time . ':00';

        $chk = $conn->prepare("SELECT user_id, status FROM appointments WHERE id=?");
        $chk->bind_param("i", $appt_id); $chk->execute();
        $chk_row = $chk->get_result()->fetch_assoc(); $chk->close();

        if ($chk_row && in_array($chk_row['status'], ['pending','approved','assigned'])) {
            $rs_by   = (int)$_SESSION['user_id'];
            $rs_name = (is_cashier() && !empty($pr_rs['full_name']))
                ? $pr_rs['full_name']
                : ($_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Admin'));
            $upd = $conn->prepare("UPDATE appointments SET appointment_date=?, rescheduled_by=?, rescheduled_by_name=?, rescheduled_at=NOW() WHERE id=?");
            $upd->bind_param("sisi", $new_datetime, $rs_by, $rs_name, $appt_id);
            $upd->execute(); $upd->close();

            add_notification($conn, $chk_row['user_id'], 'appointment',
                'Appointment Rescheduled',
                'Your appointment has been rescheduled to ' . date('F d, Y h:i A', strtotime($new_datetime)) . '.',
                'appointments.php'
            );
            $message = "Appointment #$appt_id rescheduled to " . date('F d, Y h:i A', strtotime($new_datetime)) . ".";
            $message_type = "success";
            $_actor_rs = (is_cashier() && !empty($pr_rs['full_name']))
                ? ['id' => null, 'name' => $pr_rs['full_name'], 'role' => 'receptionist']
                : null;
            log_activity($conn, 'appointment_rescheduled',
                "Rescheduled appointment #{$appt_id} to " . date('M j, Y g:i A', strtotime($new_datetime)),
                'appointment', $appt_id, $_actor_rs);
        } else {
            $message = "Cannot reschedule — appointment not found or status not allowed.";
            $message_type = "danger";
        }
    } else {
        $message = "Please provide both a new date and time.";
        $message_type = "danger";
    }
    skip_reschedule:;
}

// ═══════════════════════════════════════════════════════════════════════════
// ACTION: CANCEL (customer-initiated, recorded by admin)
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel') {
    verify_csrf_token();

    // Receptionist PIN check for cancel
    $pr_cn = null;
    if (is_cashier()) {
        $entered_pin = trim($_POST['pin'] ?? '');
        $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
        $ps->bind_param("s", $entered_pin); $ps->execute();
        $pr_cn = $ps->get_result()->fetch_assoc(); $ps->close();
        if (!$pr_cn) {
            $message = "Incorrect PIN. Cancel action cancelled."; $message_type = "danger";
            goto skip_cancel;
        }
    }

    $appt_id      = intval($_POST['appt_id'] ?? 0);
    $cancel_reason = sanitize_input($_POST['cancel_reason'] ?? '');

    $chk = $conn->prepare("SELECT a.user_id, a.status, a.session_group_id, a.order_item_id, s.name AS service_name FROM appointments a JOIN services s ON a.service_id=s.id WHERE a.id=?");
    $chk->bind_param("i", $appt_id); $chk->execute();
    $chk_row = $chk->get_result()->fetch_assoc(); $chk->close();

    if ($chk_row && in_array($chk_row['status'], ['pending','approved','assigned'])) {
        $cn_by   = (int)$_SESSION['user_id'];
        $cn_name = (is_cashier() && !empty($pr_cn['full_name']))
            ? $pr_cn['full_name']
            : ($_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Admin'));

        // No-Show posts this exact, hidden (non-editable) reason string — this is how it's
        // distinguished from "Cancel Booking" (free-text admin-correction reason), which
        // never cascades. Only a No-Show on Session 1 of a 2-session package cascades to
        // cancel Session 2 too — a missed Session 1 forfeits the whole (non-refundable)
        // package, per confirmed client policy.
        $is_no_show  = ($cancel_reason === 'No-show — customer did not arrive');
        $is_session1 = !empty($chk_row['session_group_id']) && (int)$chk_row['session_group_id'] === $appt_id;
        $s2_cascaded_id = null;

        $conn->begin_transaction();
        try {
            $upd = $conn->prepare("UPDATE appointments SET status='cancelled', cancel_reason=?, cancelled_by=?, cancelled_by_name=? WHERE id=?");
            $upd->bind_param("sisi", $cancel_reason, $cn_by, $cn_name, $appt_id); $upd->execute(); $upd->close();
            void_order_if_unpaid($conn, $chk_row['order_item_id'] ?? null);

            if ($is_no_show && $is_session1) {
                $s2_chk = $conn->prepare("SELECT id, user_id, status, order_item_id FROM appointments WHERE session_group_id = ? AND id != ? LIMIT 1");
                $s2_chk->bind_param("ii", $appt_id, $appt_id);
                $s2_chk->execute();
                $s2_row = $s2_chk->get_result()->fetch_assoc();
                $s2_chk->close();

                if ($s2_row && !in_array($s2_row['status'], ['completed', 'declined', 'cancelled'])) {
                    $s2_cancel_reason = 'Package cancelled — Session 1 no-show';
                    $s2_upd = $conn->prepare("UPDATE appointments SET status='cancelled', cancel_reason=?, cancelled_by=?, cancelled_by_name=? WHERE id=?");
                    $s2_upd->bind_param("sisi", $s2_cancel_reason, $cn_by, $cn_name, $s2_row['id']);
                    $s2_upd->execute(); $s2_upd->close();
                    void_order_if_unpaid($conn, $s2_row['order_item_id'] ?? null);
                    $s2_cascaded_id = (int)$s2_row['id'];
                }
            }

            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollback();
            $message = "Failed to cancel appointment: " . htmlspecialchars($e->getMessage());
            $message_type = "danger";
            goto skip_cancel;
        }

        add_notification($conn, $chk_row['user_id'], 'appointment',
            'Appointment Cancelled',
            'Your ' . $chk_row['service_name'] . ' appointment has been cancelled.' . ($cancel_reason ? ' Reason: ' . $cancel_reason : ''),
            'appointments.php'
        );
        $_actor_cn = (is_cashier() && !empty($pr_cn['full_name']))
            ? ['id' => null, 'name' => $pr_cn['full_name'], 'role' => 'receptionist']
            : null;
        log_activity($conn, 'appointment_cancelled',
            "Cancelled appointment #{$appt_id} — {$chk_row['service_name']}",
            'appointment', $appt_id, $_actor_cn);

        if ($s2_cascaded_id) {
            add_notification($conn, $chk_row['user_id'], 'appointment',
                '2-Session Package Cancelled',
                'Session 2 of your ' . $chk_row['service_name'] . ' package has also been cancelled because Session 1 was a no-show.',
                'appointments.php'
            );
            log_activity($conn, 'appointment_cancelled',
                "Cascaded cancellation to appointment #{$s2_cascaded_id} (Session 2) — Session 1 (#{$appt_id}) was a no-show",
                'appointment', $s2_cascaded_id, $_actor_cn);
            $message = "Appointment #$appt_id marked as no-show — Session 2 (#$s2_cascaded_id) was also cancelled.";
        } else {
            $message = "Appointment #$appt_id marked as cancelled.";
        }
        $message_type = "success";
    } else {
        $message = "Cannot cancel — appointment not found or already completed/declined.";
        $message_type = "danger";
    }
    skip_cancel:;
}

// ── SET / CHANGE RESOURCE (Room / Chair / Head Spa) — AJAX ─────────────────────
// ── Slip number (the paper service slip) on the booking's order ──────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_slip') {
    verify_csrf_token();
    header('Content-Type: application/json');
    $ss_appt_id = intval($_POST['appt_id'] ?? 0);
    $ss_slip    = mb_substr(trim(sanitize_input($_POST['slip_number'] ?? '')), 0, 50);
    $ss_slip    = $ss_slip !== '' ? $ss_slip : null;
    $ss_q = $conn->prepare("SELECT oi.order_id FROM appointments a JOIN order_items oi ON oi.id = a.order_item_id WHERE a.id = ?");
    $ss_q->bind_param("i", $ss_appt_id); $ss_q->execute();
    $ss_order = (int)($ss_q->get_result()->fetch_assoc()['order_id'] ?? 0); $ss_q->close();
    if (!$ss_order) { echo json_encode(['success' => false, 'message' => 'Booking not found.']); exit(); }
    $ss_u = $conn->prepare("UPDATE orders SET slip_number = ? WHERE id = ?");
    $ss_u->bind_param("si", $ss_slip, $ss_order); $ss_u->execute(); $ss_u->close();
    // Rows already copied to the Daily Report spreadsheet follow the new number.
    $ss_r = $conn->prepare("UPDATE daily_report_spreadsheet_rows SET slip_no = ? WHERE order_id = ?");
    if ($ss_r) { $ss_r->bind_param("si", $ss_slip, $ss_order); $ss_r->execute(); $ss_r->close(); }
    echo json_encode(['success' => true]);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_extra_slip') {
    verify_csrf_token();
    header('Content-Type: application/json');
    $ses_extra_id = intval($_POST['extra_id'] ?? 0);
    $ses_slip     = mb_substr(trim(sanitize_input($_POST['slip_number'] ?? '')), 0, 50);
    $ses_slip     = $ses_slip !== '' ? $ses_slip : null;
    if ($ses_extra_id <= 0) { echo json_encode(['success' => false, 'message' => 'Add-on not found.']); exit(); }
    $ses_u = $conn->prepare("UPDATE appointment_extra_services SET slip_number = ? WHERE id = ?");
    $ses_u->bind_param("si", $ses_slip, $ses_extra_id); $ses_u->execute(); $ses_u->close();
    echo json_encode(['success' => true]);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_resource') {
    verify_csrf_token();
    header('Content-Type: application/json');
    $sr_appt_id     = intval($_POST['appt_id'] ?? 0);
    $sr_resource_id = intval($_POST['resource_id'] ?? 0);

    $sr_chk = $conn->prepare("SELECT a.status, a.appointment_date, a.duration_minutes, s.session_time FROM appointments a JOIN services s ON s.id = a.service_id WHERE a.id = ?");
    $sr_chk->bind_param("i", $sr_appt_id); $sr_chk->execute();
    $sr_row = $sr_chk->get_result()->fetch_assoc(); $sr_chk->close();

    if (!$sr_row || in_array($sr_row['status'], ['declined', 'cancelled'])) {
        echo json_encode(['success' => false, 'message' => 'Appointment not found or no longer active.']);
        exit();
    }

    if ($sr_resource_id > 0) {
        $sr_duration = (int)($sr_row['duration_minutes'] ?: $sr_row['session_time'] ?: 60);
        if (!is_resource_available($sr_resource_id, $sr_row['appointment_date'], $sr_duration, $sr_appt_id)) {
            echo json_encode(['success' => false, 'message' => 'That resource is no longer available for this time — please pick another.']);
            exit();
        }
        $sr_upd = $conn->prepare("UPDATE appointments SET resource_id = ? WHERE id = ?");
        $sr_upd->bind_param("ii", $sr_resource_id, $sr_appt_id);
    } else {
        $sr_upd = $conn->prepare("UPDATE appointments SET resource_id = NULL WHERE id = ?");
        $sr_upd->bind_param("i", $sr_appt_id);
    }
    $sr_upd->execute(); $sr_upd->close();

    log_activity($conn, 'appointment_resource_assigned',
        $sr_resource_id > 0
            ? "Assigned resource #{$sr_resource_id} to appointment #{$sr_appt_id}"
            : "Cleared resource assignment for appointment #{$sr_appt_id}",
        'appointment', $sr_appt_id);

    echo json_encode(['success' => true, 'message' => $sr_resource_id > 0 ? 'Resource assigned.' : 'Resource cleared.']);
    exit();
}

// For a multi-session extra added while the appointment wasn't checked in yet
// (status was 'assigned', not 'approved' -- see add_extra_service above),
// session 1 starts 'pending' just like every later session, since nothing
// had actually happened yet at add time. Call this whenever the appointment
// (or, for a session-count package, one of its own sessions) actually
// completes: it advances the EARLIEST still-pending session of every
// multi-session extra group on this appointment to 'completed', so "this
// visit happened" for the extra lines up with "this visit happened" for the
// appointment itself, instead of needing a separate manual click for a
// session that already occurred as part of today's visit.
function advance_extra_sessions(mysqli $conn, int $appt_id, int $actor_id, string $actor_name): void {
    $q = $conn->prepare("
        SELECT aes.id
        FROM appointment_extra_services aes
        JOIN (
            SELECT extra_group_id, MIN(session_number) AS min_sn
            FROM appointment_extra_services
            WHERE appointment_id = ? AND session_status = 'pending' AND extra_group_id IS NOT NULL
            GROUP BY extra_group_id
        ) m ON m.extra_group_id = aes.extra_group_id AND m.min_sn = aes.session_number
        WHERE aes.appointment_id = ? AND aes.session_status = 'pending'
    ");
    $q->bind_param("ii", $appt_id, $appt_id); $q->execute();
    $ids = array_column($q->get_result()->fetch_all(MYSQLI_ASSOC), 'id');
    $q->close();
    if (empty($ids)) return;
    $upd = $conn->prepare("UPDATE appointment_extra_services SET session_status='completed', session_completed_by=?, session_completed_by_name=?, session_completed_at=NOW() WHERE id=?");
    foreach ($ids as $id) {
        $upd->bind_param("isi", $actor_id, $actor_name, $id);
        $upd->execute();
    }
    $upd->close();
}

// ═══════════════════════════════════════════════════════════════════════════
// ACTIONS — approve / decline / complete
// ═══════════════════════════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['approve','decline','checkin_appointment','complete','save_per_person_inline','revert_complete','assign_extra_therapist','assign_person_slot','remove_person_slot','approve_pending','remove_extra_service','complete_extra_session','set_doctor_price','assign_package_component_therapist'])) {
    // AJAX actions return JSON — use the bool variant so a failed token
    // sends a parseable JSON error instead of die(plain-text).
    $_ajax_actions = ['assign_person_slot', 'remove_person_slot', 'assign_extra_therapist', 'approve_pending', 'remove_extra_service', 'complete_extra_session', 'set_doctor_price', 'assign_package_component_therapist'];
    if (in_array($_POST['action'] ?? '', $_ajax_actions)) {
        if (!verify_csrf_token_ajax()) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Session expired — please refresh the page and try again.']);
            exit();
        }
    } else {
        verify_csrf_token();
    }
    $action  = $_POST['action'];
    $appt_id = intval($_POST['appt_id'] ?? 0);

    $stmt = $conn->prepare("SELECT a.*, s.name AS service_name, s.session_time AS service_session_time FROM appointments a JOIN services s ON a.service_id=s.id WHERE a.id=?");
    $stmt->bind_param("i",$appt_id); $stmt->execute();
    $appt = $stmt->get_result()->fetch_assoc(); $stmt->close();

    if (!$appt) {
        $message = "Appointment not found."; $message_type = "danger";
    } else {

        // ── APPROVE ──────────────────────────────────────────────────────────
        if ($action === 'approve' && $appt['status'] === 'pending') {

            // Receptionist PIN check for approve
            $pr_approve = null;
            if (is_cashier()) {
                $entered_pin = trim($_POST['pin'] ?? '');
                $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
                $ps->bind_param("s", $entered_pin); $ps->execute();
                $pr_approve = $ps->get_result()->fetch_assoc(); $ps->close();
                if (!$pr_approve) {
                    $message = "Incorrect PIN. Approve action cancelled."; $message_type = "danger";
                    goto end_action;
                }
            }

            // Count total people covered (sum of people_handled, not row count)
            $chk = $conn->prepare("SELECT COALESCE(SUM(IFNULL(people_handled,1)),0) AS covered FROM appointment_therapists WHERE appointment_id=?");
            $chk->bind_param("i",$appt_id); $chk->execute();
            $assigned_count = (int)$chk->get_result()->fetch_assoc()['covered']; $chk->close();

            $people_needed = (int)($appt['people_count'] ?? 1);
            // Doctor service: nobody from the therapist list is assigned.
            if (service_is_medical($conn, (int)$appt['service_id'])) $assigned_count = max($assigned_count, $people_needed);

            if ($assigned_count === 0) {
                $message = "Cannot approve — assign at least one therapist first.";
                $message_type = "danger";
            } elseif ($assigned_count < $people_needed) {
                $message = "Cannot approve — this is a {$people_needed}-person booking. Only {$assigned_count} of {$people_needed} people have a therapist assigned.";
                $message_type = "danger";
            } else {
                $approver_id = (int)$_SESSION['user_id'];
                $approver_nm = (is_cashier() && !empty($pr_approve['full_name']))
                    ? $pr_approve['full_name']
                    : ($_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Admin'));

                // ── Discount (submitted from PIN modal form) ──────────────────
                $disc_type         = in_array($_POST['appt_discount_type'] ?? '', ['none','voucher','gift_card','senior','pwd','employee'])
                                     ? $_POST['appt_discount_type'] : 'none';
                $disc_voucher_type = $_POST['appt_voucher_type']   ?? 'cash';
                $disc_value        = floatval($_POST['appt_discount_value'] ?? 0);

                if (($disc_type === 'voucher' || $disc_type === 'gift_card') && $disc_value <= 0) {
                    $message = "Please enter the voucher amount, or select 'None' if no voucher is used.";
                    $message_type = "danger";
                    goto end_action;
                }

                // ── Payment method chosen at approval ─────────────────────────
                $appt_pay_method = in_array($_POST['appt_payment_method'] ?? '', ['cash','qrph','gcash','maya','bpi_debit','bpi_credit'])
                                   ? $_POST['appt_payment_method'] : 'cash';

                // Save discount to the linked order
                if ($disc_type !== 'none' && !empty($appt['order_item_id'])) {
                    $o_stmt = $conn->prepare("SELECT o.id, o.total_amount FROM orders o JOIN order_items oi ON oi.order_id=o.id WHERE oi.id=?");
                    $o_stmt->bind_param("i", $appt['order_item_id']); $o_stmt->execute();
                    $o_row = $o_stmt->get_result()->fetch_assoc(); $o_stmt->close();

                    if ($o_row) {
                        $orig = floatval($o_row['total_amount']);
                        // Not on excluded services (see config.php).
                        $disc_elig = appt_discount_eligible($conn, $appt_id, $orig, true, 0, $disc_type, voucher_scope_from_post());
                        $disc_amt = in_array($disc_type, PERSON_DISCOUNT_TYPES, true)
                            ? person_discount_amount($disc_type, $orig, min($disc_elig, $orig), (float)$disc_value, $disc_voucher_type === 'percent' ? 'percent' : 'fixed')
                            : 0.00;
                        $final_amt = max(0.00, $orig - $disc_amt);
                        $u = $conn->prepare("UPDATE orders SET discount_type=?, discount_amount=?, final_amount=? WHERE id=?");
                        $u->bind_param("sddi", $disc_type, $disc_amt, $final_amt, $o_row['id']); $u->execute(); $u->close();
                    }
                }

                $upd = $conn->prepare("UPDATE appointments SET status='assigned', approved_by=?, approved_by_name=? WHERE id=?");
                $upd->bind_param("isi",$approver_id,$approver_nm,$appt_id); $upd->execute(); $upd->close();

                if (!empty($appt['order_item_id'])) {
                    $po_s = $conn->prepare("SELECT o.id FROM orders o JOIN order_items oi ON oi.order_id=o.id WHERE oi.id=? LIMIT 1");
                    $po_s->bind_param("i", $appt['order_item_id']); $po_s->execute();
                    $po_r = $po_s->get_result()->fetch_assoc(); $po_s->close();
                    if (!empty($po_r['id'])) {
                        $po_id = (int)$po_r['id'];
                        $ord = $conn->prepare("UPDATE orders SET approval_status='approved', approved_by=?, approved_by_name=? WHERE id=? AND approval_status='pending'");
                        $ord->bind_param("isi", $approver_id, $approver_nm, $po_id); $ord->execute(); $ord->close();
                    }
                }

                $tn_s = $conn->prepare("SELECT t.full_name FROM appointment_therapists at2 JOIN therapists t ON t.id = at2.therapist_id WHERE at2.appointment_id = ? ORDER BY at2.id DESC LIMIT 1");
                $tn_s->bind_param("i", $appt_id); $tn_s->execute();
                $tn_row = $tn_s->get_result()->fetch_assoc(); $tn_s->close();
                $notif_therapist = $tn_row['full_name'] ?? 'your therapist';
                $notif_appt_time = date('F j, Y g:i A', strtotime($appt['appointment_date']));
                $notif_body = 'Your '.$appt['service_name'].' appointment has been confirmed! '
                            . htmlspecialchars($notif_therapist).' will be your therapist. '
                            . 'Please arrive by '.$notif_appt_time.'.';

                add_notification($conn,$appt['user_id'],'appointment','Appointment Confirmed!',
                    $notif_body, 'appointments.php');

                run_after_response(fn() => send_approval_email($conn, $appt_id));

                $message = "Appointment #$appt_id confirmed. Therapist: $notif_therapist."; $message_type = "success";
                $_actor_ap = (is_cashier() && !empty($pr_approve['full_name']))
                    ? ['id' => null, 'name' => $pr_approve['full_name'], 'role' => 'receptionist']
                    : null;
                log_activity($conn, 'appointment_approved',
                    "Approved appointment #{$appt_id} — {$appt['service_name']} (therapist: {$notif_therapist})",
                    'appointment', $appt_id, $_actor_ap);
            }

        // ── DECLINE ──────────────────────────────────────────────────────────
        } elseif ($action === 'decline' && in_array($appt['status'],['pending','approved','assigned'])) {

            // Receptionist PIN check for decline
            $pr = null;
            if (is_cashier()) {
                $entered_pin = trim($_POST['pin'] ?? '');
                $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
                $ps->bind_param("s", $entered_pin); $ps->execute();
                $pr = $ps->get_result()->fetch_assoc(); $ps->close();
                if (!$pr) {
                    $message = "Incorrect PIN. Decline action cancelled."; $message_type = "danger";
                    goto end_action;
                }
            }

            $dc_by   = (int)$_SESSION['user_id'];
            $dc_name = $_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Admin');
            $upd = $conn->prepare("UPDATE appointments SET status='declined', declined_by=?, declined_by_name=? WHERE id=?");
            $upd->bind_param("isi",$dc_by,$dc_name,$appt_id); $upd->execute(); $upd->close();
            void_order_if_unpaid($conn, $appt['order_item_id'] ?? null);

            if (!empty($appt['order_item_id'])) {
                $oi_stmt = $conn->prepare("SELECT order_id FROM order_items WHERE id=?");
                $oi_stmt->bind_param("i", $appt['order_item_id']); $oi_stmt->execute();
                $oi_row = $oi_stmt->get_result()->fetch_assoc(); $oi_stmt->close();
                if ($oi_row && $oi_row['order_id']) {
                    $upd_ord = $conn->prepare("UPDATE orders SET approval_status='declined' WHERE id=?");
                    $upd_ord->bind_param("i", $oi_row['order_id']); $upd_ord->execute(); $upd_ord->close();
                }
            }
            add_notification($conn,$appt['user_id'],'appointment','Appointment Declined',
                'Your '.$appt['service_name'].' appointment has been declined.','appointments.php');
            $message = "Appointment #$appt_id declined."; $message_type = "danger";
            $_actor_dc = (is_cashier() && !empty($pr['full_name']))
                ? ['id' => null, 'name' => $pr['full_name'], 'role' => 'receptionist']
                : null;
            log_activity($conn, 'appointment_declined',
                "Declined appointment #{$appt_id} — {$appt['service_name']}",
                'appointment', $appt_id, $_actor_dc);

        // ── COMPLETE ─────────────────────────────────────────────────────────
        // ── CHECK IN (assigned → approved) ───────────────────────────────────
        } elseif ($action === 'checkin_appointment' && $appt['status'] === 'assigned') {

            // ── Block if any slot still has no specific therapist ─────────────────────
            $ci_people_needed = (int)($appt['people_count'] ?? 1);
            $ci_fc = $conn->prepare("SELECT COUNT(*) AS c FROM appointment_therapists WHERE appointment_id=? AND therapist_id IS NOT NULL");
            $ci_fc->bind_param("i", $appt_id); $ci_fc->execute();
            $ci_filled = (int)$ci_fc->get_result()->fetch_assoc()['c']; $ci_fc->close();

            if ($ci_filled < $ci_people_needed && !service_is_medical($conn, (int)$appt['service_id'])) {
                $message = 'Cannot check in — assign a therapist to all '
                         . $ci_people_needed . ' person slot(s) first ('
                         . $ci_filled . '/' . $ci_people_needed . ' assigned).';
                $message_type = 'danger';
                goto end_action;
            }

            $et_q = $conn->prepare("
                SELECT s.name AS svc_name
                FROM appointment_extra_services aes
                JOIN services s ON s.id = aes.service_id
                WHERE aes.appointment_id = ? AND aes.therapist_id IS NULL AND s.is_medical = 0 AND aes.is_upgrade_topup = 0");
            service_is_medical($conn, 0); // makes sure services.is_medical exists
            $et_q->bind_param("i", $appt_id); $et_q->execute();
            $_uc_extra = [];
            foreach ($et_q->get_result()->fetch_all(MYSQLI_ASSOC) as $_er)
                $_uc_extra[] = $_er['svc_name'];
            $et_q->close();

            if (!empty($_uc_extra)) {
                $message = 'Cannot check in — assign a therapist to extra service(s): '
                         . implode(', ', $_uc_extra) . '.';
                $message_type = 'danger';
                goto end_action;
            }

            // Receptionist PIN check for check-in
            $pr_ci = null;
            if (is_cashier()) {
                $entered_pin = trim($_POST['pin'] ?? '');
                $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
                $ps->bind_param("s", $entered_pin); $ps->execute();
                $pr_ci = $ps->get_result()->fetch_assoc(); $ps->close();
                if (!$pr_ci) {
                    $message = "Incorrect PIN. Check-in action cancelled."; $message_type = "danger";
                    goto end_action;
                }
            }

            // ── Pay Now / Pay Later choice ────────────────────────────────────
            $pay_choice = sanitize_input($_POST['pay_choice'] ?? '');
            if (!in_array($pay_choice, ['now', 'later'])) {
                $message = 'Please choose Pay Now or Pay Later.'; $message_type = 'danger';
                goto end_action;
            }
            // Unpaid / Charge to chosen at check-in: nothing is collected now;
            // the choice is kept and the Unpaid is recorded at Complete.
            $ci_owe = in_array($_POST['owe_method'] ?? '', ['unpaid', 'charge'], true) ? $_POST['owe_method'] : '';
            $ci_owe_to = $ci_owe === 'charge' ? trim(sanitize_input($_POST['owe_to'] ?? '')) : '';
            if ($ci_owe === 'charge' && $ci_owe_to === '') {
                $message = 'Type the company or hotel to charge it to.'; $message_type = 'danger';
                goto end_action;
            }
            if ($ci_owe !== '') {
                $pay_choice = 'later';
                $conn->query("ALTER TABLE appointments ADD COLUMN IF NOT EXISTS owe_method VARCHAR(10) NULL, ADD COLUMN IF NOT EXISTS owe_to VARCHAR(120) NULL");
                $ow = $conn->prepare("UPDATE appointments SET owe_method = ?, owe_to = ? WHERE id = ?");
                $ow->bind_param("ssi", $ci_owe, $ci_owe_to, $appt_id); $ow->execute(); $ow->close();
            }

            // ── Check-in + payment + Session 2 advance attribution — atomic transaction ──
            $conn->begin_transaction();
            try {
                if ($pay_choice === 'now' && !empty($appt['order_item_id'])) {
                    $ci_pm = sanitize_input($_POST['pay_method'] ?? 'cash');
                    $ci_allowed_pm = ['cash','gcash','maya','qrph','card','swiper'];
                    if (!in_array($ci_pm, $ci_allowed_pm)) $ci_pm = 'cash';

                    $ci_disc_type = sanitize_input($_POST['discount_type'] ?? 'none');
                    if (!in_array($ci_disc_type, ['none','pwd','senior','employee','voucher','celebration'])) $ci_disc_type = 'none';

                    $po = $conn->prepare("SELECT o.id, o.total_amount FROM orders o JOIN order_items oi ON oi.order_id=o.id WHERE oi.id=? LIMIT 1");
                    $po->bind_param("i", $appt['order_item_id']); $po->execute();
                    $po_row = $po->get_result()->fetch_assoc(); $po->close();

                    if ($po_row) {
                        // The check-in bill shown to the customer (openCheckinModal's
                        // "Buong Bill") is session + every extra service already attached
                        // at check-in time, and Pay Now is presented as settling that
                        // whole total — so the amount actually marked paid here, and the
                        // discount base, must include those extras too. Previously this
                        // only used the session's own total_amount, so a "Pay Now"
                        // check-in silently left attached extras unpaid even though the
                        // customer paid the combined total shown on screen.
                        $ci_es_q = $conn->prepare("SELECT COALESCE(SUM(charged_price),0) AS t FROM appointment_extra_services WHERE appointment_id=? AND payment_status != 'paid'");
                        $ci_es_q->bind_param("i", $appt_id); $ci_es_q->execute();
                        $ci_extras_total = floatval($ci_es_q->get_result()->fetch_assoc()['t'] ?? 0); $ci_es_q->close();

                        $ci_base = floatval($po_row['total_amount']) + $ci_extras_total;
                        // Senior / PWD / Staff / Voucher: only for the people who
                        // qualify, and not on excluded services (see config.php).
                        $ci_people = max(0, (int)($_POST['discount_people'] ?? 0));
                        $ci_scope = voucher_scope_from_post();
                        $ci_elig = appt_discount_eligible($conn, $appt_id, floatval($po_row['total_amount']), true, $ci_people, $ci_disc_type, $ci_scope);
                        $ci_disc_amt = 0.00;
                        if ($ci_disc_type === 'pwd' || $ci_disc_type === 'senior' || $ci_disc_type === 'employee') {
                            $ci_disc_amt = person_discount_amount($ci_disc_type, $ci_base, $ci_elig);
                        } elseif ($ci_disc_type === 'voucher') {
                            $ci_vchr_type  = sanitize_input($_POST['voucher_type']  ?? 'percent');
                            if (!in_array($ci_vchr_type, ['percent', 'fixed'])) $ci_vchr_type = 'percent';
                            $ci_vchr_value = floatval($_POST['voucher_value'] ?? 0);
                            if ($ci_vchr_value > 0) {
                                $ci_disc_amt = person_discount_amount('voucher', $ci_base, $ci_elig, $ci_vchr_value, $ci_vchr_type);
                            } else {
                                $message .= ($message ? ' ' : '') . 'Voucher amount not entered — no discount applied.';
                                $ci_disc_type = 'none';
                            }
                        } elseif ($ci_disc_type === 'celebration') {
                            // Celebration: a percentage off, same as at Mark Complete.
                            $ci_celeb_pct = min(100.0, max(0.0, floatval($_POST['voucher_value'] ?? 0)));
                            if ($ci_celeb_pct > 0) {
                                $ci_disc_amt = round($ci_base * $ci_celeb_pct / 100, 2);
                            } else {
                                $message .= ($message ? ' ' : '') . 'Celebration percentage not entered — no discount applied.';
                                $ci_disc_type = 'none';
                            }
                        }
                        if ($ci_disc_amt <= 0) $ci_disc_type = 'none'; // the discount doesn't reach these services
                        $ci_final = max(0.00, $ci_base - $ci_disc_amt);

                        $u = $conn->prepare("UPDATE orders SET payment_status='paid', payment_method=?, discount_type=?, discount_amount=?, final_amount=? WHERE id=? AND payment_status != 'paid'");
                        $u->bind_param("ssddi", $ci_pm, $ci_disc_type, $ci_disc_amt, $ci_final, $po_row['id']);
                        $u->execute(); $u->close();
                        if ($ci_disc_type === 'voucher') save_voucher_label($conn, (int)$po_row['id'], trim((string)($_POST['voucher_label'] ?? '')) ?: VOUCHER_SCOPES[$ci_scope]);

                        if ($ci_extras_total > 0) {
                            $ci_es_upd = $conn->prepare("UPDATE appointment_extra_services SET payment_status='paid', payment_method=? WHERE appointment_id=? AND payment_status != 'paid'");
                            $ci_es_upd->bind_param("si", $ci_pm, $appt_id);
                            $ci_es_upd->execute(); $ci_es_upd->close();
                        }
                    }
                }
                // Products added to this visit are paid with it.
                if ($pay_choice === 'now') {
                    $ci_pm_p = sanitize_input($_POST['pay_method'] ?? 'cash');
                    visit_products_settle($conn, $appt_id, in_array($ci_pm_p, ['cash','gcash','maya','qrph','card','swiper'], true) ? $ci_pm_p : 'cash');
                }

                // ── 2-Session Package: attribute Session 2's portion as an advance ──
                // Only when this check-in is for Session 1 (id = session_group_id) AND
                // the shared order is now actually paid in full (just now via Pay Now
                // above, or already paid earlier some other way) — never trust
                // $pay_choice alone, re-check the order's real current state.
                if (!empty($appt['session_group_id']) && (int)$appt['session_group_id'] === (int)$appt['id']
                    && !empty($appt['order_item_id'])) {
                    $s2ord = $conn->prepare("SELECT o.payment_status, o.payment_method, o.paymongo_method
                                              FROM orders o JOIN order_items oi ON oi.order_id=o.id
                                              WHERE oi.id=? LIMIT 1");
                    $s2ord->bind_param("i", $appt['order_item_id']);
                    $s2ord->execute();
                    $s2ord_row = $s2ord->get_result()->fetch_assoc();
                    $s2ord->close();

                    if ($s2ord_row && $s2ord_row['payment_status'] === 'paid') {
                        $s2row = $conn->prepare("SELECT id, charged_price FROM appointments WHERE session_group_id = ? AND id != ? LIMIT 1");
                        $s2row->bind_param("ii", $appt_id, $appt_id);
                        $s2row->execute();
                        $s2_appt = $s2row->get_result()->fetch_assoc();
                        $s2row->close();

                        if ($s2_appt) {
                            // Prefer paymongo_method (actual online channel) over the generic
                            // payment_method, same precedence the Daily Report itself uses.
                            $s2_adv_pm = $s2ord_row['paymongo_method'] ?: $s2ord_row['payment_method'];
                            $s2_allowed_pm = ['cash','gcash','maya','qrph','card','swiper'];
                            if (!in_array($s2_adv_pm, $s2_allowed_pm)) $s2_adv_pm = 'cash';

                            // Session 2's OWN stored charged_price (locked in at booking time —
                            // never session2_price minus the service's CURRENT price, which may
                            // have since been edited in Services).
                            $s2_adv_upd = $conn->prepare("UPDATE appointments SET advance_payment = ?, advance_payment_date = CURDATE(), advance_payment_method = ? WHERE id = ?");
                            $s2_adv_upd->bind_param("dsi", $s2_appt['charged_price'], $s2_adv_pm, $s2_appt['id']);
                            $s2_adv_upd->execute(); $s2_adv_upd->close();
                        }
                    }
                }

                $ci_by   = (int)$_SESSION['user_id'];
                $ci_name = (is_cashier() && !empty($pr_ci['full_name']))
                    ? $pr_ci['full_name']
                    : ($_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Admin'));
                $ci_stmt = $conn->prepare("UPDATE appointments SET status='approved', approved_by=?, approved_by_name=? WHERE id=? AND status='assigned'");
                $ci_stmt->bind_param("isi", $ci_by, $ci_name, $appt_id);
                $ci_stmt->execute(); $ci_stmt->close();

                // Session Package: checking in the appointment itself also checks in
                // Session 1 — its own separate Check In control is hidden in the UI
                // (render_card) since this makes it redundant. No-op for appointments
                // with no session package rows.
                $ci_s1 = $conn->prepare("UPDATE appointment_sessions SET status='checked_in', checked_in_at=NOW() WHERE appointment_id=? AND session_number=1 AND status='scheduled'");
                $ci_s1->bind_param("i", $appt_id); $ci_s1->execute(); $ci_s1->close();

                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                $message = "Failed to check in appointment: " . htmlspecialchars($e->getMessage());
                $message_type = "danger";
                goto end_action;
            }
            // ── End atomic transaction ────────────────────────────────────────────

            add_notification($conn, $appt['user_id'], 'appointment', 'You\'ve been checked in!',
                'You have been checked in for your '.$appt['service_name'].' appointment. Your session will begin shortly.',
                'appointments.php');

            $message = "Customer checked in for Appointment #$appt_id."; $message_type = "success";
            $_actor_ci = (is_cashier() && !empty($pr_ci['full_name']))
                ? ['id' => null, 'name' => $pr_ci['full_name'], 'role' => 'receptionist']
                : null;
            log_activity($conn, 'appointment_checkedin',
                "Checked in customer for appointment #{$appt_id} — {$appt['service_name']}",
                'appointment', $appt_id, $_actor_ci);

        // ── COMPLETE (approved → completed) ──────────────────────────────────
        } elseif ($action === 'complete' && $appt['status'] === 'approved') {

            // Receptionist PIN check for complete
            $pr = null;
            if (is_cashier()) {
                $entered_pin = trim($_POST['pin'] ?? '');
                $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
                $ps->bind_param("s", $entered_pin); $ps->execute();
                $pr = $ps->get_result()->fetch_assoc(); $ps->close();
                if (!$pr) {
                    $message = "Incorrect PIN. Complete action cancelled."; $message_type = "danger";
                    goto end_action;
                }
            }
            // ── Guard: every assigned person-slot must have a real therapist
            // before completion, so commission can actually be calculated.
            // "Any Available" (NULL) is fine at booking/approval time, but
            // must be resolved to a specific therapist by completion.
            $cp_unresolved = $conn->prepare("SELECT COUNT(*) AS c FROM appointment_therapists WHERE appointment_id=? AND therapist_id IS NULL");
            $cp_unresolved->bind_param("i", $appt_id); $cp_unresolved->execute();
            $cp_unresolved_count = (int)$cp_unresolved->get_result()->fetch_assoc()['c']; $cp_unresolved->close();
            if ($cp_unresolved_count > 0 && !service_is_medical($conn, (int)$appt['service_id'])) {
                $message = "Assign a specific therapist (not \"Any Available\") to every person slot before completing — commission can't be calculated otherwise.";
                $message_type = "danger";
                goto end_action;
            }

            $cp_by   = (int)$_SESSION['user_id'];
            $cp_name = (is_cashier() && !empty($pr['full_name']))
                ? $pr['full_name']
                : ($_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Admin'));
            $cp_pay_method = sanitize_input($_POST['complete_pay_method'] ?? 'cash');
            if (!in_array($cp_pay_method, ['cash','gcash','maya','qrph','card','swiper','unpaid','charge','later'])) $cp_pay_method = 'cash';
            // 'charge' (Charge to): an Unpaid billed to a company or hotel.
            $cp_is_charge = $cp_pay_method === 'charge';
            if ($cp_is_charge) $cp_pay_method = 'unpaid';
            // 'later': one of a guest's several services from one booking, done
            // before the last one. It stays unpaid and is paid together with the
            // last service (Pay for this guest). Only for such a visit.
            $cp_later = false;
            if ($cp_pay_method === 'later') {
                $cl_q = $conn->prepare("
                    SELECT COUNT(*) AS c FROM appointments a2
                    JOIN order_items oi2 ON oi2.id = a2.order_item_id JOIN orders o2 ON o2.id = oi2.order_id
                    JOIN order_items oi1 ON oi1.id = ? JOIN orders o1 ON o1.id = oi1.order_id
                    WHERE o1.booking_group IS NOT NULL AND o2.booking_group = o1.booking_group
                      AND o2.customer_name = o1.customer_name AND a2.id != ?
                      AND a2.status NOT IN ('completed','cancelled','declined')");
                $cl_oi = (int)($appt['order_item_id'] ?? 0);
                $cl_q->bind_param("ii", $cl_oi, $appt_id); $cl_q->execute();
                $cp_later = (int)$cl_q->get_result()->fetch_assoc()['c'] > 0; $cl_q->close();
                if (!$cp_later) {
                    $message = "This is the customer's last service: choose how they paid.";
                    $message_type = "danger";
                    goto end_action;
                }
            }
            $cp_unpaid_billto = trim(sanitize_input($_POST['complete_unpaid_billto'] ?? ''));
            if ($cp_is_charge && $cp_unpaid_billto === '') {
                $message = 'Type the company or hotel to charge it to.'; $message_type = 'danger';
                goto end_action;
            }

            // ── Completion discount — server-side recompute (never trust client totals) ──
            $cd_type  = sanitize_input($_POST['complete_disc_type'] ?? 'none');
            if (!in_array($cd_type, ['none','voucher','senior','pwd','employee','celebration'])) $cd_type = 'none';
            $cd_vtype  = sanitize_input($_POST['complete_voucher_type'] ?? 'cash');
            if (!in_array($cd_vtype, ['cash','percent'])) $cd_vtype = 'cash';
            $cd_vvalue = max(0.0, floatval($_POST['complete_voucher_value'] ?? 0));

            // Check if order was already paid at check-in
            $order_already_paid = false;
            $oi_r2 = null;
            if (!empty($appt['order_item_id'])) {
                $oi_s2 = $conn->prepare("SELECT o.id, o.payment_status, o.total_amount, o.discount_amount, o.customer_name FROM orders o JOIN order_items oi ON oi.order_id=o.id WHERE oi.id=? LIMIT 1");
                $oi_s2->bind_param("i", $appt['order_item_id']); $oi_s2->execute();
                $oi_r2 = $oi_s2->get_result()->fetch_assoc(); $oi_s2->close();
                $order_already_paid = ($oi_r2 && $oi_r2['payment_status'] === 'paid');
            }

            if (!$order_already_paid && !$cp_later) {
                if ($cd_type === 'voucher' && $cd_vvalue <= 0) {
                    $message = "Please enter the voucher amount, or select 'None' if no voucher is used.";
                    $message_type = "danger";
                    goto end_action;
                }
                if ($cd_type === 'celebration' && $cd_vvalue <= 0) {
                    $message = "Please enter the celebration discount percentage, or select 'None' if no discount is used.";
                    $message_type = "danger";
                    goto end_action;
                }

                // Fetch unpaid extras for server-side math
                $sv_es_stmt = $conn->prepare("SELECT charged_price, payment_status FROM appointment_extra_services WHERE appointment_id=?");
                $sv_es_stmt->bind_param("i", $appt_id); $sv_es_stmt->execute();
                $sv_es_rows = $sv_es_stmt->get_result()->fetch_all(MYSQLI_ASSOC); $sv_es_stmt->close();
                $sv_extras = array_sum(array_map(
                    fn($r) => ($r['payment_status'] !== 'paid') ? floatval($r['charged_price']) : 0.0,
                    $sv_es_rows
                ));

                if ($oi_r2) {
                    $sv_orig  = floatval($oi_r2['total_amount']);
                    $sv_bdisc = floatval($oi_r2['discount_amount']);
                    $sv_gross = $sv_orig + $sv_extras;

                    // Compute completion discount server-side. Senior / PWD / Staff /
                    // Voucher only for the people who qualify and not on excluded
                    // services (see config.php); Celebration on the whole bill.
                    $cd_people = max(0, (int)($_POST['discount_people'] ?? 0));
                    $cd_scope  = voucher_scope_from_post();
                    $cd_elig   = appt_discount_eligible($conn, $appt_id, $sv_orig, true, $cd_people, $cd_type, $cd_scope);
                    $cd_amount = $cd_type === 'none' ? 0.0
                        : person_discount_amount($cd_type, $sv_gross, $cd_elig, $cd_vvalue, $cd_vtype === 'percent' ? 'percent' : 'fixed');
                    // Clamp: completion discount cannot make combined discount exceed gross
                    $cd_amount = max(0.0, min($cd_amount, max(0.0, $sv_gross - $sv_bdisc)));
                    if ($cd_amount <= 0) $cd_type = 'none'; // the discount doesn't reach these services
                    $new_final = max(0.0, $sv_orig + $sv_extras - $sv_bdisc - $cd_amount);

                    if ($cp_pay_method === 'unpaid') {
                        // Charged to account (e.g. corporate/hotel billing) — the sale
                        // is still recognized (completed appointment, final_amount set),
                        // but no payment is collected now. Bridge it into Unpaids Corp
                        // so it's tracked as a receivable instead of silently vanishing.
                        $upd_ord = $conn->prepare("UPDATE orders SET payment_status='unpaid', final_amount=?, completion_discount_type=?, completion_discount_amount=?, completion_voucher_type=?, completion_voucher_value=? WHERE id=?");
                        $upd_ord->bind_param("dsdsdi", $new_final, $cd_type, $cd_amount, $cd_vtype, $cd_vvalue, $oi_r2['id']);
                        $upd_ord->execute(); $upd_ord->close();
                        if ($cd_type === 'voucher') save_voucher_label($conn, (int)$oi_r2['id'], trim((string)($_POST['voucher_label'] ?? '')) ?: VOUCHER_SCOPES[$cd_scope]);

                        $unpaid_amount = max(0.0, $new_final - floatval($appt['advance_payment'] ?? 0));
                        if ($unpaid_amount > 0) {
                            $unpaid_name = $cp_unpaid_billto !== '' ? $cp_unpaid_billto
                                : ($oi_r2['customer_name'] ?: ($appt['full_name'] ?? 'Unknown'));

                            // Self-heal: unpaids_corp predates any appointment/order linkage.
                            $_upc_cols = array_column($conn->query("SHOW COLUMNS FROM unpaids_corp")->fetch_all(MYSQLI_ASSOC), 'Field');
                            if (!in_array('appointment_id', $_upc_cols)) {
                                $conn->query("ALTER TABLE unpaids_corp ADD COLUMN appointment_id INT NULL, ADD COLUMN order_id INT NULL");
                            }

                            $up_by  = (int)$_SESSION['user_id'];
                            $up_ins = $conn->prepare("INSERT INTO unpaids_corp (report_date, client_name, amount, series, created_by, appointment_id, order_id) VALUES (CURDATE(), ?, ?, ?, ?, ?, ?)");
                            $up_series = ($cp_is_charge ? 'CHARGE APT-' : 'APT-') . $appt_id;
                            $up_ins->bind_param("sdsiii", $unpaid_name, $unpaid_amount, $up_series, $up_by, $appt_id, $oi_r2['id']);
                            $up_ins->execute(); $up_ins->close();
                        }
                    } else {
                        $upd_ord = $conn->prepare("UPDATE orders SET payment_status='paid', payment_method=?, final_amount=?, completion_discount_type=?, completion_discount_amount=?, completion_voucher_type=?, completion_voucher_value=? WHERE id=? AND payment_status != 'paid'");
                        $upd_ord->bind_param("sdsdsdi", $cp_pay_method, $new_final, $cd_type, $cd_amount, $cd_vtype, $cd_vvalue, $oi_r2['id']);
                        $upd_ord->execute(); $upd_ord->close();
                        if ($cd_type === 'voucher') save_voucher_label($conn, (int)$oi_r2['id'], trim((string)($_POST['voucher_label'] ?? '')) ?: VOUCHER_SCOPES[$cd_scope]);
                    }
                }

            }

            // Mark unpaid extras paid — skipped when charging the whole visit to an
            // account, since those extras haven't actually been paid either.
            // Runs unconditionally otherwise so extras added after check-in are
            // settled even when the main order was already paid.
            if ($cp_pay_method !== 'unpaid' && !$cp_later) {
                $es_paid_upd = $conn->prepare("UPDATE appointment_extra_services SET payment_status='paid', payment_method=? WHERE appointment_id=? AND payment_status='unpaid'");
                $es_paid_upd->bind_param("si", $cp_pay_method, $appt_id); $es_paid_upd->execute(); $es_paid_upd->close();
                visit_products_settle($conn, $appt_id, $cp_pay_method); // products added to this visit
            } elseif ($cp_pay_method === 'unpaid') {
                // Unpaid / Charge to: the visit's products are owed too. They count
                // as sold today and their amount is added to the Unpaids entry.
                $cp_prod = visit_products_settle($conn, $appt_id, 'onsite');
                if ($cp_prod > 0) {
                    $cp_up = $conn->prepare("UPDATE unpaids_corp SET amount = amount + ? WHERE appointment_id = ? ORDER BY id DESC LIMIT 1");
                    $cp_up->bind_param("di", $cp_prod, $appt_id); $cp_up->execute();
                    $cp_hit = $cp_up->affected_rows; $cp_up->close();
                    if (!$cp_hit) {
                        $cp_nm = $cp_unpaid_billto !== '' ? $cp_unpaid_billto : ($oi_r2['customer_name'] ?? ($appt['full_name'] ?? 'Unknown'));
                        $cp_ser = ($cp_is_charge ? 'CHARGE APT-' : 'APT-') . $appt_id; $cp_uby = (int)$_SESSION['user_id'];
                        $cp_ins = $conn->prepare("INSERT INTO unpaids_corp (report_date, client_name, amount, series, created_by, appointment_id) VALUES (CURDATE(), ?, ?, ?, ?, ?)");
                        $cp_ins->bind_param("sdsii", $cp_nm, $cp_prod, $cp_ser, $cp_uby, $appt_id); $cp_ins->execute(); $cp_ins->close();
                    }
                }
            }
            // This visit is concluding now — whichever session of each
            // multi-session extra was still waiting on "has this happened yet"
            // happened as part of it. See advance_extra_sessions() above.
            advance_extra_sessions($conn, $appt_id, $cp_by, $cp_name);

            // ── Appointment status + supply deduction — atomic transaction ────────
            $conn->begin_transaction();
            try {
                $upd = $conn->prepare("UPDATE appointments SET status='completed', completed_by=?, completed_by_name=?, celebration_discount=0 WHERE id=?");
                $upd->bind_param("isi", $cp_by, $cp_name, $appt_id);
                $upd->execute(); $upd->close();

                // ── Supply deduction (Phase 2) ────────────────────────────────────
                // Gated off by default (see AUTO_SUPPLY_DEDUCTION_ENABLED in config.php):
                // inventory currently relies on Deliveries + Physical Count variance
                // instead of guessed per-appointment recipes. Flip that flag once real
                // service_supply_usage recipes are confirmed accurate.
                if (AUTO_SUPPLY_DEDUCTION_ENABLED) {
                    $_ppl   = max(1, intval($appt['people_count'] ?? 1));
                    $_svc_d = (int)$appt['service_id'];
                    $_rs    = $conn->prepare("SELECT supply_id, quantity_per_person FROM service_supply_usage WHERE service_id = ?");
                    $_rs->bind_param("i", $_svc_d); $_rs->execute();
                    $_rrows = $_rs->get_result()->fetch_all(MYSQLI_ASSOC); $_rs->close();
                    foreach ($_rrows as $_rr) {
                        $_sid    = (int)$_rr['supply_id'];
                        $_qty    = floatval($_rr['quantity_per_person']) * $_ppl;
                        $_sb_s   = $conn->prepare("SELECT current_stock FROM supplies WHERE id = ? AND deleted_at IS NULL");
                        $_sb_s->bind_param("i", $_sid); $_sb_s->execute();
                        $_sb_row  = $_sb_s->get_result()->fetch_assoc(); $_sb_s->close();
                        if ($_sb_row === null) {
                            // Supply is archived — log the skip with stock_before/after = 0; do not deduct
                            $_sbefore = 0.0; $_safter = 0.0;
                        } else {
                            $_sbefore = (float)$_sb_row['current_stock'];
                            $_ud     = $conn->prepare("UPDATE supplies SET current_stock = GREATEST(0, current_stock - ?) WHERE id = ? AND deleted_at IS NULL");
                            $_ud->bind_param("di", $_qty, $_sid); $_ud->execute(); $_ud->close();
                            $_sa_s   = $conn->prepare("SELECT current_stock FROM supplies WHERE id = ? AND deleted_at IS NULL");
                            $_sa_s->bind_param("i", $_sid); $_sa_s->execute();
                            $_safter  = (float)($_sa_s->get_result()->fetch_assoc()['current_stock'] ?? 0); $_sa_s->close();
                        }
                        $_sul    = $conn->prepare("INSERT INTO supply_usage_log (appointment_id, supply_id, quantity_deducted, stock_before, stock_after) VALUES (?, ?, ?, ?, ?)");
                        $_sul->bind_param("iiddd", $appt_id, $_sid, $_qty, $_sbefore, $_safter); $_sul->execute(); $_sul->close();
                    }
                }
                // ── End supply deduction ──────────────────────────────────────────

                if (!empty($appt['order_item_id'])) {
                    $oi_stmt = $conn->prepare("SELECT order_id FROM order_items WHERE id=?");
                    $oi_stmt->bind_param("i", $appt['order_item_id']); $oi_stmt->execute();
                    $oi_row = $oi_stmt->get_result()->fetch_assoc(); $oi_stmt->close();
                    if ($oi_row && $oi_row['order_id']) {
                        // Only mark the shared order 'completed' once EVERY appointment tied
                        // to it (across all its order_items — e.g. both sessions of a
                        // 2-session package) has itself reached 'completed'. A normal
                        // single-appointment order always has exactly one order_item, so
                        // this is trivially true the moment that one appointment completes
                        // (the UPDATE above already ran in this same transaction) — unchanged
                        // behavior for non-2-session bookings.
                        $_ord_done_chk = $conn->prepare("
                            SELECT COUNT(*) AS c
                            FROM order_items oi
                            JOIN appointments a2 ON a2.order_item_id = oi.id
                            WHERE oi.order_id = ? AND a2.status != 'completed'
                        ");
                        $_ord_done_chk->bind_param("i", $oi_row['order_id']);
                        $_ord_done_chk->execute();
                        $_ord_still_pending = (int)$_ord_done_chk->get_result()->fetch_assoc()['c'];
                        $_ord_done_chk->close();

                        if ($_ord_still_pending === 0) {
                            $upd_ord = $conn->prepare("UPDATE orders SET approval_status='completed' WHERE id=?");
                            $upd_ord->bind_param("i", $oi_row['order_id']); $upd_ord->execute(); $upd_ord->close();
                        }
                    }
                }

                $conn->commit();
            } catch (Throwable $e) {
                $conn->rollback();
                $message = "Failed to complete appointment: " . htmlspecialchars($e->getMessage());
                $message_type = "danger";
                goto end_action;
            }
            // ── End atomic transaction ────────────────────────────────────────────

            // ── Calculate and save commission for each assigned therapist ────
            // charged_price is on the appointment row; fallback to order total_amount
            $charged_for_commission = floatval($appt['charged_price'] ?? 0);
            if ($charged_for_commission <= 0 && !empty($appt['order_item_id'])) {
                $cp_s = $conn->prepare("SELECT o.total_amount FROM orders o JOIN order_items oi ON oi.order_id=o.id WHERE oi.id=?");
                $cp_s->bind_param("i", $appt['order_item_id']); $cp_s->execute();
                $cp_r = $cp_s->get_result()->fetch_assoc(); $cp_s->close();
                $charged_for_commission = floatval($cp_r['total_amount'] ?? 0);
            }

            $at_list = $conn->prepare("SELECT id, therapist_id, IFNULL(people_handled, 1) AS people_handled, IFNULL(person_slot, 1) AS person_slot, notes FROM appointment_therapists WHERE appointment_id=?");
            $at_list->bind_param("i", $appt_id); $at_list->execute();
            $done_therapists = $at_list->get_result()->fetch_all(MYSQLI_ASSOC); $at_list->close();

            // Per person_slot, the "default" therapist is whoever's row ISN'T
            // a package-component override (see assign_package_component_therapist)
            // -- an unoverridden component is credited to them.
            $slot_default_tid = [];
            foreach ($done_therapists as $dt) {
                $slot = (int)$dt['person_slot'];
                if (($dt['notes'] ?? '') !== 'pkg_override') {
                    $slot_default_tid[$slot] = (int)$dt['therapist_id']; // the real main row wins
                } elseif (!isset($slot_default_tid[$slot])) {
                    $slot_default_tid[$slot] = (int)$dt['therapist_id']; // fallback if no main row found
                }
            }

            $svc_id = $appt['service_id'] ?? null;

            foreach ($done_therapists as $dt) {
                $tid = $dt['therapist_id'];
                $ph  = max(1, intval($dt['people_handled']));  // people this therapist handled
                $commission_amt = 0.00;

                // Package service (bundles 2+ real services under one combined
                // price, e.g. "Package 2" = Express Head Spa + Foot Massage) --
                // commission is the SUM of each component's own standalone
                // commission, not one rate applied to this service's own price.
                $done_pkg_components = $svc_id ? get_package_components($conn, (int)$svc_id) : [];
                if ($svc_id && $charged_for_commission > 0 && !empty($done_pkg_components)) {
                    $dt_default_tid = $slot_default_tid[(int)$dt['person_slot']] ?? (int)$tid;
                    $commission_amt = compute_package_commission($conn, (int)$svc_id, $dt_default_tid, (int)$appt_id, (int)$dt['person_slot'], (int)$tid)['total'] * $ph;
                } elseif ($svc_id && ($charged_for_commission > 0 || ($appt['rate_type'] ?? '') === 'influencer')) {
                    // Influencer / PR bookings are ₱0 by design but still pay the
                    // therapist the influencer flat rate, so they skip the "> 0" gate.
                    $cm = $conn->prepare("
                        SELECT commission_percent, influencer_flat_rate
                        FROM therapist_commission
                        WHERE therapist_id = ? AND service_id = ?
                        LIMIT 1
                    ");
                    $cm->bind_param("ii", $tid, $svc_id); $cm->execute();
                    $cm_row = $cm->get_result()->fetch_assoc(); $cm->close();

                    if ($cm_row) {
                        $rate_type_appt = $appt['rate_type'] ?? 'regular';
                        // FIXED: Bug 2 — charged_for_commission is now the TOTAL for all people;
                        // divide by people_count to get per-person price, then multiply by people_handled
                        $people_total     = max(1, intval($appt['people_count'] ?? 1));
                        $per_person_price = $charged_for_commission / $people_total;
                        if ($rate_type_appt === 'influencer') {
                            $commission_amt = floatval($cm_row['influencer_flat_rate']) * $ph;
                        } elseif ($rate_type_appt === 'hotel') {
                            $reg_q = $conn->prepare("SELECT price FROM services WHERE id=? LIMIT 1");
                            $reg_q->bind_param("i", $svc_id); $reg_q->execute();
                            $reg_price = floatval($reg_q->get_result()->fetch_assoc()['price'] ?? 0); $reg_q->close();
                            $commission_amt = round($reg_price * $ph * floatval($cm_row['commission_percent']) / 100, 2);
                        } else {
                            $reg_q = $conn->prepare("SELECT price FROM services WHERE id=? LIMIT 1");
                            $reg_q->bind_param("i", $svc_id); $reg_q->execute();
                            $reg_price = floatval($reg_q->get_result()->fetch_assoc()['price'] ?? 0); $reg_q->close();
                            $bdisc_frac = (isset($sv_orig) && $sv_orig > 0) ? (($sv_bdisc ?? 0.0) / $sv_orig) : 0.0;
                            $comm_base  = get_commission_base_price((int)$svc_id, $appt['service_duration_id'] ?? null, $reg_price);
                            $commission_amt = round($comm_base * (1 - $bdisc_frac) * $ph * floatval($cm_row['commission_percent']) / 100, 2);
                        }
                    }
                }

                if ($svc_id && service_is_medical($conn, (int)$svc_id)) $commission_amt = 0.00; // doctor: paid by accounting
                // Write commission back to appointment_therapists
                $cu = $conn->prepare("UPDATE appointment_therapists SET commission=? WHERE id=?");
                $cu->bind_param("di", $commission_amt, $dt['id']); $cu->execute(); $cu->close();
            }

            // Move therapists to back of rotation queue
            $max_rot = $conn->query("
                SELECT IFNULL(MAX(rotation_order), 0) AS m
                FROM therapist_attendance WHERE duty_date = CURDATE()
            ")->fetch_assoc()['m'];

            foreach ($done_therapists as $idx => $dt) {
                $new_order = $max_rot + $idx + 1;
                $upd2 = $conn->prepare("UPDATE therapist_attendance SET rotation_order=? WHERE therapist_id=? AND duty_date=CURDATE()");
                $upd2->bind_param("ii", $new_order, $dt['therapist_id']); $upd2->execute(); $upd2->close();
            }

            add_notification($conn,$appt['user_id'],'appointment','Session Completed!',
                'Your '.$appt['service_name'].' session is done. Thank you for visiting! Please leave a feedback.',
                'appointments.php');
            // Send completion receipt email with full breakdown
            if (!empty($appt['order_item_id'])) {
                $_ord_id_stmt = $conn->prepare("SELECT order_id FROM order_items WHERE id=? LIMIT 1");
                $_ord_id_stmt->bind_param("i", $appt['order_item_id']); $_ord_id_stmt->execute();
                $_ord_id_row = $_ord_id_stmt->get_result()->fetch_assoc(); $_ord_id_stmt->close();
                if ($_ord_id_row) {
                    require_once __DIR__ . '/../send_receipt.php';
                    $_rcpt_oid = (int)$_ord_id_row['order_id'];
                    run_after_response(fn() => send_completion_receipt($conn, $appt_id, $_rcpt_oid));
                }
            }
            $message = "Appointment #$appt_id completed. Therapist(s) returned to rotation."; $message_type = "success";
            $_actor_cp = (is_cashier() && !empty($pr['full_name']))
                ? ['id' => null, 'name' => $pr['full_name'], 'role' => 'receptionist']
                : null;
            $cd_log = ($cd_type !== 'none') ? " | completion disc: {$cd_type}" . (($cd_type === 'voucher' || $cd_type === 'celebration') ? " {$cd_vvalue}" . ($cd_type === 'celebration' || $cd_vtype === 'percent' ? '%' : '₱') : '') : '';
            log_activity($conn, 'appointment_completed',
                "Completed appointment #{$appt_id} — {$appt['service_name']}{$cd_log}",
                'appointment', $appt_id, $_actor_cp);

        } elseif ($action === 'save_per_person_inline') {

            // Receptionist PIN check — skipped for AJAX auto-save
            $pr_spi = null;
            if (is_cashier() && empty($_POST['ajax'])) {
                $entered_pin = trim($_POST['pin'] ?? '');
                $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
                $ps->bind_param("s", $entered_pin); $ps->execute();
                $pr_spi = $ps->get_result()->fetch_assoc(); $ps->close();
                if (!$pr_spi) {
                    $message = "Incorrect PIN. Action cancelled."; $message_type = "danger";
                    goto end_action;
                }
            }

            $therapist_ids = array_map('intval', (array)($_POST['therapist_ids'] ?? []));
            $people_needed = max(1, (int)($appt['people_count'] ?? 1));
            $svc_id_ai     = (int)$appt['service_id'];

            if (count($therapist_ids) !== $people_needed) {
                $message = "Please select a therapist for every person."; $message_type = "danger";
                goto end_action;
            }

            $grouped = array_count_values($therapist_ids);
            $errors  = [];

            foreach ($grouped as $tid_key => $ph) {
                $tid = (int)$tid_key;
                if ($tid === 0) continue; // "Any Available" — skip qualification check
                $sp  = $conn->prepare("
                    SELECT (SELECT COUNT(*) FROM therapist_specialty_services WHERE therapist_id=? AND service_id=?)
                         + (SELECT COUNT(*) FROM therapist_specialties ts
                            JOIN services s ON s.category_id=ts.category_id
                            WHERE ts.therapist_id=? AND s.id=?) AS total
                ");
                $sp->bind_param("iiii", $tid, $svc_id_ai, $tid, $svc_id_ai); $sp->execute();
                $sp_count = (int)$sp->get_result()->fetch_assoc()['total']; $sp->close();
                if ($sp_count === 0) {
                    $tn = $conn->prepare("SELECT full_name FROM therapists WHERE id=?");
                    $tn->bind_param("i", $tid); $tn->execute();
                    $tn_name = htmlspecialchars($tn->get_result()->fetch_assoc()['full_name'] ?? 'Therapist'); $tn->close();
                    $errors[] = "{$tn_name} is not qualified for this service.";
                }
            }

            if (!empty($errors)) {
                $message = implode(' ', $errors); $message_type = "danger"; goto end_action;
            }

            $conn->begin_transaction();
            try {
                $del = $conn->prepare("DELETE FROM appointment_therapists WHERE appointment_id=?");
                $del->bind_param("i", $appt_id); $del->execute(); $del->close();

                $commission = 0.00; $notes = '';
                foreach ($grouped as $tid_key => $ph) {
                    $tid = (int)$tid_key;
                    if ($tid === 0) {
                        // "Any Available" — store NULL to satisfy the FK constraint
                        $ins = $conn->prepare("INSERT INTO appointment_therapists (appointment_id, therapist_id, notes, commission, people_handled) VALUES (?,NULL,?,?,?)");
                        $ins->bind_param("isdi", $appt_id, $notes, $commission, $ph);
                    } else {
                        $ins = $conn->prepare("INSERT INTO appointment_therapists (appointment_id, therapist_id, notes, commission, people_handled) VALUES (?,?,?,?,?)");
                        $ins->bind_param("iisdi", $appt_id, $tid, $notes, $commission, $ph);
                    }
                    $ins->execute(); $ins->close();
                }

                $conn->query("UPDATE appointments SET status='assigned' WHERE id={$appt_id} AND status='pending'");

                $conn->commit();

                // Notify customer + send approval email + approve linked order
                add_notification($conn, $appt['user_id'], 'appointment',
                    'Therapist Assigned — Appointment Confirmed!',
                    'Your ' . $appt['service_name'] . ' appointment on ' .
                    date('F j, Y g:i A', strtotime($appt['appointment_date'])) .
                    ' has been confirmed.',
                    'appointments.php');

                run_after_response(fn() => send_approval_email($conn, $appt_id));

                if (!empty($appt['order_item_id'])) {
                    $po = $conn->prepare("SELECT o.id FROM orders o
                        JOIN order_items oi ON oi.order_id=o.id
                        WHERE oi.id=? LIMIT 1");
                    $po->bind_param("i", $appt['order_item_id']);
                    $po->execute();
                    $po_r = $po->get_result()->fetch_assoc(); $po->close();
                    if (!empty($po_r['id'])) {
                        $conn->query("UPDATE orders SET approval_status='approved'
                            WHERE id={$po_r['id']} AND approval_status='pending'");
                    }
                }

                $message = "Therapists assigned successfully."; $message_type = "success";
                $_actor_spi = (is_cashier() && !empty($pr_spi['full_name']))
                    ? ['id' => null, 'name' => $pr_spi['full_name'], 'role' => 'receptionist']
                    : null;
                log_activity($conn, 'therapist_assigned',
                    "Assigned therapist(s) to appointment #{$appt_id} — {$appt['service_name']}",
                    'appointment', $appt_id, $_actor_spi);
            } catch (Throwable $e) {
                $conn->rollback();
                $message = "Failed to save assignments. Please try again."; $message_type = "danger";
            }

        } elseif ($action === 'revert_complete') {
            if (!is_full_access()) {
                $message = 'Only owner/IT can revert a completed appointment.';
                $message_type = 'danger';
                goto end_action;
            }
            if ($appt['status'] !== 'completed') {
                $message = 'Appointment is not in Completed status.';
                $message_type = 'danger';
                goto end_action;
            }
            $rv_date = date('Y-m-d', strtotime($appt['appointment_date']));
            $rv_lock_chk = $conn->prepare("SELECT is_locked FROM daily_reports WHERE report_date = ? AND is_locked = 1 LIMIT 1");
            $rv_lock_chk->bind_param("s", $rv_date); $rv_lock_chk->execute();
            $rv_locked = $rv_lock_chk->get_result()->fetch_assoc(); $rv_lock_chk->close();
            if ($rv_locked) {
                $message = 'Cannot revert — the daily report for ' . date('M d, Y', strtotime($rv_date)) . ' is already locked/submitted.';
                $message_type = 'danger';
                goto end_action;
            }
            $conn->begin_transaction();
            try {
                $rv_upd = $conn->prepare("UPDATE appointments SET status='assigned', completed_by=NULL, completed_by_name=NULL WHERE id=?");
                $rv_upd->bind_param("i", $appt_id); $rv_upd->execute(); $rv_upd->close();
                $rv_comm = $conn->prepare("UPDATE appointment_therapists SET commission=0 WHERE appointment_id=?");
                $rv_comm->bind_param("i", $appt_id); $rv_comm->execute(); $rv_comm->close();
                $rv_ss = $conn->prepare("DELETE FROM daily_report_spreadsheet_rows WHERE source_appointment_id=?");
                $rv_ss->bind_param("i", $appt_id); $rv_ss->execute(); $rv_ss->close();
                $rv_ord = $conn->prepare("UPDATE orders o
                    JOIN order_items oi ON oi.order_id = o.id
                    JOIN appointments a ON a.order_item_id = oi.id
                    SET o.approval_status = 'approved'
                    WHERE a.id = ? AND o.approval_status = 'completed'");
                $rv_ord->bind_param("i", $appt_id); $rv_ord->execute(); $rv_ord->close();
                $conn->commit();
                $svc_name = htmlspecialchars($appt['service_name']);
                $message = "Completion reverted for <strong>{$svc_name}</strong> (#{$appt_id}). Appointment is back to Assigned. Commission reset to ₱0.";
                $message_type = 'success';
                log_activity($conn, 'revert_complete', "Reverted completion of appointment #{$appt_id} — {$appt['service_name']}", 'appointment', $appt_id, null);
            } catch (Exception $e) {
                $conn->rollback();
                $message = 'Failed to revert: ' . htmlspecialchars($e->getMessage());
                $message_type = 'danger';
            }

        } elseif ($action === 'assign_person_slot') {
            ob_start();
            try {
                $person_slot  = intval($_POST['person_slot'] ?? 0);
                $slot_tid_raw = $_POST['therapist_id'] ?? '';
                $slot_tid     = ($slot_tid_raw === '__any__') ? null : intval($slot_tid_raw);
                $slot_svc_id  = (int)$appt['service_id'];

                $slot_err = '';
                if ($person_slot <= 0 || ($slot_tid !== null && $slot_tid <= 0)) {
                    $slot_err = 'Invalid slot or therapist.';
                } elseif ($slot_tid === null) {
                    // "Any Available" — walang specific na tao, i-skip ang qualification check.
                } else {
                    // Qualification check — package-aware (tests every real
                    // component for a Package service; see
                    // get_booking_qualified_therapist_ids()).
                    $slot_qualified_ids = get_booking_qualified_therapist_ids($conn, $slot_svc_id);
                    // override = "pick anyway" for a therapist not trained for it
                    if (empty($_POST['override']) && !in_array($slot_tid, $slot_qualified_ids, true)) $slot_err = 'Therapist is not qualified for this service.';
                    if (!$slot_err) {
                        $slot_duration = (int)($appt['duration_minutes'] ?: $appt['service_session_time'] ?: 60);
                        $slot_conflict = check_therapist_time_conflict($conn, $slot_tid, $appt['appointment_date'], $slot_duration, (string)$appt['service_type'], $appt_id);
                        if ($slot_conflict) $slot_err = $slot_conflict;
                    }
                }

                if ($slot_err) {
                    $stray = ob_get_clean();
                    header('Content-Type: application/json');
                    $resp = ['success' => false, 'message' => $slot_err];
                    if (!empty($stray)) $resp['debug_stray_output'] = $stray;
                    echo json_encode($resp);
                    exit();
                }

                // Upsert: delete old row for this slot, insert fresh
                $sd = $conn->prepare("DELETE FROM appointment_therapists WHERE appointment_id=? AND person_slot=?");
                $sd->bind_param("ii", $appt_id, $person_slot); $sd->execute(); $sd->close();

                $slot_notes = ''; $slot_comm = 0.00; $slot_ph = 1;
                if ($slot_tid === null) {
                    $si = $conn->prepare("INSERT INTO appointment_therapists (appointment_id, therapist_id, person_slot, notes, commission, people_handled) VALUES (?,NULL,?,?,?,?)");
                    $si->bind_param("iisdi", $appt_id, $person_slot, $slot_notes, $slot_comm, $slot_ph);
                } else {
                    $si = $conn->prepare("INSERT INTO appointment_therapists (appointment_id, therapist_id, person_slot, notes, commission, people_handled) VALUES (?,?,?,?,?,?)");
                    $si->bind_param("iiisdi", $appt_id, $slot_tid, $person_slot, $slot_notes, $slot_comm, $slot_ph);
                }
                $si->execute(); $si->close();

                $stray = ob_get_clean();
                header('Content-Type: application/json');
                $resp = ['success' => true];
                if (!empty($stray)) $resp['debug_stray_output'] = $stray;
                echo json_encode($resp);
                exit();

            } catch (Throwable $e) {
                ob_end_clean();
                header('Content-Type: application/json');
                echo json_encode([
                    'success'    => false,
                    'message'    => 'Server error: ' . $e->getMessage(),
                    'debug_file' => $e->getFile(),
                    'debug_line' => $e->getLine(),
                ]);
                exit();
            }

        } elseif ($action === 'remove_person_slot') {
            $rm_slot = intval($_POST['person_slot'] ?? 0);
            if ($rm_slot > 0) {
                $rmd = $conn->prepare("DELETE FROM appointment_therapists WHERE appointment_id=? AND person_slot=?");
                $rmd->bind_param("ii", $appt_id, $rm_slot); $rmd->execute(); $rmd->close();
            }
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
            exit();

        } elseif ($action === 'assign_package_component_therapist') {
            ensure_appointment_package_therapists_table($conn);
            $pct_component  = intval($_POST['component_service_id'] ?? 0);
            $pct_slot       = max(1, intval($_POST['person_slot'] ?? 1));
            $pct_tid_raw    = $_POST['therapist_id'] ?? '';
            $pct_reset      = ($pct_tid_raw === '__reset__');
            $pct_tid        = $pct_reset ? null : intval($pct_tid_raw);
            $pct_svc_id     = (int)$appt['service_id'];

            $pct_components = get_package_components($conn, $pct_svc_id);
            $pct_valid_ids  = array_map(fn($c) => (int)$c['component_service_id'], $pct_components);

            header('Content-Type: application/json');
            if ($pct_component <= 0 || !in_array($pct_component, $pct_valid_ids, true)) {
                echo json_encode(['success' => false, 'message' => 'This service is not part of this package.']); exit();
            }
            if (!$pct_reset) {
                if ($pct_tid <= 0) {
                    echo json_encode(['success' => false, 'message' => 'Please select a therapist.']); exit();
                }
                if (empty($_POST['override'])) {
                    $pct_qualified = get_booking_qualified_therapist_ids($conn, $pct_component);
                    if (!in_array($pct_tid, $pct_qualified, true)) {
                        echo json_encode(['success' => false, 'message' => 'Therapist is not qualified for this service.']); exit();
                    }
                }
                $pct_comp_row = current(array_filter($pct_components, fn($c) => (int)$c['component_service_id'] === $pct_component)) ?: null;
                $pct_duration = (int)($pct_comp_row['session_time'] ?? 60) ?: 60;
                $pct_conflict = check_therapist_time_conflict($conn, $pct_tid, $appt['appointment_date'], $pct_duration, (string)$appt['service_type'], $appt_id);
                if ($pct_conflict) {
                    echo json_encode(['success' => false, 'message' => $pct_conflict]); exit();
                }
            }

            // Capture who held this component before we touch it, so a reset
            // can clean up a therapist row this action added and nothing else needs.
            $pct_prev_q = $conn->prepare("SELECT therapist_id FROM appointment_package_therapists WHERE appointment_id=? AND component_service_id=? AND person_slot=?");
            $pct_prev_q->bind_param("iii", $appt_id, $pct_component, $pct_slot); $pct_prev_q->execute();
            $pct_prev_tid = (int)($pct_prev_q->get_result()->fetch_assoc()['therapist_id'] ?? 0); $pct_prev_q->close();

            $pd = $conn->prepare("DELETE FROM appointment_package_therapists WHERE appointment_id=? AND component_service_id=? AND person_slot=?");
            $pd->bind_param("iii", $appt_id, $pct_component, $pct_slot); $pd->execute(); $pd->close();

            if (!$pct_reset) {
                $pi = $conn->prepare("INSERT INTO appointment_package_therapists (appointment_id, component_service_id, therapist_id, person_slot) VALUES (?,?,?,?)");
                $pi->bind_param("iiii", $appt_id, $pct_component, $pct_tid, $pct_slot);
                $pi->execute(); $pi->close();

                // The override therapist needs their own appointment_therapists
                // row to actually get paid for this component -- the unique key
                // there is (appointment_id, therapist_id), so a second real
                // person on the same appointment is already supported, just
                // never wired up to a live action before this one. Add it only
                // if they don't already have a row (e.g. they're already the
                // main therapist for another slot, or hold another component).
                $pt_exists_q = $conn->prepare("SELECT id FROM appointment_therapists WHERE appointment_id=? AND therapist_id=?");
                $pt_exists_q->bind_param("ii", $appt_id, $pct_tid); $pt_exists_q->execute();
                if (!$pt_exists_q->get_result()->fetch_assoc()) {
                    $pt_ins = $conn->prepare("INSERT INTO appointment_therapists (appointment_id, therapist_id, person_slot, notes, commission, people_handled) VALUES (?,?,?,?,0,1)");
                    $pt_note = 'pkg_override';
                    $pt_ins->bind_param("iiis", $appt_id, $pct_tid, $pct_slot, $pt_note); $pt_ins->execute(); $pt_ins->close();
                }
                $pt_exists_q->close();
            } elseif ($pct_prev_tid > 0) {
                // Reset: if that therapist no longer holds any component here
                // and their row was only added for this, drop the row -- it
                // would otherwise sit at ₱0 commission forever.
                $pt_still_q = $conn->prepare("SELECT id FROM appointment_package_therapists WHERE appointment_id=? AND therapist_id=?");
                $pt_still_q->bind_param("ii", $appt_id, $pct_prev_tid); $pt_still_q->execute();
                $pt_still_has = (bool)$pt_still_q->get_result()->fetch_assoc(); $pt_still_q->close();
                if (!$pt_still_has) {
                    $pt_rm = $conn->prepare("DELETE FROM appointment_therapists WHERE appointment_id=? AND therapist_id=? AND notes='pkg_override'");
                    $pt_rm->bind_param("ii", $appt_id, $pct_prev_tid); $pt_rm->execute(); $pt_rm->close();
                }
            }

            // Recompute commission for every therapist now on this
            // appointment -- each row only gets its own share (see
            // compute_package_commission()), so nothing is double-counted or
            // left unpaid whichever rows changed above. Per person_slot, the
            // "default" therapist is whoever's row isn't a package-component
            // override -- an unoverridden component is credited to them.
            $all_t = $conn->prepare("SELECT id, therapist_id, IFNULL(person_slot,1) AS person_slot, notes FROM appointment_therapists WHERE appointment_id=? AND therapist_id IS NOT NULL");
            $all_t->bind_param("i", $appt_id); $all_t->execute();
            $all_rows = $all_t->get_result()->fetch_all(MYSQLI_ASSOC); $all_t->close();
            $pct_slot_default = [];
            foreach ($all_rows as $at_row) {
                $slot = (int)$at_row['person_slot'];
                if (($at_row['notes'] ?? '') !== 'pkg_override') {
                    $pct_slot_default[$slot] = (int)$at_row['therapist_id'];
                } elseif (!isset($pct_slot_default[$slot])) {
                    $pct_slot_default[$slot] = (int)$at_row['therapist_id'];
                }
            }
            foreach ($all_rows as $at_row) {
                $at_slot = (int)$at_row['person_slot'];
                $at_default = $pct_slot_default[$at_slot] ?? (int)$at_row['therapist_id'];
                $at_comm = compute_package_commission($conn, $pct_svc_id, $at_default, $appt_id, $at_slot, (int)$at_row['therapist_id'])['total'];
                $cu = $conn->prepare("UPDATE appointment_therapists SET commission=? WHERE id=?");
                $cu->bind_param("di", $at_comm, $at_row['id']); $cu->execute(); $cu->close();
            }

            echo json_encode(['success' => true]);
            exit();

        } elseif ($action === 'assign_extra_therapist') {
            $aes_id      = intval($_POST['aes_id'] ?? 0);
            $new_tid_raw = $_POST['therapist_id'] ?? '';
            $new_tid     = ($new_tid_raw === '__any__') ? null : intval($new_tid_raw);
            if ($aes_id <= 0) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Invalid extra service.']);
                exit();
            } elseif ($new_tid !== null && $new_tid < 0) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Please select a therapist.']);
                exit();
            } else {
                if ($new_tid !== null) {
                    $aes_svc_q = $conn->prepare("SELECT s.session_time FROM appointment_extra_services aes JOIN services s ON s.id = aes.service_id WHERE aes.id = ? AND aes.appointment_id = ?");
                    $aes_svc_q->bind_param("ii", $aes_id, $appt_id); $aes_svc_q->execute();
                    $aes_duration = (int)($aes_svc_q->get_result()->fetch_assoc()['session_time'] ?? 60) ?: 60;
                    $aes_svc_q->close();
                    $aes_conflict = check_therapist_time_conflict($conn, $new_tid, $appt['appointment_date'], $aes_duration, (string)$appt['service_type'], $appt_id);
                    if ($aes_conflict) {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'message' => $aes_conflict]);
                        exit();
                    }
                }
                if ($new_tid === null) {
                    $aes_upd = $conn->prepare("UPDATE appointment_extra_services SET therapist_id=NULL, therapist_selected=1 WHERE id=? AND appointment_id=?");
                    $aes_upd->bind_param("ii", $aes_id, $appt_id);
                } else {
                    $aes_upd = $conn->prepare("UPDATE appointment_extra_services SET therapist_id=?, therapist_selected=1 WHERE id=? AND appointment_id=?");
                    $aes_upd->bind_param("iii", $new_tid, $aes_id, $appt_id);
                }
                $aes_upd->execute(); $aes_upd->close();
                header('Content-Type: application/json');
                echo json_encode(['success' => true]);
                exit();
            }

        } elseif ($action === 'set_doctor_price') {
            // Doctor/nurse-administered services (BOTOX, Fillers, HIFU, etc. --
            // flagged is_medical) have no fixed catalog price; the real amount
            // is only known once the doctor has actually assessed/treated the
            // patient. This sets that real total directly on the order, so the
            // existing Complete/discount/payment logic downstream just reads it
            // from orders.total_amount exactly as if it had been the original
            // booked price -- no changes needed there.
            header('Content-Type: application/json');
            if (!service_is_medical($conn, (int)$appt['service_id'])) {
                echo json_encode(['success' => false, 'message' => 'This service has a fixed price -- nothing to set.']); exit();
            }
            if (in_array($appt['status'], ['completed', 'cancelled', 'declined'], true)) {
                echo json_encode(['success' => false, 'message' => 'This appointment is already closed.']); exit();
            }
            $dp_price = $_POST['doctor_price'] ?? '';
            if (!is_numeric($dp_price) || floatval($dp_price) < 0) {
                echo json_encode(['success' => false, 'message' => 'Enter a valid amount.']); exit();
            }
            $dp_total  = round(floatval($dp_price), 2);
            $dp_people = max(1, (int)($appt['people_count'] ?? 1));
            $dp_per_person = round($dp_total / $dp_people, 2);

            if (empty($appt['order_item_id'])) {
                echo json_encode(['success' => false, 'message' => 'No linked order for this appointment.']); exit();
            }
            $dp_oi = $conn->prepare("SELECT o.id AS order_id, o.payment_status FROM order_items oi JOIN orders o ON o.id = oi.order_id WHERE oi.id = ? LIMIT 1");
            $dp_oi->bind_param("i", $appt['order_item_id']); $dp_oi->execute();
            $dp_order = $dp_oi->get_result()->fetch_assoc(); $dp_oi->close();
            if (!$dp_order) {
                echo json_encode(['success' => false, 'message' => 'No linked order found.']); exit();
            }
            if ($dp_order['payment_status'] === 'paid') {
                echo json_encode(['success' => false, 'message' => 'Already paid -- the price can no longer be changed here.']); exit();
            }

            $conn->begin_transaction();
            try {
                $u1 = $conn->prepare("UPDATE appointments SET charged_price = ? WHERE id = ?");
                $u1->bind_param("di", $dp_total, $appt_id); $u1->execute(); $u1->close();

                $u2 = $conn->prepare("UPDATE order_items SET price = ?, subtotal = ? WHERE id = ?");
                $u2->bind_param("ddi", $dp_per_person, $dp_total, $appt['order_item_id']); $u2->execute(); $u2->close();

                $u3 = $conn->prepare("UPDATE orders SET total_amount = ? WHERE id = ?");
                $u3->bind_param("di", $dp_total, $dp_order['order_id']); $u3->execute(); $u3->close();

                $conn->commit();
            } catch (\Throwable $e) {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Could not save -- please try again.']); exit();
            }

            log_activity($conn, 'doctor_price_set', "Set doctor's price for appointment #{$appt_id} ({$appt['service_name']}): ₱" . number_format($dp_total, 2), 'appointment', $appt_id);
            echo json_encode(['success' => true]);
            exit();

        } elseif ($action === 'remove_extra_service') {
            $rm_extra_id = intval($_POST['extra_id'] ?? 0);
            if ($rm_extra_id > 0) {
                $del = $conn->prepare("DELETE FROM appointment_extra_services WHERE id=? AND appointment_id=?");
                $del->bind_param("ii", $rm_extra_id, $appt_id); $del->execute(); $del->close();
                header('Content-Type: application/json');
                echo json_encode(['success' => true]);
                exit();
            }
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Invalid request.']);
            exit();

        } elseif ($action === 'complete_extra_session') {
            // Marks one still-pending session of a multi-session extra (e.g.
            // session 2 of a 2-session package added as an extra) as actually
            // rendered -- purely a "this happened" record, independent of
            // payment_status, which was already settled for the whole package
            // back when the appointment itself was paid. Can be done whenever
            // the customer actually comes back for it, even long after this
            // appointment's own status is 'completed' -- see render_card's
            // Extra Services block, shown for every non-cancelled status.
            $ces_extra_id = intval($_POST['extra_id'] ?? 0);
            $ces_row_q = $conn->prepare("SELECT id, session_status FROM appointment_extra_services WHERE id=? AND appointment_id=?");
            $ces_row_q->bind_param("ii", $ces_extra_id, $appt_id); $ces_row_q->execute();
            $ces_row = $ces_row_q->get_result()->fetch_assoc(); $ces_row_q->close();
            header('Content-Type: application/json');
            if (!$ces_row) {
                echo json_encode(['success' => false, 'message' => 'Extra service not found.']); exit();
            }
            if ($ces_row['session_status'] === 'completed') {
                echo json_encode(['success' => false, 'message' => 'That session is already marked complete.']); exit();
            }
            $ces_by   = (int)$_SESSION['user_id'];
            $ces_name = $_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Admin');
            $ces_upd  = $conn->prepare("UPDATE appointment_extra_services
                                         SET session_status='completed', session_completed_by=?, session_completed_by_name=?, session_completed_at=NOW()
                                         WHERE id=? AND appointment_id=? AND session_status='pending'");
            $ces_upd->bind_param("isii", $ces_by, $ces_name, $ces_extra_id, $appt_id);
            $ces_upd->execute();
            $ces_ok = $ces_upd->affected_rows > 0;
            $ces_upd->close();
            echo json_encode(['success' => $ces_ok, 'message' => $ces_ok ? '' : 'Could not update — it may already be complete.']);
            exit();

        } elseif ($action === 'approve_pending') {
            if ($appt['status'] !== 'pending') {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Appointment is not pending.']);
                exit();
            }

            $people_needed = (int)($appt['people_count'] ?? 1);

            // All required person slots must have an explicit row (NULL = Any Available is fine).
            $chk_slots = $conn->prepare("SELECT COUNT(DISTINCT person_slot) AS c FROM appointment_therapists WHERE appointment_id=?");
            $chk_slots->bind_param("i", $appt_id); $chk_slots->execute();
            $filled_slots = (int)$chk_slots->get_result()->fetch_assoc()['c']; $chk_slots->close();

            if ($filled_slots < $people_needed && !service_is_medical($conn, (int)$appt['service_id'])) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => "Please select a therapist (or Any Available) for all {$people_needed} person slot(s) before approving."]);
                exit();
            }

            // All extra services must have been explicitly set (therapist_selected=1).
            service_is_medical($conn, 0); // makes sure services.is_medical exists
            $chk_extras = $conn->prepare("SELECT COUNT(*) AS total, SUM(aes.therapist_selected) AS selected FROM appointment_extra_services aes JOIN services s ON s.id = aes.service_id WHERE aes.appointment_id=? AND s.is_medical = 0 AND aes.is_upgrade_topup = 0");
            $chk_extras->bind_param("i", $appt_id); $chk_extras->execute();
            $extras_row = $chk_extras->get_result()->fetch_assoc(); $chk_extras->close();
            $extras_total    = (int)($extras_row['total'] ?? 0);
            $extras_selected = (int)($extras_row['selected'] ?? 0);

            if ($extras_total > 0 && $extras_selected < $extras_total) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => "Please select a therapist (or Any Available) for all extra services before approving."]);
                exit();
            }

            // ── Slotting and Rotation — resource assignment gate ────────────────
            // Skip entirely if a resource is already set. Otherwise: walk-in-sourced
            // appointments require the admin's picker choice (validated client-side
            // and re-checked here); online-sourced ones are auto-assigned silently
            // from the first available resource of the suggested type.
            $ap_warning = null;
            if (empty($appt['resource_id'])) {
                $ap_duration = (int)($appt['duration_minutes'] ?: $appt['service_session_time'] ?: 60);
                $ap_is_walkin = ((int)$appt['user_id'] === get_walkin_customer_id());

                if ($ap_is_walkin) {
                    $ap_posted_resource_id = intval($_POST['resource_id'] ?? 0);
                    if ($ap_posted_resource_id <= 0 || !is_resource_available($ap_posted_resource_id, $appt['appointment_date'], $ap_duration, $appt_id)) {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'message' => 'Please assign a Room / Chair / Head Spa before approving this walk-in appointment.']);
                        exit();
                    }
                    $ap_res_upd = $conn->prepare("UPDATE appointments SET resource_id = ? WHERE id = ?");
                    $ap_res_upd->bind_param("ii", $ap_posted_resource_id, $appt_id);
                    $ap_res_upd->execute(); $ap_res_upd->close();
                } else {
                    $ap_suggested_type = suggest_resource_type_for_service((int)$appt['service_id']);
                    $ap_candidates = get_available_resources($ap_suggested_type, $appt['appointment_date'], $ap_duration);
                    if (!empty($ap_candidates)) {
                        $ap_auto_resource_id = (int)$ap_candidates[0]['id'];
                        $ap_res_upd = $conn->prepare("UPDATE appointments SET resource_id = ? WHERE id = ?");
                        $ap_res_upd->bind_param("ii", $ap_auto_resource_id, $appt_id);
                        $ap_res_upd->execute(); $ap_res_upd->close();
                    } else {
                        $ap_warning = "Approved, but no {$ap_suggested_type} was available to auto-assign — please assign a resource manually.";
                    }
                }
            }

            // Promote pending → assigned.
            $ap_upd = $conn->prepare("UPDATE appointments SET status='assigned' WHERE id=? AND status='pending'");
            $ap_upd->bind_param("i", $appt_id); $ap_upd->execute();
            $ap_affected = $ap_upd->affected_rows; $ap_upd->close();

            if ($ap_affected > 0) {
                add_notification($conn, $appt['user_id'], 'appointment',
                    'Therapist Assigned — Appointment Confirmed!',
                    'Your ' . $appt['service_name'] . ' appointment on ' .
                    date('F j, Y g:i A', strtotime($appt['appointment_date'])) .
                    ' has been confirmed.',
                    'appointments.php');
                run_after_response(fn() => send_approval_email($conn, $appt_id));
                if (!empty($appt['order_item_id'])) {
                    $po2 = $conn->prepare("SELECT o.id FROM orders o JOIN order_items oi ON oi.order_id=o.id WHERE oi.id=? LIMIT 1");
                    $po2->bind_param("i", $appt['order_item_id']); $po2->execute();
                    $po2_r = $po2->get_result()->fetch_assoc(); $po2->close();
                    if (!empty($po2_r['id'])) {
                        $po2_upd = $conn->prepare("UPDATE orders SET approval_status='approved' WHERE id=? AND approval_status='pending'");
                        $po2_upd->bind_param("i", $po2_r['id']); $po2_upd->execute(); $po2_upd->close();
                    }
                }
            }

            header('Content-Type: application/json');
            $ap_response = ['success' => true];
            if ($ap_warning) $ap_response['warning'] = $ap_warning;
            echo json_encode($ap_response);
            exit();

        } else {
            $message = "Action not allowed for current status."; $message_type = "danger";
        }
    }
    end_action:;
}

// ── INFLUENCER / PR RATE (desk view) ─────────────────────────────────────────
// Turns an unpaid booking into an Influencer / PR booking (₱0, therapist paid
// the influencer flat rate at completion, counted under Marketing Expense in
// the Daily Report — all keyed off appointments.rate_type), or back to the
// regular price. The order's totals follow, so check-in / Mark Complete and
// the Daily Report see the same ₱0 (or restored) amount.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'set_rate_type') {
    verify_csrf_token();
    $rt_ok = true;
    if (is_cashier()) {
        $entered_pin = trim($_POST['pin'] ?? '');
        $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
        $ps->bind_param("s", $entered_pin); $ps->execute();
        $rt_ok = (bool)$ps->get_result()->fetch_assoc(); $ps->close();
        if (!$rt_ok) { $message = "Incorrect PIN. Rate not changed."; $message_type = "danger"; }
    }
    $rt_appt_id = intval($_POST['appt_id'] ?? 0);
    $rt_new     = ($_POST['rate_type'] ?? '') === 'influencer' ? 'influencer' : 'regular';
    if ($rt_ok) {
        $rq = $conn->prepare("
            SELECT a.id, a.status, a.rate_type, a.charged_price, a.people_count, a.advance_payment,
                   a.service_id, a.service_duration_id, a.order_item_id, s.price AS service_price,
                   o.id AS order_id, o.payment_status, o.total_amount, o.final_amount
            FROM appointments a
            JOIN services s ON s.id = a.service_id
            LEFT JOIN order_items oi ON oi.id = a.order_item_id
            LEFT JOIN orders o ON o.id = oi.order_id
            WHERE a.id = ?");
        $rq->bind_param("i", $rt_appt_id); $rq->execute();
        $rt = $rq->get_result()->fetch_assoc(); $rq->close();
        $rt_pkg = false;
        if ($rt && !empty($rt['service_duration_id'])) {
            $pk = $conn->prepare("SELECT session_count FROM service_durations WHERE id = ?");
            $pk->bind_param("i", $rt['service_duration_id']); $pk->execute();
            $rt_pkg = (int)($pk->get_result()->fetch_assoc()['session_count'] ?? 1) > 1; $pk->close();
        }

        if (!$rt || !in_array($rt['status'], ['pending', 'assigned', 'approved'], true)) {
            $message = "This booking can't be changed anymore."; $message_type = "danger";
        } elseif (empty($rt['order_id'])) {
            $message = "This booking has no order to update."; $message_type = "danger";
        } elseif ($rt['payment_status'] === 'paid' && $rt['rate_type'] !== 'influencer') {
            $message = "Already paid. Refund it first before making it an Influencer booking."; $message_type = "danger";
        } elseif ((float)$rt['advance_payment'] > 0) {
            $message = "This booking has a down payment, so it can't be made free."; $message_type = "danger";
        } elseif ($rt_pkg) {
            $message = "Multi-session packages can't be switched to Influencer here."; $message_type = "danger";
        } elseif ($rt['rate_type'] === $rt_new) {
            $message = $rt_new === 'influencer' ? "It's already an Influencer booking." : "It's already at the regular price."; $message_type = "danger";
        } else {
            if ($rt_new === 'influencer') {
                $rt_price = 0.0;
            } else {
                $rt_price = (float)$rt['service_price'];
                if (!empty($rt['service_duration_id'])) {
                    $dq = $conn->prepare("SELECT * FROM service_durations WHERE id = ?");
                    $dq->bind_param("i", $rt['service_duration_id']); $dq->execute();
                    $drow = $dq->get_result()->fetch_assoc(); $dq->close();
                    if ($drow) $rt_price = (float)get_active_duration_price($drow)['price'];
                }
                $rt_price = round($rt_price * max(1, (int)$rt['people_count']), 2);
            }
            $rt_delta  = $rt_price - (float)$rt['charged_price'];
            $rt_total  = max(0.0, round((float)$rt['total_amount'] + $rt_delta, 2));
            // ₱0 order = nothing to collect: mark it settled. Back to regular = owed again.
            $rt_status = $rt_total <= 0 ? 'paid' : 'unpaid';
            $rt_method = $rt_total <= 0 ? 'cash' : 'onsite';

            $conn->begin_transaction();
            try {
                $u1 = $conn->prepare("UPDATE appointments SET rate_type = ?, charged_price = ? WHERE id = ?");
                $u1->bind_param("sdi", $rt_new, $rt_price, $rt_appt_id); $u1->execute(); $u1->close();
                $u2 = $conn->prepare("UPDATE order_items SET price = ?, subtotal = ? WHERE id = ?");
                $rt_unit = $rt_price; // one item per booking (quantity 1)
                $u2->bind_param("ddi", $rt_unit, $rt_price, $rt['order_item_id']); $u2->execute(); $u2->close();
                $u3 = $conn->prepare("UPDATE orders SET total_amount = ?, final_amount = ?, discount_type = 'none', discount_amount = 0, payment_status = ?, payment_method = ? WHERE id = ?");
                $u3->bind_param("ddssi", $rt_total, $rt_total, $rt_status, $rt_method, $rt['order_id']); $u3->execute(); $u3->close();
                $conn->commit();
                $message = $rt_new === 'influencer' ? "Changed to Influencer / PR (₱0). The therapist gets the influencer rate when it's completed." : "Changed back to the regular price (₱" . number_format($rt_price, 2) . ").";
                $message_type = 'success';
                log_activity($conn, 'rate_type_changed', "Appointment #{$rt_appt_id} rate changed to {$rt_new}", 'appointment', $rt_appt_id, null);
            } catch (Throwable $e) {
                $conn->rollback();
                $message = "Could not change the rate. Please try again."; $message_type = "danger";
            }
        }
    }
}

// ── UPGRADE SERVICE ──────────────────────────────────────────────────────────
// The customer switches the booking's main service to another (e.g. Nail Care
// → Gel Pedicure). The booking takes the new service, its duration and price
// everywhere (appointment, order item, order), so reports, commission and
// the bill all show only the new service. The original name is kept as a
// note (appointments.upgraded_from). If the order was already paid, the
// price difference is added as an unpaid 'upgrade difference' line
// (appointment_extra_services.is_upgrade_topup) for the payment steps to
// collect; reports leave that line out since the main price already has it.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upgrade_service') {
    verify_csrf_token();
    $up_ok = true;
    if (is_cashier()) {
        $entered_pin = trim($_POST['pin'] ?? '');
        $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
        $ps->bind_param("s", $entered_pin); $ps->execute();
        $up_ok = (bool)$ps->get_result()->fetch_assoc(); $ps->close();
        if (!$up_ok) { $message = "Incorrect PIN. Service not changed."; $message_type = "danger"; }
    }
    $up_appt_id = intval($_POST['appt_id'] ?? 0);
    $up_svc_id  = intval($_POST['new_service_id'] ?? 0);
    $up_dur_id  = intval($_POST['new_duration_id'] ?? 0);
    if ($up_ok) {
        $uq = $conn->prepare("
            SELECT a.id, a.status, a.rate_type, a.partner_id, a.charged_price, a.people_count, a.advance_payment,
                   a.service_id, a.service_duration_id, a.order_item_id, a.upgraded_from, s.name AS service_name,
                   o.id AS order_id, o.payment_status, o.total_amount, o.discount_amount
            FROM appointments a
            JOIN services s ON s.id = a.service_id
            LEFT JOIN order_items oi ON oi.id = a.order_item_id
            LEFT JOIN orders o ON o.id = oi.order_id
            WHERE a.id = ?");
        $uq->bind_param("i", $up_appt_id); $uq->execute();
        $up = $uq->get_result()->fetch_assoc(); $uq->close();

        $up_cur_sessions = 1;
        if ($up && !empty($up['service_duration_id'])) {
            $pk = $conn->prepare("SELECT session_count FROM service_durations WHERE id = ?");
            $pk->bind_param("i", $up['service_duration_id']); $pk->execute();
            $up_cur_sessions = (int)($pk->get_result()->fetch_assoc()['session_count'] ?? 1); $pk->close();
        }
        $sv = $conn->prepare("SELECT id, name, price, session_time, home_service_price FROM services WHERE id = ? AND deleted_at IS NULL");
        $sv->bind_param("i", $up_svc_id); $sv->execute();
        $up_svc = $sv->get_result()->fetch_assoc(); $sv->close();
        $up_dur = null;
        if ($up_svc) {
            if ($up_dur_id > 0) {
                $dq = $conn->prepare("SELECT * FROM service_durations WHERE id = ? AND service_id = ?");
                $dq->bind_param("ii", $up_dur_id, $up_svc_id); $dq->execute();
                $up_dur = $dq->get_result()->fetch_assoc(); $dq->close();
            }
            if (!$up_dur) {
                $dq = $conn->prepare("SELECT * FROM service_durations WHERE service_id = ? AND IFNULL(session_count,1) = 1 ORDER BY duration_minutes LIMIT 1");
                $dq->bind_param("i", $up_svc_id); $dq->execute();
                $up_dur = $dq->get_result()->fetch_assoc(); $dq->close();
            }
        }

        if (!$up || !in_array($up['status'], ['pending', 'assigned', 'approved'], true)) {
            $message = "This booking can't be changed anymore."; $message_type = "danger";
        } elseif (empty($up['order_id'])) {
            $message = "This booking has no order to update."; $message_type = "danger";
        } elseif (!$up_svc) {
            $message = "Choose the service to upgrade to."; $message_type = "danger";
        } elseif ($up_svc_id === (int)$up['service_id'] && (int)($up_dur['id'] ?? 0) === (int)$up['service_duration_id']) {
            $message = "That's already the booked service."; $message_type = "danger";
        } elseif ($up_cur_sessions > 1 || ($up_dur && (int)($up_dur['session_count'] ?? 1) > 1)) {
            $message = "Multi-session packages can't be upgraded here."; $message_type = "danger";
        } else {
            $people = max(1, (int)$up['people_count']);
            $unit = $up_dur ? (float)get_active_duration_price($up_dur)['price'] : (float)$up_svc['price'];
            switch ($up['rate_type'] ?? 'regular') {
                case 'influencer': $unit = 0.0; break;
                case 'home':       $unit = (float)($up_svc['home_service_price'] ?? 0) ?: $unit; break;
                case 'hotel':
                    if ((int)$up['partner_id'] > 0) {
                        $pr = $conn->prepare("SELECT price FROM partner_rates WHERE partner_id = ? AND service_id = ?");
                        $pr->bind_param("ii", $up['partner_id'], $up_svc_id); $pr->execute();
                        $prow = $pr->get_result()->fetch_assoc(); $pr->close();
                        if ($prow) $unit = (float)$prow['price'];
                    }
                    break;
            }
            $new_price = round($unit * $people, 2);
            $delta     = round($new_price - (float)$up['charged_price'], 2);
            $paid      = ($up['payment_status'] ?? '') === 'paid';
            if ($paid && $delta < 0) {
                $message = "Already paid, and the new service costs less. Refund the difference outside the system, or undo the payment first."; $message_type = "danger";
            } else {
                $new_mins = $up_dur ? (int)$up_dur['duration_minutes'] : max(1, (int)$up_svc['session_time']);
                $new_dur_id = $up_dur ? (int)$up_dur['id'] : null;
                $from = $up['upgraded_from'] ?: $up['service_name']; // keep the very first service
                $conn->begin_transaction();
                try {
                    $u1 = $conn->prepare("UPDATE appointments SET service_id = ?, service_duration_id = ?, duration_minutes = ?, charged_price = ?, upgraded_from = ? WHERE id = ?");
                    $u1->bind_param("iiidsi", $up_svc_id, $new_dur_id, $new_mins, $new_price, $from, $up_appt_id); $u1->execute(); $u1->close();
                    $u2 = $conn->prepare("UPDATE order_items SET service_id = ?, price = ?, subtotal = ? WHERE id = ?");
                    $u2->bind_param("iddi", $up_svc_id, $new_price, $new_price, $up['order_item_id']); $u2->execute(); $u2->close();
                    $new_total = max(0.0, round((float)$up['total_amount'] + $delta, 2));
                    if ($paid) {
                        $u3 = $conn->prepare("UPDATE orders SET total_amount = ? WHERE id = ?");
                        $u3->bind_param("di", $new_total, $up['order_id']); $u3->execute(); $u3->close();
                        if ($delta > 0) {
                            $tp_note = 'Upgrade difference: ' . $from . ' → ' . $up_svc['name'];
                            $tp_by   = (int)($_SESSION['user_id'] ?? 0);
                            $ti = $conn->prepare("INSERT INTO appointment_extra_services (appointment_id, service_id, therapist_id, person_label, charged_price, commission, rate_type, payment_method, payment_status, notes, added_by, session_number, total_sessions, session_status, therapist_selected, is_upgrade_topup) VALUES (?, ?, NULL, 'Person 1', ?, 0, ?, 'cash', 'unpaid', ?, ?, 1, 1, 'completed', 1, 1)");
                            $tp_rate = $up['rate_type'] ?? 'regular';
                            $ti->bind_param("iidssi", $up_appt_id, $up_svc_id, $delta, $tp_rate, $tp_note, $tp_by); $ti->execute(); $ti->close();
                        }
                    } else {
                        $new_final = max(0.0, round($new_total - (float)$up['discount_amount'] - (float)$up['advance_payment'], 2));
                        $u3 = $conn->prepare("UPDATE orders SET total_amount = ?, final_amount = ? WHERE id = ?");
                        $u3->bind_param("ddi", $new_total, $new_final, $up['order_id']); $u3->execute(); $u3->close();
                    }
                    $conn->commit();
                    $message = "Upgraded to {$up_svc['name']} (₱" . number_format($new_price, 2) . ")" . ($paid && $delta > 0 ? "; ₱" . number_format($delta, 2) . " difference to collect." : '.');
                    $message_type = 'success';
                    log_activity($conn, 'service_upgraded', "Appointment #{$up_appt_id} upgraded from {$from} to {$up_svc['name']}", 'appointment', $up_appt_id, null);
                } catch (Throwable $e) {
                    $conn->rollback();
                    $message = "Could not upgrade the service. Please try again."; $message_type = "danger";
                }
            }
        }
    }
    if (!empty($_POST['ajax'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => $message_type === 'success', 'message' => $message]);
        exit();
    }
}

// ── PAY FOR GROUP (Book Now bookings) ────────────────────────────────────────
// Settles the chosen guests of one booking group in a single payment, each
// with their own discount. See book_now_pay_group() in _book_now.php.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pay_group') {
    verify_csrf_token();
    $pg_ok = true;
    if (is_cashier()) {
        $entered_pin = trim($_POST['pin'] ?? '');
        $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
        $ps->bind_param("s", $entered_pin); $ps->execute();
        $pg_ok = (bool)$ps->get_result()->fetch_assoc(); $ps->close();
        if (!$pg_ok) { $message = "Incorrect PIN. Payment not recorded."; $message_type = "danger"; }
    }
    if ($pg_ok) {
        $pg_group = (string)($_POST['booking_group'] ?? '');
        $pg_disc  = json_decode($_POST['guest_discounts'] ?? '{}', true);
        $pg_res   = book_now_pay_group($conn, $pg_group, is_array($pg_disc) ? $pg_disc : [], (string)($_POST['pay_method'] ?? ''));
        if ($pg_res['ok']) {
            $message = 'Paid ₱' . number_format($pg_res['total'], 2) . ' for ' . implode(', ', $pg_res['guests']) . '.';
            $message_type = 'success';
            log_activity($conn, 'group_payment', 'Group payment ₱' . number_format($pg_res['total'], 2) . ' for ' . implode(', ', $pg_res['guests']) . " (group $pg_group)", 'order', null, null);
        } else {
            $message = $pg_res['message']; $message_type = 'danger';
        }
    }
}

// ── GCASH QR PAYMENT CHECK (online bookings while PayMongo is off) ──────────
// verify_manual_payment: the receptionist found the reference number in the
// spa's GCash; the amount received is recorded as the booking's GCash advance
// payment (Daily Report: GCASH (DP) today, deducted on the visit day).
// reject_manual_payment: not found / wrong amount; the customer sees why.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['verify_manual_payment', 'reject_manual_payment'], true)) {
    verify_csrf_token();
    $mp_by = $_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Admin');
    $mp_ok = true;
    if (is_cashier()) {
        $entered_pin = trim($_POST['pin'] ?? '');
        $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
        $ps->bind_param("s", $entered_pin); $ps->execute();
        $pin_row = $ps->get_result()->fetch_assoc(); $ps->close();
        if (!$pin_row) { $mp_ok = false; $message = "Incorrect PIN. Nothing was changed."; $message_type = "danger"; }
        else $mp_by = $pin_row['full_name'];
    }
    ensure_manual_payments_table($conn);
    $mp_id = (int)($_POST['mp_id'] ?? 0);
    // At most the whole bill: the order plus the add-ons booked with it.
    $q = $conn->prepare("SELECT mp.*, o.customer_name,
               o.final_amount + (SELECT COALESCE(SUM(x.charged_price), 0) FROM appointment_extra_services x
                                 JOIN appointments a ON a.id = x.appointment_id JOIN order_items oi ON oi.id = a.order_item_id
                                 WHERE oi.order_id = o.id) AS final_amount
        FROM manual_payments mp JOIN orders o ON o.id = mp.order_id WHERE mp.id = ? AND mp.status = 'pending'");
    $q->bind_param("i", $mp_id); $q->execute();
    $mp = $q->get_result()->fetch_assoc(); $q->close();
    if ($mp_ok && !$mp) { $mp_ok = false; $message = "This payment was already checked."; $message_type = "danger"; }
    if ($mp_ok) {
        require_once __DIR__ . '/../notify.php';
        if ($_POST['action'] === 'verify_manual_payment') {
            $got = round(max(0.0, (float)($_POST['amount_received'] ?? $mp['amount'])), 2);
            $got = min($got, (float)$mp['final_amount']);
            if ($got <= 0) { $message = "Enter the amount received."; $message_type = "danger"; }
            else {
                $conn->begin_transaction();
                record_order_advance($conn, (int)$mp['order_id'], $got, 'gcash');
                $u = $conn->prepare("UPDATE manual_payments SET status = 'verified', amount_received = ?, checked_by_name = ?, checked_at = NOW() WHERE id = ? AND status = 'pending'");
                $u->bind_param("dsi", $got, $mp_by, $mp_id); $u->execute(); $u->close();
                $conn->commit();
                if ($mp['user_id']) add_notification($conn, (int)$mp['user_id'], 'appointment', 'GCash payment verified',
                    'We received your ₱' . number_format($got, 2) . ' GCash payment for booking #' . $mp['order_id'] . '.' . ($got < (float)$mp['final_amount'] ? ' The balance of ₱' . number_format((float)$mp['final_amount'] - $got, 2) . ' is paid at the spa.' : ' Nothing more to pay at the spa.'), 'appointments.php');
                log_activity($conn, 'gcash_verified', 'GCash payment ₱' . number_format($got, 2) . ' (ref ' . $mp['reference_no'] . ') verified for booking #' . $mp['order_id'], 'order', (int)$mp['order_id'], null);
                $message = 'GCash payment of ₱' . number_format($got, 2) . ' verified for ' . ($mp['customer_name'] ?: 'the customer') . '.'; $message_type = 'success';
            }
        } else {
            $why = trim(mb_substr(sanitize_input($_POST['reject_reason'] ?? ''), 0, 250));
            if ($why === '') { $message = "Write the reason the customer will see."; $message_type = "danger"; }
            else {
                $u = $conn->prepare("UPDATE manual_payments SET status = 'rejected', reject_reason = ?, checked_by_name = ?, checked_at = NOW() WHERE id = ? AND status = 'pending'");
                $u->bind_param("ssi", $why, $mp_by, $mp_id); $u->execute(); $u->close();
                if ($mp['user_id']) add_notification($conn, (int)$mp['user_id'], 'appointment', 'GCash payment not accepted',
                    'We could not accept the GCash payment for booking #' . $mp['order_id'] . ': ' . rtrim($why, '.') . '. Please contact the spa.', 'appointments.php');
                log_activity($conn, 'gcash_rejected', 'GCash payment (ref ' . $mp['reference_no'] . ') rejected for booking #' . $mp['order_id'] . ': ' . $why, 'order', (int)$mp['order_id'], null);
                $message = 'Payment rejected. ' . ($mp['customer_name'] ?: 'The customer') . ' was notified.'; $message_type = 'success';
            }
        }
    }
}

// ═══════════════════════════════════════════════════════════════════════════
// SESSION-COUNT PACKAGES — per-session actions on appointment_sessions rows.
// Independent of the big dispatch above; the UI only exposes these for
// appointments linked to a session_count > 1 duration variant. Ordinary
// appointments (including is_two_session ones) never see these buttons and
// this code never runs for them.
// ═══════════════════════════════════════════════════════════════════════════

// ── ASSIGN SESSION (date + therapist for a not_scheduled/scheduled session) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'assign_session') {
    verify_csrf_token();
    $as_appt_id = intval($_POST['appt_id'] ?? 0);
    $as_sess_id = intval($_POST['session_id'] ?? 0);
    $as_date    = str_replace('T', ' ', sanitize_input($_POST['session_date'] ?? ''));
    if ($as_date !== '' && strlen($as_date) === 16) $as_date .= ':00'; // datetime-local input omits seconds
    $as_tid_raw = $_POST['session_therapist_id'] ?? '';
    $as_tid     = ($as_tid_raw === '' || $as_tid_raw === '0') ? null : intval($as_tid_raw);

    $as_s = $conn->prepare("SELECT id, session_number, status FROM appointment_sessions WHERE id=? AND appointment_id=?");
    $as_s->bind_param("ii", $as_sess_id, $as_appt_id); $as_s->execute();
    $as_row = $as_s->get_result()->fetch_assoc(); $as_s->close();

    if (!$as_row) {
        $message = "Session not found."; $message_type = "danger";
    } elseif (in_array($as_row['status'], ['checked_in', 'completed'])) {
        $message = "Cannot reassign — this session is already {$as_row['status']}."; $message_type = "danger";
    } elseif ($as_date === '') {
        $message = "Please pick a date and time for this session."; $message_type = "danger";
    } else {
        $as_upd = $conn->prepare("UPDATE appointment_sessions SET session_date=?, therapist_id=?, status='scheduled' WHERE id=?");
        $as_upd->bind_param("sii", $as_date, $as_tid, $as_sess_id);
        $as_upd->execute(); $as_upd->close();
        $message = "Session {$as_row['session_number']} scheduled."; $message_type = "success";
        log_activity($conn, 'session_assigned', "Assigned date/therapist for session {$as_row['session_number']} of appointment #{$as_appt_id}", 'appointment', $as_appt_id, null);
    }
}

// ── CHECK IN SESSION (scheduled → checked_in) ────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'checkin_session') {
    verify_csrf_token();
    $cis_appt_id = intval($_POST['appt_id'] ?? 0);
    $cis_sess_id = intval($_POST['session_id'] ?? 0);

    $cis_s = $conn->prepare("
        SELECT aps.id, aps.session_number, aps.status, a.status AS appt_status
        FROM appointment_sessions aps
        JOIN appointments a ON a.id = aps.appointment_id
        WHERE aps.id=? AND aps.appointment_id=?
    ");
    $cis_s->bind_param("ii", $cis_sess_id, $cis_appt_id); $cis_s->execute();
    $cis_row = $cis_s->get_result()->fetch_assoc(); $cis_s->close();

    // Sequential guard: session N (N>1) requires session N-1 to already be completed.
    $cis_prev_ok = true;
    if ($cis_row && (int)$cis_row['session_number'] > 1) {
        $cis_prev_num = (int)$cis_row['session_number'] - 1;
        $cis_prevq = $conn->prepare("SELECT status FROM appointment_sessions WHERE appointment_id=? AND session_number=? LIMIT 1");
        $cis_prevq->bind_param("ii", $cis_appt_id, $cis_prev_num); $cis_prevq->execute();
        $cis_prev_status = $cis_prevq->get_result()->fetch_assoc()['status'] ?? null; $cis_prevq->close();
        $cis_prev_ok = ($cis_prev_status === 'completed');
    }

    if (!$cis_row) {
        $message = "Session not found."; $message_type = "danger";
    } elseif ($cis_row['appt_status'] !== 'approved') {
        $message = "Check in the appointment itself first before checking in individual sessions."; $message_type = "danger";
    } elseif (!$cis_prev_ok) {
        $message = "Session " . ((int)$cis_row['session_number'] - 1) . " must be completed before checking in Session {$cis_row['session_number']}."; $message_type = "danger";
    } elseif ($cis_row['status'] !== 'scheduled') {
        $message = "This session must be scheduled (date + therapist assigned) before check-in."; $message_type = "danger";
    } else {
        $cis_upd = $conn->prepare("UPDATE appointment_sessions SET status='checked_in', checked_in_at=NOW() WHERE id=?");
        $cis_upd->bind_param("i", $cis_sess_id); $cis_upd->execute(); $cis_upd->close();
        $message = "Session {$cis_row['session_number']} checked in."; $message_type = "success";
        log_activity($conn, 'session_checked_in', "Checked in session {$cis_row['session_number']} of appointment #{$cis_appt_id}", 'appointment', $cis_appt_id, null);
    }
}

// ── COMPLETE SESSION (checked_in → completed; commission accumulation) ──────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'complete_session') {
    verify_csrf_token();
    $cs_appt_id = intval($_POST['appt_id'] ?? 0);
    $cs_sess_id = intval($_POST['session_id'] ?? 0);

    $cs_pr = null;
    if (is_cashier()) {
        $entered_pin = trim($_POST['pin'] ?? '');
        $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
        $ps->bind_param("s", $entered_pin); $ps->execute();
        $cs_pr = $ps->get_result()->fetch_assoc(); $ps->close();
        if (!$cs_pr) {
            $message = "Incorrect PIN. Complete Session cancelled."; $message_type = "danger";
            goto skip_complete_session;
        }
    }

    $cs_s = $conn->prepare("
        SELECT aps.id, aps.session_number, aps.status, aps.therapist_id,
               a.id AS appt_id, a.charged_price, a.service_id, a.rate_type, a.service_duration_id,
               COALESCE(o.customer_name, u.full_name) AS customer_name,
               s.name AS service_name, sd.duration_minutes AS sd_duration, sd.session_count
        FROM appointment_sessions aps
        JOIN appointments a  ON a.id = aps.appointment_id
        JOIN services s      ON s.id = a.service_id
        LEFT JOIN service_durations sd ON sd.id = a.service_duration_id
        LEFT JOIN order_items oi ON oi.id = a.order_item_id
        LEFT JOIN orders o       ON o.id = oi.order_id
        LEFT JOIN users u        ON u.id = a.user_id
        WHERE aps.id = ? AND aps.appointment_id = ?
    ");
    $cs_s->bind_param("ii", $cs_sess_id, $cs_appt_id); $cs_s->execute();
    $cs_row = $cs_s->get_result()->fetch_assoc(); $cs_s->close();

    if (!$cs_row) {
        $message = "Session not found."; $message_type = "danger";
    } elseif ($cs_row['status'] !== 'checked_in') {
        $message = "Session {$cs_row['session_number']} can't be completed yet — it is " . str_replace('_', ' ', $cs_row['status']) . ". Check it in first."; $message_type = "danger";
    } elseif (empty($cs_row['session_count']) || (int)$cs_row['session_count'] <= 1) {
        $message = "This appointment is not linked to a session-count package."; $message_type = "danger";
    } elseif (empty($cs_row['therapist_id']) && !service_is_medical($conn, (int)$cs_row['service_id'])) {
        // (A Doctor service has no therapist and no commission.)
        $message = "Assign a specific therapist to Session {$cs_row['session_number']} before completing it — commission can't be calculated otherwise."; $message_type = "danger";
    } else {
        $session_count_total = (int)$cs_row['session_count'];
        $session_price       = round(floatval($cs_row['charged_price']) / $session_count_total, 2);

        $cs_by   = (int)$_SESSION['user_id'];
        $cs_name = (is_cashier() && !empty($cs_pr['full_name']))
            ? $cs_pr['full_name']
            : ($_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Admin'));

        $cs_tid = $cs_row['therapist_id'] ? (int)$cs_row['therapist_id'] : null;
        $commission_amt = 0.00;
        if ($cs_tid) {
            $cm = $conn->prepare("SELECT commission_percent, influencer_flat_rate FROM therapist_commission WHERE therapist_id=? AND service_id=? LIMIT 1");
            $cm->bind_param("ii", $cs_tid, $cs_row['service_id']); $cm->execute();
            $cm_row = $cm->get_result()->fetch_assoc(); $cm->close();
            if ($cm_row) {
                // service_durations.promo_price for a session_count>1 row is the whole
                // package's promo total, same basis as charged_price -- divide by
                // session_count the same way $session_price does, so the two stay comparable.
                $comm_base_total = get_commission_base_price((int)$cs_row['service_id'], $cs_row['service_duration_id'] ?? null, floatval($cs_row['charged_price']));
                $comm_session_price = round($comm_base_total / $session_count_total, 2);
                $commission_amt = ($cs_row['rate_type'] === 'influencer')
                    ? floatval($cm_row['influencer_flat_rate'])
                    : round($comm_session_price * floatval($cm_row['commission_percent']) / 100, 2);
            }
        }

        if (service_is_medical($conn, (int)$cs_row['service_id'])) $commission_amt = 0.00; // doctor: paid by accounting

        $conn->begin_transaction();
        try {
            $upd_sess = $conn->prepare("UPDATE appointment_sessions SET status='completed', completed_at=NOW(), completed_by=?, completed_by_name=?, commission=? WHERE id=?");
            $upd_sess->bind_param("isdi", $cs_by, $cs_name, $commission_amt, $cs_sess_id);
            $upd_sess->execute(); $upd_sess->close();

            // Accumulate into appointment_therapists — the running source of truth
            // for total commission per therapist per appointment (feeds the Daily
            // Report's existing SUM(commission) logic for the booking date's row).
            if ($cs_tid) {
                $at_chk = $conn->prepare("SELECT id, commission, notes FROM appointment_therapists WHERE appointment_id=? AND therapist_id=? LIMIT 1");
                $at_chk->bind_param("ii", $cs_appt_id, $cs_tid); $at_chk->execute();
                $at_existing = $at_chk->get_result()->fetch_assoc(); $at_chk->close();

                $note_add = "Session {$cs_row['session_number']}: ₱" . number_format($commission_amt, 2);
                if ($at_existing) {
                    $new_comm  = floatval($at_existing['commission']) + $commission_amt;
                    $new_notes = trim(($at_existing['notes'] ? $at_existing['notes'] . '; ' : '') . $note_add);
                    $at_upd = $conn->prepare("UPDATE appointment_therapists SET commission=?, notes=? WHERE id=?");
                    $at_upd->bind_param("dsi", $new_comm, $new_notes, $at_existing['id']);
                    $at_upd->execute(); $at_upd->close();
                } else {
                    $at_ins = $conn->prepare("INSERT INTO appointment_therapists (appointment_id, therapist_id, commission, people_handled, notes) VALUES (?, ?, ?, 1, ?)");
                    $at_ins->bind_param("iids", $cs_appt_id, $cs_tid, $commission_amt, $note_add);
                    $at_ins->execute(); $at_ins->close();
                }
            }

            // Daily Report: this session's commission is already correctly folded
            // into the booking date's "full sale" row via the accumulation above
            // when completed same-day. Only when completed on a LATER calendar
            // date does it need its own separate commission-only report row.
            $cs_today = date('Y-m-d');
            $cs_bd_q = $conn->prepare("SELECT DATE(created_at) AS booking_date, created_at FROM appointments WHERE id=?");
            $cs_bd_q->bind_param("i", $cs_appt_id); $cs_bd_q->execute();
            $cs_bd_row = $cs_bd_q->get_result()->fetch_assoc();
            $cs_booking_date = $cs_bd_row['booking_date'] ?? $cs_today;
            $cs_bd_q->close();
            // Packages booked from PKG_SPLIT_FROM on get a full sales row per
            // session in the Daily Report (with this commission), so no
            // separate commission-only row.
            $cs_split = ($cs_bd_row['created_at'] ?? '') >= PKG_SPLIT_FROM;

            if ($cs_today !== $cs_booking_date && !$cs_split) {
                $cs_th_name = null;
                if ($cs_tid) {
                    $thq = $conn->prepare("SELECT full_name FROM therapists WHERE id=? LIMIT 1");
                    $thq->bind_param("i", $cs_tid); $thq->execute();
                    $cs_th_name = $thq->get_result()->fetch_assoc()['full_name'] ?? null; $thq->close();
                }
                $cs_label = $cs_row['service_name'] . ' (' . (int)$cs_row['sd_duration'] . ' mins × ' . $session_count_total . ' sessions) — Session ' . $cs_row['session_number'] . ' of ' . $session_count_total;
                $ins_drscr = $conn->prepare("INSERT INTO daily_report_session_commission_rows (appointment_id, appointment_session_id, report_date, therapist_id, therapist_name, service_label, customer_name, commission) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $ins_drscr->bind_param("iisisssd", $cs_appt_id, $cs_sess_id, $cs_today, $cs_tid, $cs_th_name, $cs_label, $cs_row['customer_name'], $commission_amt);
                $ins_drscr->execute(); $ins_drscr->close();
            }

            // Settle any extra services added since the last time this swept —
            // a session-count package card never shows the regular Mark Complete
            // button (that whole payment-collection step is gated off for
            // $is_session_pkg_card cards), so nothing else ever marks its extras
            // paid once check-in's own one-time sweep has passed. Without this,
            // an extra added mid-package (between sessions, or alongside a later
            // session) stayed payment_status='unpaid' forever. Each extra keeps
            // its own already-chosen payment_method (set when it was added) —
            // this only flips the status, same as check-in's sweep does.
            $es_sweep = $conn->prepare("UPDATE appointment_extra_services SET payment_status='paid' WHERE appointment_id=? AND payment_status='unpaid'");
            $es_sweep->bind_param("i", $cs_appt_id); $es_sweep->execute(); $es_sweep->close();
            // This session just happened — whichever session of each multi-session
            // extra was still waiting on "has this happened yet" happened alongside
            // it. See advance_extra_sessions() above the ACTIONS block.
            advance_extra_sessions($conn, $cs_appt_id, $cs_by, $cs_name);

            // If this was the LAST remaining session, flip the appointment itself
            // to completed (Kanban/operational status only — Daily Report revenue
            // recognition does not depend on this, see _daily_report_data.php).
            $rem = $conn->prepare("SELECT COUNT(*) AS c FROM appointment_sessions WHERE appointment_id=? AND status != 'completed'");
            $rem->bind_param("i", $cs_appt_id); $rem->execute();
            $remaining = (int)$rem->get_result()->fetch_assoc()['c']; $rem->close();
            if ($remaining === 0) {
                $upd_final = $conn->prepare("UPDATE appointments SET status='completed', completed_by=?, completed_by_name=? WHERE id=?");
                $upd_final->bind_param("isi", $cs_by, $cs_name, $cs_appt_id);
                $upd_final->execute(); $upd_final->close();
            }

            $conn->commit();
            $message = "Session {$cs_row['session_number']} of {$session_count_total} completed." . ($remaining === 0 ? ' All sessions done — appointment marked Completed.' : '');
            $message_type = "success";
            log_activity($conn, 'session_completed',
                "Completed session {$cs_row['session_number']} of {$session_count_total} for appointment #{$cs_appt_id} — {$cs_row['service_name']}",
                'appointment', $cs_appt_id, null);
        } catch (Throwable $e) {
            $conn->rollback();
            $message = "Failed to complete session: " . htmlspecialchars($e->getMessage());
            $message_type = "danger";
        }
    }
    skip_complete_session:;
}

// ── AJAX response for auto-save actions (skip PRG redirect) ──────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['ajax'])
        && in_array($_POST['action'] ?? '', ['save_per_person_inline', 'assign_extra_therapist'])) {
    $ajax_appt_id = intval($_POST['appt_id'] ?? 0);
    $fq = $conn->prepare("
        SELECT
            (SELECT COUNT(*) FROM appointment_therapists
             WHERE appointment_id=? AND therapist_id IS NOT NULL) +
            (SELECT COUNT(*) FROM appointment_extra_services
             WHERE appointment_id=? AND therapist_id IS NOT NULL) AS filled,
            (SELECT IFNULL(people_count,1) FROM appointments WHERE id=? LIMIT 1) +
            (SELECT COUNT(*) FROM appointment_extra_services WHERE appointment_id=?) AS total
    ");
    $fq->bind_param("iiii", $ajax_appt_id, $ajax_appt_id, $ajax_appt_id, $ajax_appt_id);
    $fq->execute();
    $fq_row = $fq->get_result()->fetch_assoc(); $fq->close();
    header('Content-Type: application/json');
    echo json_encode([
        'success'      => ($message_type !== 'danger'),
        'message'      => $message,
        'filled_count' => intval($fq_row['filled'] ?? 0),
        'total_count'  => intval($fq_row['total']  ?? 0),
    ]);
    exit();
}

// ── PRG: redirect every POST to GET so refresh never re-submits ───────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['flash_message']      = $message;
    $_SESSION['flash_message_type'] = $message_type ?: 'success';
    $redir_params = [];
    if (!empty($_GET['filter']))      $redir_params[] = 'filter='      . urlencode($_GET['filter']);
    if (!empty($_GET['filter_date'])) $redir_params[] = 'filter_date=' . urlencode($_GET['filter_date']);
    if (!empty($_GET['range']))       $redir_params[] = 'range='       . urlencode($_GET['range']);
    if (!empty($_GET['appt_date']))   $redir_params[] = 'appt_date='   . urlencode($_GET['appt_date']);
    header('Location: appointments.php' . ($redir_params ? '?' . implode('&', $redir_params) : ''));
    exit();
}

// ═══════════════════════════════════════════════════════════════════════════
// FETCH
// ═══════════════════════════════════════════════════════════════════════════
$filter      = $_GET['filter']    ?? 'all';

$allowed = ['all','pending','assigned','approved','completed','declined','cancelled'];
if (!in_array($filter, $allowed)) $filter = 'all';

$range       = $_GET['range'] ?? '';
$filter_date = $_GET['filter_date'] ?? ($_GET['appt_date'] ?? '');
if (in_array($range, ['yesterday', 'today', 'tomorrow'])) {
    $filter_date = match($range) {
        'yesterday' => date('Y-m-d', strtotime('-1 day')),
        'today'     => date('Y-m-d'),
        'tomorrow'  => date('Y-m-d', strtotime('+1 day')),
    };
} elseif ($range === 'all') {
    $filter_date = '';
}
if ($filter_date && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filter_date))
    $filter_date = '';

// Build WHERE clause using prepared statement values
$where_parts = ["(a.order_item_id IS NULL OR EXISTS (
    SELECT 1 FROM order_items oi
    JOIN orders o ON oi.order_id = o.id
    WHERE oi.id = a.order_item_id AND o.payment_status != 'pending_payment'
))"];
// 2-session packages: only Session 1's row (id = session_group_id) is ever a top-level
// card. Session 2's row (session_group_id set but id != session_group_id) is excluded
// here and fetched separately, nested inside Session 1's card — see $render_card.
$where_parts[] = "(a.session_group_id IS NULL OR a.id = a.session_group_id)";
$bind_types = '';
$bind_vals  = [];


if (!empty($filter_date)) {
    // Match if EITHER this row's own date, OR its paired Session 2's date, falls on
    // the filtered day — a customer arriving for Session 2 must not be missed.
    $where_parts[] = "(DATE(a.appointment_date) = ? OR EXISTS (
        SELECT 1 FROM appointments a2
        WHERE a2.session_group_id = a.id AND DATE(a2.appointment_date) = ?
    ))";
    $bind_types   .= 'ss';
    $bind_vals[]   = $filter_date;
    $bind_vals[]   = $filter_date;
}

$where_sql = 'WHERE ' . implode(' AND ', $where_parts);

$appt_sql = "
    SELECT a.*, s.name AS service_name, s.price AS service_price, s.session_time,
           u.full_name, u.email, u.phone,
           o.customer_name AS order_customer_name, o.phone AS order_phone,
           a.approved_by_name, a.completed_by_name, a.declined_by_name,
           a.cancelled_by_name, a.rescheduled_by_name, a.rescheduled_at,
           (SELECT COUNT(DISTINCT at3.person_slot) FROM appointment_therapists at3 WHERE at3.appointment_id=a.id AND at3.therapist_id IS NOT NULL) AS therapist_count,
           (SELECT oi.order_id FROM order_items oi WHERE oi.id = a.order_item_id LIMIT 1) AS order_id,
           (SELECT a4.status FROM appointments a4 WHERE a4.session_group_id = a.id AND a4.id != a.id LIMIT 1) AS session2_status
    FROM appointments a
    JOIN services s  ON a.service_id  = s.id
    JOIN users u     ON a.user_id     = u.id
    LEFT JOIN order_items oi2 ON oi2.id  = a.order_item_id
    LEFT JOIN orders o        ON o.id    = oi2.order_id
    $where_sql
    ORDER BY
        CASE a.status WHEN 'pending' THEN 0 WHEN 'assigned' THEN 1 ELSE 2 END ASC,
        a.appointment_date DESC
";

if (!empty($bind_vals)) {
    $stmt = $conn->prepare($appt_sql);
    $stmt->bind_param($bind_types, ...$bind_vals);
    $stmt->execute();
    $appointments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} else {
    $appointments = $conn->query($appt_sql)->fetch_all(MYSQLI_ASSOC);
}

// ── Effective status (2-session packages) ──────────────────────────────────────
// A combined card's tab/History placement follows whichever session is LEAST
// advanced: if Session 1 isn't completed yet, its own status drives placement as
// always. Once Session 1 completes, the card stays on the active board under
// Session 2's own status until Session 2 also completes — only then does it move
// to History. Normal (non-2-session) rows have no session2_status, so this is a
// no-op for them — effective_status always just equals their own status.
// Shared by BOTH the Kanban rows below AND the global $stats counts further down
// so the two can never diverge.
function two_session_effective_status(string $own_status, ?string $session2_status): string {
    $terminal = ['completed', 'declined', 'cancelled'];
    if ($own_status === 'completed' && !empty($session2_status)) {
        if (!in_array($session2_status, $terminal)) {
            // Session 1 is done but Session 2 still has work ahead of it (pending/
            // assigned/approved). Anchor the combined card in "Approved" — a fixed,
            // predictable parking spot — instead of bouncing across Pending/
            // Assigned/Approved as Session 2 works through its own sub-workflow.
            // Session 2's REAL current state is still fully visible and actionable
            // inside the nested section, so nothing here is hidden or misleading —
            // only which top-level tab the card sits under is fixed.
            return 'approved';
        }
        // Session 2 has also reached a terminal state — the whole pair is done.
        return 'completed';
    }
    return $own_status;
}
foreach ($appointments as &$_appt_ref) {
    $_appt_ref['effective_status'] = two_session_effective_status($_appt_ref['status'], $_appt_ref['session2_status'] ?? null);
}
unset($_appt_ref);

// ── Resource (Room/Chair/Head Spa) display map — id => ['name'=>, 'type'=>] ────
$resource_map = [];
$_res_rows = $conn->query("SELECT id, name, type FROM service_resources");
if ($_res_rows) { while ($_rr = $_res_rows->fetch_assoc()) { $resource_map[(int)$_rr['id']] = $_rr; } }

// Stats — global (non-date-filtered) counts, resolved through the SAME
// effective_status rule as the Kanban board so tab badges never diverge from
// what's actually displayed there. One query + in-PHP counting, replacing the
// previous 6 separate per-status COUNT(*) statements.
$stats = ['pending'=>0,'assigned'=>0,'approved'=>0,'completed'=>0,'declined'=>0,'cancelled'=>0];
$_stats_rows = $conn->query("
    SELECT a.status,
           (SELECT a4.status FROM appointments a4 WHERE a4.session_group_id = a.id AND a4.id != a.id LIMIT 1) AS session2_status
    FROM appointments a
    WHERE (a.order_item_id IS NULL OR EXISTS (
              SELECT 1 FROM order_items oi JOIN orders o ON oi.order_id=o.id
              WHERE oi.id=a.order_item_id AND o.payment_status != 'pending_payment'
          ))
      AND (a.session_group_id IS NULL OR a.id = a.session_group_id)
")->fetch_all(MYSQLI_ASSOC);
foreach ($_stats_rows as $_sr) {
    $_eff = two_session_effective_status($_sr['status'], $_sr['session2_status'] ?? null);
    if (isset($stats[$_eff])) $stats[$_eff]++;
}

// Time conflict detection
$conflict_appt_ids = [];
$conflict_result = $conn->query("
    SELECT a1.id AS id1, a2.id AS id2
    FROM appointments a1
    JOIN appointments a2
        ON  a1.service_id = a2.service_id
        AND a1.id < a2.id
        AND a1.status = 'pending'
        AND a2.status = 'pending'
        AND ABS(TIMESTAMPDIFF(MINUTE, a1.appointment_date, a2.appointment_date)) <= 30
");
while ($cr = $conflict_result->fetch_assoc()) {
    $conflict_appt_ids[$cr['id1']] = true;
    $conflict_appt_ids[$cr['id2']] = true;
}

$on_duty_therapists = $conn->query("
    SELECT t.id, t.full_name, t.specialties, ta.is_on_break, ta.time_out
    FROM therapists t
    JOIN therapist_attendance ta ON ta.therapist_id = t.id
    WHERE ta.duty_date = CURDATE()
    ORDER BY ta.rotation_order ASC
")->fetch_all(MYSQLI_ASSOC);

// ── Qualified-therapist lookup for FUTURE appointments ──────────────────────
// Cached per service_id so repeated services on the same page don't re-query.
$_qualified_cache = [];
$get_qualified = function(int $service_id) use ($conn, &$_qualified_cache): array {
    if (isset($_qualified_cache[$service_id])) return $_qualified_cache[$service_id];
    $sid = intval($service_id);
    $result = $conn->query("
        SELECT DISTINCT t.id, t.full_name, t.specialties,
               ta.is_on_break, ta.time_out
        FROM therapists t
        LEFT JOIN therapist_attendance ta ON ta.therapist_id = t.id AND ta.duty_date = CURDATE()
        WHERE t.is_generalist = 1
           OR EXISTS (SELECT 1 FROM therapist_specialty_services
                      WHERE therapist_id = t.id AND service_id = $sid)
           OR EXISTS (SELECT 1 FROM therapist_specialties ts
                      JOIN services s ON s.category_id = ts.category_id
                      WHERE ts.therapist_id = t.id AND s.id = $sid)
        ORDER BY t.full_name ASC
    ");
    $_qualified_cache[$service_id] = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    return $_qualified_cache[$service_id];
};

$all_services_list = $conn->query("
    SELECT s.id, s.name, s.price,
           IFNULL(c.name,'Uncategorized') AS category_name
    FROM services s
    LEFT JOIN categories c ON c.id = s.category_id
    ORDER BY c.name ASC, s.name ASC
")->fetch_all(MYSQLI_ASSOC);
$services_by_cat = [];
foreach ($all_services_list as $sv) {
    $services_by_cat[$sv['category_name']][] = $sv;
}

// Default service_durations row's promo pricing per service (same "first
// row" convention as get_active_duration_price()'s callers elsewhere:
// ORDER BY duration_minutes, session_count LIMIT 1), embedded for the Add
// Extra Service modal's client-side "active price right now" preview.
// The server (add_extra_service handler) independently recomputes this via
// get_active_duration_price()/get_commission_base_price() on submit, so a
// stale browser tab can never under/overcharge or miscalculate commission.
// Seed every service with its plain services.price first, so a service
// that (unexpectedly) has no service_durations row still gets a correct
// fallback client-side instead of previewing ₱0.00.
$svc_duration_pricing = [];
foreach ($all_services_list as $_sv_seed) {
    $svc_duration_pricing[$_sv_seed['id']] = [
        'regular_price'    => (float)$_sv_seed['price'],
        'promo_price'      => 0.0,
        'price_mode'       => 'regular',
        'promo_start_time' => null,
        'promo_end_time'   => null,
        'active_price'     => (float)$_sv_seed['price'],
        'is_promo_active'  => false,
    ];
}
$sdp_res = $conn->query("
    SELECT sd.service_id, sd.regular_price, sd.promo_price, sd.price_mode, sd.promo_start_time, sd.promo_end_time
    FROM service_durations sd
    WHERE sd.id = (
        SELECT sd2.id FROM service_durations sd2
        WHERE sd2.service_id = sd.service_id
        ORDER BY sd2.duration_minutes, sd2.session_count
        LIMIT 1
    )
");
while ($sdp = $sdp_res->fetch_assoc()) {
    // Same "what's active right now" resolution walkin.php's service cards
    // use, so this modal's list shows the exact same promo badge/strikethrough.
    $_active = get_active_duration_price($sdp);
    $svc_duration_pricing[$sdp['service_id']] = [
        'regular_price'    => (float)$sdp['regular_price'],
        'promo_price'      => (float)$sdp['promo_price'],
        'price_mode'       => $sdp['price_mode'],
        'promo_start_time' => $sdp['promo_start_time'],
        'promo_end_time'   => $sdp['promo_end_time'],
        'active_price'     => $_active['price'],
        'is_promo_active'  => $_active['is_promo_active'],
    ];
}

// Every duration/session-count variant per service (not just the default
// row above) — lets the Add Extra Service modal offer the same duration
// picker walkin.php's own booking form already has, so e.g. a 2-session
// package's own total can be added as an extra, not just its default
// single-session price. Services with only one variant never show a picker
// at all client-side (see updateExtraDurationPicker() below).
$svc_all_durations = [];
$sad_res = $conn->query("
    SELECT id, service_id, duration_minutes, session_count,
           regular_price, promo_price, price_mode, promo_start_time, promo_end_time
    FROM service_durations
    ORDER BY service_id, duration_minutes, session_count
");
while ($sad = $sad_res->fetch_assoc()) {
    $_active = get_active_duration_price($sad);
    $svc_all_durations[(int)$sad['service_id']][] = [
        'id'               => (int)$sad['id'],
        'duration_minutes' => (int)$sad['duration_minutes'],
        'session_count'    => (int)$sad['session_count'],
        'regular_price'    => (float)$sad['regular_price'],
        'promo_price'      => (float)$sad['promo_price'],
        'active_price'     => $_active['price'],
        'is_promo_active'  => $_active['is_promo_active'],
        'promo_end_time'   => $sad['promo_end_time'],
    ];
}

// ── Service → qualified therapist map (drives Add Service therapist dropdown)
// Uses the existing $get_qualified closure + cache: at most 1 query per unique service_id.
$svc_qualified_map = [];
foreach ($all_services_list as $_sv) {
    $svc_qualified_map[(int)$_sv['id']] = array_values(array_map(
        fn($t) => [
            'id'       => (int)$t['id'],
            'name'     => $t['full_name'],
            'on_break' => (bool)$t['is_on_break'],
            'out'      => !empty($t['time_out']),
        ],
        $get_qualified((int)$_sv['id'])
    ));
}

$page_title  = 'Appointments';
$page_icon   = '';
$active_page = 'appointments';
require_once 'admin_header.php';

// Desk view is the default; the original board stays at ?view=classic. The
// choice sticks for the session so the classic board's own tabs, filters and
// form redirects (which link to plain appointments.php) stay on it.
if (in_array($_GET['view'] ?? '', ['classic', 'desk'], true)) $_SESSION['appt_view'] = $_GET['view'];
if (($_SESSION['appt_view'] ?? 'desk') !== 'classic') {
    require __DIR__ . '/_appt_desk.php';
    require_once 'admin_footer.php';
    exit();
}
?>
<div style="margin-bottom:1rem;"><a href="appointments.php?view=desk" style="font-size:0.85rem;font-weight:700;">&larr; Back to the new Appointments view</a></div>

<?php include __DIR__ . '/_resource_picker_js.php'; ?>

<?php if ($message): ?>
<div class="alert alert-<?php echo $message_type; ?>" id="flash-msg" style="margin-bottom:1.5rem;">
    <?php echo htmlspecialchars($message); ?>
</div>
<?php endif; ?>

<div class="stats-grid" style="grid-template-columns:repeat(5,1fr);margin-bottom:1.5rem;">
<?php $sdefs=['pending'=>['amber','Pending'],'assigned'=>['','Assigned'],'approved'=>['green','Approved'],'completed'=>['','Completed'],'declined'=>['red','Declined']];
foreach ($sdefs as $st=>[$cls,$lbl]): ?>
<a href="appointments.php?filter=<?php echo $st; ?>" style="text-decoration:none;color:inherit;">
    <div class="stat-card <?php echo $cls; ?> <?php echo $filter===$st?'active':''; ?>">
        <div class="stat-number"><?php echo $stats[$st]; ?></div>
        <div class="stat-label"><?php echo $lbl; ?></div>
    </div>
</a>
<?php endforeach; ?>
</div>

<div style="display:flex;gap:0.5rem;flex-wrap:wrap;margin-bottom:1.5rem;">
<?php $tabs=['all'=>'All','pending'=>'Pending','assigned'=>'Assigned','approved'=>'Approved','completed'=>'Completed','declined'=>'Declined','cancelled'=>'Cancelled'];
foreach ($tabs as $val=>$label): ?>
<a href="appointments.php?filter=<?php echo $val; ?><?php echo $filter_date ? '&appt_date='.urlencode($filter_date) : ''; ?>"
   style="padding:0.4rem 1.1rem;border-radius:20px;font-size:0.82rem;font-weight:600;text-decoration:none;transition:all 0.15s;
          background:<?php echo $filter===$val?'var(--rust)':'var(--bg3)'; ?>;
          color:<?php echo $filter===$val?'#fff':'var(--gray)'; ?>;
          border:1px solid <?php echo $filter===$val?'var(--rust)':'var(--border2)'; ?>;">
    <?php echo $label; ?>
    <?php if ($val!=='all' && isset($stats[$val])): ?>
    <span style="background:rgba(255,255,255,0.22);padding:0.05rem 0.45rem;border-radius:20px;font-size:0.7rem;margin-left:0.2rem;"><?php echo $stats[$val]; ?></span>
    <?php endif; ?>
</a>
<?php endforeach; ?>
</div>

<!-- ── DATE FILTER ─────────────────────────────────────────────────────────── -->
<form method="GET" style="display:flex;align-items:center;gap:0.75rem;margin-bottom:1.5rem;flex-wrap:wrap;">
    <input type="hidden" name="filter" value="<?php echo htmlspecialchars($filter); ?>">
    <label style="font-size:0.82rem;color:var(--gray);font-weight:500;white-space:nowrap;">Appointment Date:</label>
    <?php
    $rd_today     = date('Y-m-d');
    $rd_yesterday = date('Y-m-d', strtotime('-1 day'));
    $rd_tomorrow  = date('Y-m-d', strtotime('+1 day'));
    ?>
    <a href="appointments.php?range=yesterday&filter=<?php echo htmlspecialchars($filter); ?>"
       class="btn btn-sm <?php echo $filter_date === $rd_yesterday ? 'btn-primary' : 'btn-secondary'; ?>"
       style="text-decoration:none;font-size:0.78rem;">Yesterday</a>
    <a href="appointments.php?range=today&filter=<?php echo htmlspecialchars($filter); ?>"
       class="btn btn-sm <?php echo $filter_date === $rd_today ? 'btn-primary' : 'btn-secondary'; ?>"
       style="text-decoration:none;font-size:0.78rem;">Today</a>
    <a href="appointments.php?range=tomorrow&filter=<?php echo htmlspecialchars($filter); ?>"
       class="btn btn-sm <?php echo $filter_date === $rd_tomorrow ? 'btn-primary' : 'btn-secondary'; ?>"
       style="text-decoration:none;font-size:0.78rem;">Tomorrow</a>
    <a href="appointments.php?range=all&filter=<?php echo htmlspecialchars($filter); ?>"
       class="btn btn-sm <?php echo empty($filter_date) ? 'btn-primary' : 'btn-secondary'; ?>"
       style="text-decoration:none;font-size:0.78rem;">All</a>
    <input type="date" name="appt_date"
           value="<?php echo htmlspecialchars($filter_date); ?>"
           style="padding:0.4rem 0.75rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;">
    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    <?php if ($filter_date): ?>
    <a href="appointments.php?filter=<?php echo htmlspecialchars($filter); ?>" class="btn btn-secondary btn-sm">✕ Clear Date</a>
    <span style="font-size:0.8rem;color:var(--gold);font-weight:600;">Showing: <?php echo date('F d, Y', strtotime($filter_date)); ?></span>
    <?php endif; ?>
</form>

<?php
// ── Split fetched appointments into kanban groups ─────────────────────────────
$pending_rows  = array_values(array_filter($appointments, fn($a) => $a['effective_status'] === 'pending'));
$assigned_rows = array_values(array_filter($appointments, fn($a) => $a['effective_status'] === 'assigned'));
$approved_rows = array_values(array_filter($appointments, fn($a) => $a['effective_status'] === 'approved'));
$history_rows  = array_values(array_filter($appointments, fn($a) => in_array($a['effective_status'], ['completed','declined','cancelled'])));

// Slotting and Rotation — used by the pending-card resource picker below.
$_slotting_walkin_customer_id = get_walkin_customer_id();

// ── Card renderer closure ─────────────────────────────────────────────────────
$render_card = function(array $a) use ($conn, $on_duty_therapists, $services_by_cat, $get_qualified, $filter, $conflict_appt_ids, $_slotting_walkin_customer_id, $resource_map): void {
    $status  = $a['status'];
    $people  = max(1,intval($a['people_count']));
    $appt_id = $a['id'];
    $t_count          = (int)$a['therapist_count'];
    $slots_left_inline = max(0, $people - $t_count);
    $needs_therapist  = ($status === 'pending' && $t_count < $people);

    $badge=['pending'=>['#FEF3C7','#92400E','Pending'],'assigned'=>['#cfe2ff','#084298','Assigned'],'approved'=>['#D1FAE5','#065F46','Approved'],'completed'=>['#E0F2FE','#0C4A6E','Completed'],'declined'=>['#FEE2E2','#991B1B','Declined'],'cancelled'=>['#F3F4F6','#374151','Cancelled']];
    [$bbg,$bfg,$blabel]=$badge[$status]??['#e2e3e5','#41464b',ucfirst($status)];
    $bdr=['pending'=>'#f59e0b','assigned'=>'#0d6efd','approved'=>'var(--green)','completed'=>'#0891b2','declined'=>'#dc3545','cancelled'=>'#6b7280'][$status]??'var(--border2)';

    $pm_row=['order_id'=>0,'payment_method'=>'onsite','payment_status'=>'unpaid','paymongo_method'=>null,
             'total_amount'=>0,'discount_type'=>'none','discount_amount'=>0,'final_amount'=>0,'booking_group'=>null];
    if (!empty($a['order_item_id'])) {
        $pm=$conn->prepare("
            SELECT o.id AS order_id, o.payment_method, o.payment_status, o.paymongo_method,
                   o.total_amount, o.discount_type, o.discount_amount, o.final_amount, o.booking_group
            FROM orders o
            JOIN order_items oi ON oi.order_id = o.id
            WHERE oi.id = ? LIMIT 1
        ");
        $pm->bind_param("i",$a['order_item_id']); $pm->execute();
        $pm_row=$pm->get_result()->fetch_assoc()??$pm_row; $pm->close();
    }

    // ── Duration Variants: only append "— N mins" when this appointment was
    //    actually booked through a duration picker (service_duration_id set) —
    //    ordinary services (the vast majority) get no suffix, unchanged label.
    $_duration_suffix = (!empty($a['service_duration_id']) && !empty($a['duration_minutes']))
        ? ' — ' . (int)$a['duration_minutes'] . ' mins'
        : '';

    // ── Pre-compute discount label for header badge ───────────────────────────
    $_disc_type_h   = $pm_row['discount_type'] ?? 'none';
    $_has_discount_h = ($_disc_type_h !== 'none' && $_disc_type_h !== '');
    $_disc_names_h   = ['senior'=>'Senior','pwd'=>'PWD','voucher'=>'Voucher','employee'=>'Employee'];
    $_dlbl_h  = $_disc_names_h[$_disc_type_h]  ?? ucfirst($_disc_type_h);

    $ts=$conn->prepare("SELECT at2.id AS at_id,at2.person_slot,at2.commission,at2.notes,t.id AS therapist_id,t.full_name,t.specialties FROM appointment_therapists at2 JOIN therapists t ON at2.therapist_id=t.id WHERE at2.appointment_id=? ORDER BY at2.person_slot ASC,at2.id ASC");
    $ts->bind_param("i",$appt_id); $ts->execute();
    $assigned_therapists=$ts->get_result()->fetch_all(MYSQLI_ASSOC); $ts->close();

    // Raw slot map — includes therapist_id=NULL ("Any Available") rows dropped by the INNER JOIN above.
    $_rsr=$conn->prepare("SELECT person_slot,therapist_id FROM appointment_therapists WHERE appointment_id=? ORDER BY person_slot ASC");
    $_rsr->bind_param("i",$appt_id); $_rsr->execute();
    $_raw_slot_tid=[];
    foreach($_rsr->get_result()->fetch_all(MYSQLI_ASSOC) as $_rsr_row){$_raw_slot_tid[(int)$_rsr_row['person_slot']]=$_rsr_row['therapist_id'];}
    $_rsr->close();

    $ex=$conn->prepare("SELECT aes.*, s.name AS svc_name, t.full_name AS therapist_name FROM appointment_extra_services aes JOIN services s ON s.id = aes.service_id LEFT JOIN therapists t ON t.id = aes.therapist_id WHERE aes.appointment_id = ? ORDER BY aes.created_at ASC");
    $ex->bind_param("i",$appt_id); $ex->execute();
    $extra_services=$ex->get_result()->fetch_all(MYSQLI_ASSOC); $ex->close();

    $is_multi_service_card = count($extra_services) > 0;
    $_search_extras = '';
    foreach ($extra_services as $_ce) {
        $_search_extras .= ' ' . strtolower($_ce['svc_name'] . ' ' . ($_ce['therapist_name'] ?? ''));
    }

    // ── 2-Session Package: fetch the paired Session 2 row, if any ──────────────
    // $a here is always Session 1's row (the main query excludes Session 2 rows),
    // so any non-null session_group_id means this card has a Session 2 to nest.
    $_session2 = null;
    $_session2_assigned_therapists = [];
    $_session2_raw_slot_tid = [];
    $_session2_inline_therapists = [];
    if (!empty($a['session_group_id'])) {
        $s2q = $conn->prepare("
            SELECT a2.*,
                   (SELECT COUNT(DISTINCT at3.person_slot) FROM appointment_therapists at3
                    WHERE at3.appointment_id = a2.id AND at3.therapist_id IS NOT NULL) AS therapist_count
            FROM appointments a2
            WHERE a2.session_group_id = ? AND a2.id != ?
            LIMIT 1
        ");
        $s2q->bind_param("ii", $a['id'], $a['id']);
        $s2q->execute();
        $_session2 = $s2q->get_result()->fetch_assoc();
        $s2q->close();

        if ($_session2) {
            $_s2_id = (int)$_session2['id'];

            $_s2ts = $conn->prepare("SELECT at2.id AS at_id, at2.person_slot, at2.commission, at2.notes, t.id AS therapist_id, t.full_name, t.specialties FROM appointment_therapists at2 JOIN therapists t ON at2.therapist_id = t.id WHERE at2.appointment_id = ? ORDER BY at2.person_slot ASC, at2.id ASC");
            $_s2ts->bind_param("i", $_s2_id); $_s2ts->execute();
            $_session2_assigned_therapists = $_s2ts->get_result()->fetch_all(MYSQLI_ASSOC); $_s2ts->close();

            $_s2rsr = $conn->prepare("SELECT person_slot, therapist_id FROM appointment_therapists WHERE appointment_id = ? ORDER BY person_slot ASC");
            $_s2rsr->bind_param("i", $_s2_id); $_s2rsr->execute();
            foreach ($_s2rsr->get_result()->fetch_all(MYSQLI_ASSOC) as $_s2rsr_row) {
                $_session2_raw_slot_tid[(int)$_s2rsr_row['person_slot']] = $_s2rsr_row['therapist_id'];
            }
            $_s2rsr->close();

            // Qualified therapist list for Session 2's own dropdown — MUST use Session 2's
            // OWN appointment_date (critical after a reschedule; never Session 1's date).
            if (in_array($_session2['status'], ['pending', 'assigned'])) {
                $_s2_date_esc = $conn->real_escape_string($_session2['appointment_date']);
                $_s2_svc_id   = (int)$_session2['service_id'];
                $_s2itr = $conn->query("
                    SELECT t.id, t.full_name, IFNULL(t.specialties,'General') AS specialties,
                        (SELECT COUNT(*) FROM therapist_specialty_services
                         WHERE therapist_id=t.id AND service_id={$_s2_svc_id}) +
                        (SELECT COUNT(*) FROM therapist_specialties ts2
                         JOIN services s2 ON s2.category_id=ts2.category_id
                         WHERE ts2.therapist_id=t.id AND s2.id={$_s2_svc_id}) AS has_specialty,
                        (SELECT COUNT(*) FROM therapist_attendance ta
                         WHERE ta.therapist_id=t.id
                           AND ta.duty_date=DATE('{$_s2_date_esc}')
                           AND ta.time_out IS NULL) AS on_duty
                    FROM therapists t
                    ORDER BY has_specialty DESC, t.full_name ASC
                ");
                $_session2_inline_therapists = $_s2itr ? $_s2itr->fetch_all(MYSQLI_ASSOC) : [];
            }
        }
    }
    $is_two_session_card = !empty($_session2);
    $_search_session2 = $is_two_session_card ? (' ' . strtolower(date('M j Y g:i a', strtotime($_session2['appointment_date'])))) : '';

    // ── Session-Count Packages: fetch this appointment's session list, if any.
    //    Only appointments booked through a session_count > 1 duration variant
    //    have rows here — completely separate from the is_two_session card
    //    above (session_group_id / $_session2), which never sets these.
    $_session_pkg_count = 0;
    if (!empty($a['service_duration_id'])) {
        $_spq = $conn->prepare("SELECT session_count FROM service_durations WHERE id = ? LIMIT 1");
        $_spq->bind_param("i", $a['service_duration_id']); $_spq->execute();
        $_session_pkg_count = (int)($_spq->get_result()->fetch_assoc()['session_count'] ?? 0); $_spq->close();
    }
    $is_session_pkg_card = $_session_pkg_count > 1;
    $_pkg_sessions = [];
    if ($is_session_pkg_card) {
        $_pkgq = $conn->prepare("SELECT * FROM appointment_sessions WHERE appointment_id = ? ORDER BY session_number ASC");
        $_pkgq->bind_param("i", $appt_id); $_pkgq->execute();
        $_pkg_sessions = $_pkgq->get_result()->fetch_all(MYSQLI_ASSOC); $_pkgq->close();
    }

    // UI flag: disable Check In if any required primary slot or extra service has no therapist.
    $_has_unassigned_therapist = false;
    if ($status === 'assigned') {
        $_slot_filled = [];
        foreach ($assigned_therapists as $_at_chk) {
            if ($_at_chk['therapist_id'] !== null) {
                $_slot_filled[(int)$_at_chk['person_slot']] = true;
            }
        }
        for ($_sl = 1; $_sl <= $people; $_sl++) {
            if (empty($_slot_filled[$_sl])) { $_has_unassigned_therapist = true; break; }
        }
        if (!$_has_unassigned_therapist) {
            foreach ($extra_services as $_ue) {
                if ($_ue['therapist_id'] === null) {
                    $_has_unassigned_therapist = true;
                    break;
                }
            }
        }
    }

    $assigned_ids  = array_column($assigned_therapists, 'therapist_id') ?: [0];
    $appt_is_today = (date('Y-m-d', strtotime($a['appointment_date'])) === date('Y-m-d'));
    if ($appt_is_today) {
        $available = array_filter($on_duty_therapists, fn($t) => !in_array($t['id'], $assigned_ids));
    } else {
        $available = array_filter($get_qualified((int)$a['service_id']), fn($t) => !in_array($t['id'], $assigned_ids));
    }
    $display_name  = !empty($a['order_customer_name']) ? $a['order_customer_name'] : $a['full_name'];
    $display_phone = !empty($a['order_phone'])         ? $a['order_phone']         : $a['phone'];
?>

<div class="appt-card"
     data-appt-id="<?php echo $appt_id; ?>"
     data-search="<?php echo htmlspecialchars(strtolower($display_name.' '.$a['service_name'].' '.date('M j Y g:i a', strtotime($a['appointment_date']))).$_search_extras.$_search_session2); ?>"
     style="border-left:3.5px solid <?php echo $bdr; ?>;">

    <!-- ── CARD HEADER (always visible, click to expand) ─────────────────── -->
    <div class="appt-card-header" onclick="toggleApptCard(this)">
        <div style="min-width:0;flex:1;">
            <p class="appt-name">
                <?php echo htmlspecialchars($display_name); ?>
                <span style="background:<?php echo $bbg;?>;color:<?php echo $bfg;?>;padding:0.15rem 0.5rem;border-radius:20px;font-size:0.67rem;font-weight:700;vertical-align:middle;margin-left:0.35rem;"><?php echo $blabel; ?></span>
                <?php if ($is_two_session_card): ?><span style="background:rgba(217,70,239,0.1);color:#a21caf;padding:0.1rem 0.4rem;border-radius:20px;font-size:0.64rem;font-weight:700;border:1px solid #e9a4f1;margin-left:0.2rem;" title="Session 2 is nested below — placement follows Session 1's status">2-Session Package</span><?php endif; ?>
                <?php if ($_has_discount_h): ?><span style="background:#fffbeb;color:#b45309;padding:0.1rem 0.4rem;border-radius:20px;font-size:0.64rem;font-weight:700;border:1px solid #fcd34d;margin-left:0.2rem;" title="Customer requested <?php echo htmlspecialchars($_dlbl_h); ?> discount — verify ID/voucher at check-in"><?php echo htmlspecialchars($_dlbl_h); ?></span><?php endif; ?>
                <?php if (isset($conflict_appt_ids[$appt_id])): ?><span style="background:#fef3c7;color:#92400e;padding:0.1rem 0.4rem;border-radius:20px;font-size:0.64rem;font-weight:700;border:1px solid #fbbf24;margin-left:0.2rem;animation:pulse 2s infinite;">Conflict</span><?php endif; ?>
                <?php if (!empty($pm_row['booking_group'])): ?><span title="Booked together with other guests in the same visit" style="background:rgba(61,111,180,0.1);color:#3D6FB4;padding:0.1rem 0.4rem;border-radius:20px;font-size:0.64rem;font-weight:700;border:1px solid rgba(61,111,180,0.35);margin-left:0.2rem;">👥 Group</span><?php endif; ?>
                <?php if (floatval($a['advance_payment'] ?? 0) > 0): ?><span style="background:rgba(201,106,44,0.12);color:#C96A2C;padding:0.1rem 0.4rem;border-radius:20px;font-size:0.64rem;font-weight:700;margin-left:0.2rem;">Advance: ₱<?php echo number_format(floatval($a['advance_payment']), 2); ?></span><?php endif; ?>
                <?php if (!empty($a['has_therapist_conflict'])): $_cf_list = json_decode($a['therapist_conflict_details'] ?? '[]', true) ?: []; $_cf_tooltip = htmlspecialchars(implode("\n", array_map(function($_c){ return $_c['customer_name'] . ' — ' . $_c['service_name'] . ' at ' . date('g:i A', strtotime($_c['appointment_date'])); }, $_cf_list))); ?><span title="<?php echo $_cf_tooltip; ?>" style="display:inline-flex;align-items:center;gap:3px;padding:0.1rem 0.4rem;border-radius:20px;background:rgba(220,53,69,0.12);color:#dc3545;font-size:0.64rem;font-weight:600;margin-left:0.2rem;cursor:help;">Therapist Conflict</span><?php endif; ?>
            </p>
            <p class="appt-svc">
                <?php echo htmlspecialchars($a['service_name']) . htmlspecialchars($_duration_suffix); ?>
                <?php if ($is_multi_service_card): ?>
                    <span style="color:var(--gray);font-size:0.82em;"> + <?php echo count($extra_services); ?> more</span>
                    <span style="margin-left:0.3rem;background:rgba(13,110,253,0.1);color:#0d6efd;padding:0.08rem 0.45rem;border-radius:20px;font-size:0.63rem;font-weight:700;vertical-align:middle;">Multi-Service (<?php echo count($extra_services) + 1; ?>)</span>
                <?php endif; ?>
            </p>
            <p class="appt-time">
                <?php echo date('M j, g:i A', strtotime($a['appointment_date'])); ?>
                <?php if (!empty($assigned_therapists)): ?> &middot; <?php echo htmlspecialchars($assigned_therapists[0]['full_name']); ?><?php if (count($assigned_therapists) > 1): ?> +<?php echo count($assigned_therapists)-1; ?> more<?php endif; ?><?php endif; ?>
                <?php if ($needs_therapist): ?> &middot; <span style="color:#92400e;font-weight:700;">Needs therapist</span><?php endif; ?>
            </p>
        </div>
        <i class="appt-chev">▾</i>
    </div>

    <!-- ── CARD DETAIL (hidden until expanded) ───────────────────────────── -->
    <div class="appt-card-detail">

    <!-- Booking info & status badges -->
    <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;margin-bottom:1rem;">
        <div>
            <?php if ($is_multi_service_card): ?>
            <div style="font-size:0.68rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.45rem;">Services</div>
            <div style="display:flex;flex-direction:column;gap:0.28rem;margin-bottom:0.4rem;">
                <div style="font-size:0.88rem;font-weight:700;color:var(--gold);">
                    <?php echo htmlspecialchars($a['service_name']) . htmlspecialchars($_duration_suffix); ?>
                    <?php if (!empty($assigned_therapists[0]['full_name'])): ?><span style="font-size:0.74rem;color:var(--gray);font-weight:400;"> &middot; <?php echo htmlspecialchars($assigned_therapists[0]['full_name']); ?></span><?php endif; ?>
                    <span style="font-size:0.63rem;background:rgba(13,110,253,0.08);color:#0d6efd;padding:0.04rem 0.35rem;border-radius:20px;margin-left:0.2rem;font-weight:700;">Primary</span>
                </div>
                <?php foreach ($extra_services as $_ce_detail): ?>
                <div style="font-size:0.84rem;color:var(--brown);font-weight:600;">
                    <?php echo htmlspecialchars($_ce_detail['svc_name']); ?>
                    <?php if (!empty($_ce_detail['therapist_name'])): ?><span style="font-size:0.74rem;color:var(--gray);font-weight:400;"> &middot; <?php echo htmlspecialchars($_ce_detail['therapist_name']); ?></span><?php endif; ?>
                    <span style="font-size:0.63rem;background:rgba(25,135,84,0.08);color:#198754;padding:0.04rem 0.35rem;border-radius:20px;margin-left:0.2rem;font-weight:700;">Add-on</span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div style="font-size:1.05rem;font-weight:800;color:var(--gold);"><?php echo htmlspecialchars($a['service_name']) . htmlspecialchars($_duration_suffix); ?></div>
            <?php endif; ?>
            <div style="font-size:0.74rem;color:var(--gray);margin-top:0.18rem;">
                Booked <?php echo date('M d, Y — h:i A',strtotime($a['created_at'])); ?>
            </div>
        </div>
        <div style="display:flex;align-items:center;gap:0.5rem;flex-shrink:0;flex-wrap:wrap;">
            <?php if (isset($conflict_appt_ids[$appt_id])): ?>
            <span style="background:#fef3c7;color:#92400e;padding:0.2rem 0.75rem;border-radius:20px;font-size:0.72rem;font-weight:700;border:1px solid #fbbf24;animation:pulse 2s infinite;">Time Conflict</span>
            <?php endif; ?>
            <?php if ($needs_therapist): ?>
            <span style="background:#fff3cd;color:#664d03;padding:0.2rem 0.75rem;border-radius:20px;font-size:0.72rem;font-weight:700;border:1px solid #ffc107;">Assign <?php echo $people; ?> therapist<?php echo $people > 1 ? 's' : ''; ?> first</span>
            <?php elseif ($status==='pending' && $t_count > 0 && $t_count < $people): ?>
            <span style="background:#fff3cd;color:#664d03;padding:0.2rem 0.75rem;border-radius:20px;font-size:0.72rem;font-weight:700;border:1px solid #ffc107;"><?php echo $t_count; ?>/<?php echo $people; ?> therapists — need <?php echo $people - $t_count; ?> more</span>
            <?php elseif ($status==='pending' && $t_count>=$people): ?>
            <span style="background:#d1e7dd;color:#0a3622;padding:0.2rem 0.75rem;border-radius:20px;font-size:0.72rem;font-weight:700;">All <?php echo $people; ?> therapist<?php echo $people>1?'s':''; ?> assigned — Ready to approve</span>
            <?php endif; ?>
            <span style="background:<?php echo $bbg; ?>;color:<?php echo $bfg; ?>;padding:0.28rem 0.9rem;border-radius:20px;font-size:0.78rem;font-weight:700;"><?php echo $blabel; ?></span>
        </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(155px,1fr));gap:0.8rem 1.5rem;padding:1rem;background:var(--bg3);border-radius:10px;margin-bottom:1rem;border:1px solid var(--border2);">
        <div>
            <div style="font-size:0.68rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.22rem;">Customer</div>
            <div style="font-size:0.88rem;color:var(--brown);font-weight:600;"><?php echo htmlspecialchars($display_name); ?></div>
            <div style="font-size:0.74rem;color:var(--gray);"><?php echo htmlspecialchars($a['email']); ?></div>
            <?php if (!empty($display_phone)): ?>
            <div style="font-size:0.74rem;color:var(--brown);margin-top:0.1rem;">
                <a href="tel:<?php echo htmlspecialchars($display_phone); ?>"
                   style="color:var(--brown);text-decoration:none;font-weight:600;">
                    <?php echo htmlspecialchars($display_phone); ?>
                </a>
            </div>
            <?php endif; ?>
        </div>
        <div><div style="font-size:0.68rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.22rem;">Date</div><div style="font-size:0.88rem;color:var(--brown);font-weight:600;"><?php echo date('F d, Y',strtotime($a['appointment_date'])); ?></div><div style="font-size:0.74rem;color:var(--gray);"><?php echo date('h:i A',strtotime($a['appointment_date'])); ?></div></div>
        <div><div style="font-size:0.68rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.22rem;">People</div><div style="font-size:0.88rem;color:var(--brown);font-weight:600;"><?php echo $people; ?> person<?php echo $people>1?'s':''; ?></div></div>
        <div><div style="font-size:0.68rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.22rem;">Duration</div><div style="font-size:0.88rem;color:var(--brown);font-weight:600;"><?php echo $a['session_time']; ?> mins</div></div>
        <?php
        // ── Pricing breakdown ─────────────────────────────────────────────────
        $_orig_price    = floatval($pm_row['total_amount'] ?: $a['service_price']);
        $_disc_type     = $pm_row['discount_type']   ?? 'none';
        $_disc_amt      = floatval($pm_row['discount_amount'] ?? 0);
        $_final_amt     = floatval($pm_row['final_amount']   ?? 0);
        $_has_discount  = ($_disc_type !== 'none' && $_disc_type !== '');
        // If final_amount not yet set (pending approval) show full price
        $_show_final    = $_has_discount && $_disc_amt > 0;

        $_disc_labels = [
            'senior'  => 'Senior (20%)',
            'pwd'     => 'PWD (20%)',
            'voucher' => 'Voucher',
            'employee'=> 'Employee',
        ];
        $_dlbl = $_disc_labels[$_disc_type] ?? ucfirst($_disc_type);
        ?>
        <div>
            <div style="font-size:0.68rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.22rem;">
                Price<?php if ($is_two_session_card): ?> <span style="color:#a21caf;">— 2-Session Package Total</span><?php endif; ?>
            </div>
            <?php
            // NOTE: for a 2-session card, $_orig_price/$_final_amt below already reflect the
            // FULL combined package total — Session 1 + Session 2 share one order, and Step 3
            // stores orders.total_amount as the combined figure by construction. Nothing to
            // recompute here; this block only adds the label above so it reads as a package
            // price rather than a normal single-session price.
            ?>
            <?php if ($_has_discount): ?>
                <?php if ($_show_final): ?>
                <!-- Has discount with known amount -->
                <div style="font-size:0.78rem;color:var(--gray);text-decoration:line-through;line-height:1.3;">
                    ₱<?php echo number_format($_orig_price, 2); ?>
                </div>
                <div style="font-size:1rem;color:var(--green);font-weight:800;line-height:1.3;">
                    ₱<?php echo number_format($_final_amt, 2); ?>
                </div>
                <span style="display:inline-flex;align-items:center;gap:0.2rem;margin-top:0.2rem;
                             font-size:0.68rem;font-weight:700;padding:0.1rem 0.5rem;
                             border-radius:20px;background:#fef3c7;color:#92400e;border:1px solid #fde68a;">
                    <?php echo '−₱' . number_format($_disc_amt, 2); ?>
                </span>
                <?php else: ?>
                <!-- Discount type declared but amount not yet applied (pending onsite confirmation) -->
                <div style="font-size:0.88rem;color:var(--gold);font-weight:700;line-height:1.3;">
                    ₱<?php echo number_format($_orig_price, 2); ?>
                </div>
                <span style="display:inline-flex;align-items:center;gap:0.2rem;margin-top:0.2rem;
                             font-size:0.68rem;font-weight:700;padding:0.1rem 0.5rem;
                             border-radius:20px;background:#fef3c7;color:#92400e;border:1px solid #fde68a;">
                    <?php echo $_dlbl; ?> — TBD
                </span>
                <?php endif; ?>
            <?php else: ?>
                <!-- No discount -->
                <div style="font-size:0.88rem;color:var(--gold);font-weight:700;">
                    ₱<?php echo number_format($_orig_price, 2); ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
        // Resolve the actual payment method label for display
        $_raw_method  = $pm_row['payment_method']  ?? 'onsite';
        $_raw_pm      = $pm_row['paymongo_method']  ?? null;
        $_pay_status  = $pm_row['payment_status']   ?? 'unpaid';

        // If paid via PayMongo, the actual method (gcash/maya/card) is in paymongo_method
        $_display_method = $_raw_pm ?: $_raw_method;

        $_method_labels = [
            'cash'       => 'Cash',
            'gcash'      => 'GCash',
            'maya'       => 'Maya',
            'bpi_debit'  => 'BPI Debit',
            'bpi_credit' => 'BPI Credit',
            'qrph'       => 'QRPH',
            'bank'       => 'Bank Transfer',
            'card'       => 'Card',
            'swiper'     => 'Swiper',
            'online'     => 'Online',
            'onsite'     => 'Onsite',
        ];
        $_mlbl = $_method_labels[$_display_method] ?? ucfirst($_display_method);

        $_channel_label = ($_raw_method === 'online') ? 'Online' : 'Onsite';
        $_channel_color = ($_raw_method === 'online') ? '#0070f3' : '#3B2A1A';

        $_status_map = [
            'paid'            => ['Paid',            '#0a3622','#d1e7dd'],
            'unpaid'          => ['Unpaid',           '#664d03','#fff3cd'],
            'pending_payment' => ['Awaiting Payment', '#084298','#cfe2ff'],
            'refunded'        => ['Refunded',         '#842029','#f8d7da'],
        ];
        [$_slbl, $_sfg, $_sbg] = $_status_map[$_pay_status] ?? [ucfirst($_pay_status), '#555', '#eee'];
        ?>
        <div>
            <div style="font-size:0.68rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.22rem;">Payment</div>
            <!-- Channel: Onsite / Online -->
            <div style="font-size:0.72rem;font-weight:600;color:<?php echo $_channel_color; ?>;margin-bottom:0.18rem;"><?php echo $_channel_label; ?></div>
            <!-- Specific method -->
            <div style="font-size:0.88rem;color:var(--brown);font-weight:700;"><?php echo $_mlbl; ?></div>
            <!-- Payment status badge -->
            <span style="display:inline-block;margin-top:0.22rem;font-size:0.68rem;font-weight:700;
                         padding:0.1rem 0.5rem;border-radius:20px;
                         background:<?php echo $_sbg; ?>;color:<?php echo $_sfg; ?>;">
                <?php echo $_slbl; ?>
            </span>
        </div>
        <div><div style="font-size:0.68rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.22rem;">Type</div><div style="font-size:0.88rem;color:var(--brown);font-weight:600;"><?php echo $a['service_type']==='home'?'Home':'On-site'; ?></div><?php if($a['service_type']==='home'&&!empty($a['home_address'])): ?><div style="font-size:0.74rem;color:var(--gray);"><?php echo htmlspecialchars($a['home_address']); ?></div><?php endif; ?></div>
    </div>

    <!-- ══ THERAPIST SECTION ══════════════════════════════════════════════ -->
    <?php if (in_array($status,['pending','assigned','approved'])): ?>
    <?php
    // Build slot-keyed map from already-fetched $assigned_therapists (now has person_slot)
    $slot_therapist_map = [];
    foreach ($assigned_therapists as $_sm_at) {
        $slot_therapist_map[(int)($_sm_at['person_slot'] ?? 0)] = $_sm_at;
    }

    // Qualified therapist list for empty-slot dropdowns (only needed when editable)
    $inline_therapists_slot = [];
    $inline_date_esc = '';
    if (in_array($status, ['pending', 'assigned'])) {
        $inline_date_esc = $conn->real_escape_string($a['appointment_date']);
        $inline_svc_id   = (int)$a['service_id'];
        $_itr = $conn->query("
            SELECT t.id, t.full_name, IFNULL(t.specialties,'General') AS specialties,
                (SELECT COUNT(*) FROM therapist_specialty_services
                 WHERE therapist_id=t.id AND service_id={$inline_svc_id}) +
                (SELECT COUNT(*) FROM therapist_specialties ts2
                 JOIN services s2 ON s2.category_id=ts2.category_id
                 WHERE ts2.therapist_id=t.id AND s2.id={$inline_svc_id}) AS has_specialty,
                (SELECT COUNT(*) FROM therapist_attendance ta
                 WHERE ta.therapist_id=t.id
                   AND ta.duty_date=DATE('{$inline_date_esc}')
                   AND ta.time_out IS NULL) AS on_duty
            FROM therapists t
            ORDER BY has_specialty DESC, t.full_name ASC
        ");
        $inline_therapists_slot = $_itr ? $_itr->fetch_all(MYSQLI_ASSOC) : [];
    }
    ?>
    <div style="background:var(--bg3);border:1px solid var(--border2);border-radius:10px;padding:1rem 1.1rem;margin-bottom:1rem;">
        <div style="font-size:0.78rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.75rem;display:flex;align-items:center;justify-content:space-between;">
            <span>Therapist Assignment
                <span data-filled-counter data-total-required="<?php echo $people; ?>"
                      style="font-weight:400;color:<?php echo $t_count>=$people?'var(--green)':'var(--gold)'; ?>;">
                    — <?php echo $t_count; ?>/<?php echo $people; ?> filled
                </span>
            </span>
            <?php if ($t_count < $people && in_array($status,['pending','assigned'])): ?>
            <span style="font-size:0.7rem;background:#fff3cd;color:#664d03;padding:0.15rem 0.5rem;border-radius:20px;font-weight:700;">
                <?php echo $status==='assigned'?'Edit assignment':'Required before approving'; ?>
            </span>
            <?php elseif ($t_count >= $people && $status === 'assigned'): ?>
            <span style="font-size:0.7rem;background:#d1fae5;color:#065f46;padding:0.15rem 0.5rem;border-radius:20px;font-weight:700;">✓ All covered</span>
            <?php endif; ?>
        </div>

        <!-- Per-slot rows: always-visible dropdown (pending/assigned) or read-only chip (approved) -->
        <div style="display:flex;flex-direction:column;gap:0.45rem;margin-bottom:0.65rem;">
        <?php for ($p = 1; $p <= $people; $p++):
            $_st = $slot_therapist_map[$p] ?? null;
        ?>
            <div class="therapist-slot-row" data-person-slot="<?php echo $p; ?>"
                 style="display:flex;align-items:center;gap:0.5rem;">
                <?php if (in_array($status, ['pending', 'assigned'])): ?>
                <span style="font-size:0.78rem;font-weight:600;color:var(--gray);white-space:nowrap;">Person <?php echo $p; ?></span>
                <select data-person-slot="<?php echo $p; ?>"
                        onchange="autoSaveSlot(this)"
                        style="flex:1;padding:0.4rem 0.6rem;border:1px solid #c8a46e;border-radius:7px;background:#fff;color:#1a1a1a;font-size:0.82rem;">
                    <option value="" style="color:#1a1a1a;">— Select therapist —</option>
                    <option value="__any__" style="color:#1a1a1a;font-weight:600;"
                            <?php echo (array_key_exists($p, $_raw_slot_tid) && $_raw_slot_tid[$p] === null) ? 'selected' : ''; ?>>
                        — Any Available —
                    </option>
                    <?php foreach ($inline_therapists_slot as $_topt):
                        $_is_current = (!empty($_st) && (int)$_st['therapist_id'] === (int)$_topt['id']);
                        if ($_topt['has_specialty'] <= 0 && !$_is_current) continue;
                        $_lbl = htmlspecialchars($_topt['full_name']);
                        if (!$_topt['on_duty']) $_lbl .= ' — Off duty';
                        if ($_topt['has_specialty'] <= 0) $_lbl .= ' No longer qualified';
                        $_selected = $_is_current;
                    ?>
                    <option value="<?php echo $_topt['id']; ?>" <?php echo $_selected ? 'selected' : ''; ?>>
                        <?php echo $_lbl; ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <span class="slot-saved-indicator" style="font-size:0.72rem;color:#2d8a4e;font-weight:600;min-width:4rem;"></span>
                <?php else: ?>
                <?php if (!empty($_st)): ?>
                <div style="display:flex;align-items:center;gap:0.55rem;padding:0.5rem 0.75rem;background:var(--bg2);border-radius:8px;border:1px solid var(--border);width:100%;">
                    <div style="width:30px;height:30px;border-radius:50%;flex-shrink:0;background:linear-gradient(135deg,var(--gold),var(--rust));display:flex;align-items:center;justify-content:center;font-weight:700;color:#fff;font-size:0.82rem;"><?php echo strtoupper(substr($_st['full_name'],0,1)); ?></div>
                    <div>
                        <div style="font-size:0.85rem;font-weight:600;color:var(--brown);"><?php echo htmlspecialchars($_st['full_name']); ?></div>
                        <div style="font-size:0.7rem;color:var(--gray);"><?php echo htmlspecialchars($_st['specialties']?:'General'); ?><?php if($_st['notes']): ?>&nbsp;·&nbsp; <?php echo htmlspecialchars($_st['notes']); ?><?php endif; ?></div>
                    </div>
                </div>
                <?php else: ?>
                <span style="font-size:0.82rem;color:var(--gray);font-style:italic;">— Unassigned —</span>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endfor; ?>
        </div>

        <?php
        // Preferred therapist notice
        $pref_th_name = null;
        if (!empty($a['preferred_therapist_id'])) {
            $pref_stmt = $conn->prepare("SELECT full_name FROM therapists WHERE id = ? LIMIT 1");
            $pref_stmt->bind_param("i", $a['preferred_therapist_id']);
            $pref_stmt->execute();
            $pref_row = $pref_stmt->get_result()->fetch_assoc();
            $pref_stmt->close();
            $pref_th_name = $pref_row['full_name'] ?? null;
        }
        ?>
        <?php if ($pref_th_name): ?>
        <div style="margin-top:0.5rem;padding:0.6rem 0.9rem;background:#fefce8;border:1px solid #fde68a;
                    border-radius:9px;font-size:0.8rem;color:#78350f;">
            Customer's preferred therapist: <strong><?php echo htmlspecialchars($pref_th_name); ?></strong>
        </div>
        <?php endif; ?>

        <?php if (in_array($status, ['pending', 'assigned'])): ?>
        <div style="margin-top:0.65rem;">
            <a href="assign_therapist.php?appt_id=<?php echo $appt_id; ?>"
               style="display:block;font-size:0.72rem;color:var(--gold);text-align:center;text-decoration:none;">
                ↗ Advanced assignment (separate page)
            </a>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- ══ SESSION-COUNT PACKAGE ═════════════════════════════════════════════
         Only for appointments booked through a session_count > 1 duration
         variant. Session 1 already lives on this card's own row/status above
         (identical to any ordinary appointment); this panel tracks Sessions
         1..N's individual progress. Never shown for is_two_session cards or
         ordinary bookings. -->
    <?php if ($is_session_pkg_card): ?>
    <div style="background:var(--bg3);border:1px solid var(--border2);border-radius:10px;padding:1rem 1.1rem;margin-bottom:1rem;">
        <?php
        $_pkg_total    = count($_pkg_sessions);
        $_pkg_done     = count(array_filter($_pkg_sessions, fn($s) => $s['status'] === 'completed'));
        $_pkg_next_idx = null;
        foreach ($_pkg_sessions as $_pi => $_ps) { if ($_ps['status'] !== 'completed') { $_pkg_next_idx = $_pi; break; } }
        $_pkg_default_tid = $_pkg_sessions[0]['therapist_id'] ?? null;
        $_pkg_qualified   = $get_qualified((int)$a['service_id']);
        // Sessions can only be checked in / completed once the customer has
        // actually been checked in for the appointment itself (top-level
        // status 'approved'). Before that, this is planning-only.
        $_pkg_appt_checked_in = ($status === 'approved');
        ?>
        <div style="font-size:0.78rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.75rem;">
            Session Package — <?php echo $_pkg_done; ?>/<?php echo $_pkg_total; ?> sessions completed
        </div>
        <?php if (!$_pkg_appt_checked_in): ?>
        <div style="font-size:0.75rem;color:#92400e;background:#fef9f0;border:1px solid #fcd34d;border-radius:8px;padding:0.5rem 0.7rem;margin-bottom:0.75rem;">
            Check in the appointment itself (below) before any session can be checked in or completed.
        </div>
        <?php endif; ?>
        <div style="display:flex;flex-direction:column;gap:0.6rem;">
        <?php foreach ($_pkg_sessions as $_pi => $_ps):
            $_pkg_prev_done  = ($_pi === 0) || ($_pkg_sessions[$_pi - 1]['status'] === 'completed');
            $_pkg_can_checkin = $_pkg_appt_checked_in && $_pkg_prev_done;
            $_is_next = ($_pi === $_pkg_next_idx);
            $_sess_therapist_name = null;
            if (!empty($_ps['therapist_id'])) {
                $_thn = $conn->prepare("SELECT full_name FROM therapists WHERE id=? LIMIT 1");
                $_thn->bind_param("i", $_ps['therapist_id']); $_thn->execute();
                $_sess_therapist_name = $_thn->get_result()->fetch_assoc()['full_name'] ?? null; $_thn->close();
            }
            $_status_style = match($_ps['status']) {
                'completed'  => 'background:#D1FAE5;color:#065F46;',
                'checked_in' => 'background:#cfe2ff;color:#084298;',
                'scheduled'  => 'background:#FEF3C7;color:#92400E;',
                default      => 'background:#F3F4F6;color:#374151;',
            };
        ?>
            <div style="padding:0.65rem 0.85rem;background:var(--bg2);border-radius:8px;border:1.5px solid <?php echo $_is_next ? 'var(--gold)' : 'var(--border)'; ?>;">
                <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.5rem;margin-bottom:0.4rem;">
                    <span style="font-size:0.85rem;font-weight:700;color:var(--brown);">
                        Session <?php echo (int)$_ps['session_number']; ?> of <?php echo $_pkg_total; ?>
                        <?php if ($_is_next): ?><span style="font-size:0.65rem;background:var(--gold);color:#fff;padding:0.1rem 0.45rem;border-radius:20px;margin-left:0.4rem;">NEXT</span><?php endif; ?>
                    </span>
                    <span style="font-size:0.7rem;font-weight:700;padding:0.12rem 0.5rem;border-radius:20px;<?php echo $_status_style; ?>">
                        <?php echo ucfirst(str_replace('_', ' ', $_ps['status'])); ?>
                    </span>
                </div>

                <?php if ($_ps['status'] === 'completed'): ?>
                <div style="font-size:0.78rem;color:var(--gray);">
                    <?php echo $_ps['session_date'] ? date('M j, Y g:i A', strtotime($_ps['session_date'])) : '—'; ?>
                    <?php if ($_sess_therapist_name): ?> · <?php echo htmlspecialchars($_sess_therapist_name); ?><?php endif; ?>
                    · Commission: ₱<?php echo number_format(floatval($_ps['commission']), 2); ?>
                    · Completed by <?php echo htmlspecialchars($_ps['completed_by_name'] ?? '—'); ?><?php if ($_ps['completed_at']): ?> on <?php echo date('M j, g:i A', strtotime($_ps['completed_at'])); ?><?php endif; ?>
                </div>

                <?php elseif ($_ps['status'] === 'not_scheduled'): ?>
                <form method="POST" style="display:flex;flex-wrap:wrap;gap:0.5rem;align-items:end;">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="assign_session">
                    <input type="hidden" name="appt_id" value="<?php echo $appt_id; ?>">
                    <input type="hidden" name="session_id" value="<?php echo $_ps['id']; ?>">
                    <div>
                        <label style="font-size:0.7rem;color:var(--gray);display:block;margin-bottom:2px;">Date &amp; Time</label>
                        <input type="datetime-local" name="session_date" required
                               style="padding:0.35rem 0.5rem;border:1px solid var(--border2);border-radius:6px;background:#fff;color:#1a1a1a;font-size:0.78rem;">
                    </div>
                    <div>
                        <label style="font-size:0.7rem;color:var(--gray);display:block;margin-bottom:2px;">Therapist</label>
                        <select name="session_therapist_id" style="padding:0.35rem 0.5rem;border:1px solid var(--border2);border-radius:6px;background:#fff;color:#1a1a1a;font-size:0.78rem;">
                            <option value="">— Unassigned —</option>
                            <?php foreach ($_pkg_qualified as $_qt): ?>
                            <option value="<?php echo (int)$_qt['id']; ?>" <?php echo ((int)$_qt['id'] === (int)$_pkg_default_tid) ? 'selected' : ''; ?>><?php echo htmlspecialchars($_qt['full_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm">Assign Date &amp; Therapist</button>
                </form>
                <div style="margin-top:0.4rem;display:flex;align-items:center;gap:0.5rem;">
                    <button type="button" class="btn btn-primary btn-sm" disabled title="Check in first" style="opacity:0.5;cursor:not-allowed;">Complete Session</button>
                    <span style="font-size:0.72rem;color:var(--gray);font-style:italic;">Check in first</span>
                </div>

                <?php elseif ($_ps['status'] === 'scheduled'): ?>
                <div style="font-size:0.78rem;color:var(--gray);margin-bottom:0.5rem;">
                    <?php echo $_ps['session_date'] ? date('M j, Y g:i A', strtotime($_ps['session_date'])) : '—'; ?>
                    <?php if ($_sess_therapist_name): ?> · <?php echo htmlspecialchars($_sess_therapist_name); ?><?php else: ?> · <span style="font-style:italic;">Unassigned therapist</span><?php endif; ?>
                </div>
                <div style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;">
                    <?php if ($_pi === 0): ?>
                    <span style="font-size:0.72rem;color:var(--gray);font-style:italic;">Checked in together with the appointment — use the main Check In button below.</span>
                    <?php elseif ($_pkg_can_checkin): ?>
                    <form method="POST" style="margin:0;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="checkin_session">
                        <input type="hidden" name="appt_id" value="<?php echo $appt_id; ?>">
                        <input type="hidden" name="session_id" value="<?php echo $_ps['id']; ?>">
                        <button type="submit" class="btn btn-success btn-sm">Check In</button>
                    </form>
                    <?php else: ?>
                    <button type="button" class="btn btn-success btn-sm" disabled
                            title="<?php echo !$_pkg_appt_checked_in ? 'Check in the appointment first' : 'Complete Session ' . ((int)$_ps['session_number'] - 1) . ' first'; ?>"
                            style="opacity:0.5;cursor:not-allowed;">Check In</button>
                    <span style="font-size:0.72rem;color:var(--gray);font-style:italic;">
                        <?php echo !$_pkg_appt_checked_in ? 'Check in the appointment first' : 'Session ' . ((int)$_ps['session_number'] - 1) . ' must be completed first'; ?>
                    </span>
                    <?php endif; ?>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="toggleSessionReassign(<?php echo $_ps['id']; ?>)">Edit</button>
                </div>
                <div style="margin-top:0.4rem;display:flex;align-items:center;gap:0.5rem;">
                    <button type="button" class="btn btn-primary btn-sm" disabled title="Check in first" style="opacity:0.5;cursor:not-allowed;">Complete Session</button>
                    <span style="font-size:0.72rem;color:var(--gray);font-style:italic;">Check in first</span>
                </div>
                <div id="session-reassign-<?php echo $_ps['id']; ?>" style="display:none;margin-top:0.5rem;">
                    <form method="POST" style="display:flex;flex-wrap:wrap;gap:0.5rem;align-items:end;">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="assign_session">
                        <input type="hidden" name="appt_id" value="<?php echo $appt_id; ?>">
                        <input type="hidden" name="session_id" value="<?php echo $_ps['id']; ?>">
                        <div>
                            <label style="font-size:0.7rem;color:var(--gray);display:block;margin-bottom:2px;">Date &amp; Time</label>
                            <input type="datetime-local" name="session_date" required
                                   value="<?php echo $_ps['session_date'] ? date('Y-m-d\TH:i', strtotime($_ps['session_date'])) : ''; ?>"
                                   style="padding:0.35rem 0.5rem;border:1px solid var(--border2);border-radius:6px;background:#fff;color:#1a1a1a;font-size:0.78rem;">
                        </div>
                        <div>
                            <label style="font-size:0.7rem;color:var(--gray);display:block;margin-bottom:2px;">Therapist</label>
                            <select name="session_therapist_id" style="padding:0.35rem 0.5rem;border:1px solid var(--border2);border-radius:6px;background:#fff;color:#1a1a1a;font-size:0.78rem;">
                                <option value="">— Unassigned —</option>
                                <?php foreach ($_pkg_qualified as $_qt): ?>
                                <option value="<?php echo (int)$_qt['id']; ?>" <?php echo ((int)$_qt['id'] === (int)$_ps['therapist_id']) ? 'selected' : ''; ?>><?php echo htmlspecialchars($_qt['full_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">Save</button>
                    </form>
                </div>

                <?php elseif ($_ps['status'] === 'checked_in'): ?>
                <div style="font-size:0.78rem;color:var(--gray);margin-bottom:0.5rem;">
                    <?php echo $_ps['session_date'] ? date('M j, Y g:i A', strtotime($_ps['session_date'])) : '—'; ?>
                    <?php if ($_sess_therapist_name): ?> · <?php echo htmlspecialchars($_sess_therapist_name); ?><?php endif; ?>
                    <?php if ($_ps['checked_in_at']): ?> · Checked in <?php echo date('g:i A', strtotime($_ps['checked_in_at'])); ?><?php endif; ?>
                </div>
                <?php if (empty($_ps['therapist_id'])): ?>
                <div style="display:flex;align-items:center;gap:0.5rem;">
                    <button type="button" class="btn btn-primary btn-sm" disabled title="Assign a specific therapist first" style="opacity:0.5;cursor:not-allowed;">Complete Session</button>
                    <span style="font-size:0.72rem;color:var(--gray);font-style:italic;">Assign a specific therapist first</span>
                </div>
                <?php else: ?>
                <form method="POST" style="margin:0;display:flex;align-items:center;gap:0.4rem;">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="complete_session">
                    <input type="hidden" name="appt_id" value="<?php echo $appt_id; ?>">
                    <input type="hidden" name="session_id" value="<?php echo $_ps['id']; ?>">
                    <?php if (is_cashier()): ?>
                    <input type="password" name="pin" maxlength="4" placeholder="PIN" required
                           style="width:70px;padding:0.3rem 0.4rem;border:1px solid var(--border2);border-radius:6px;font-size:0.78rem;letter-spacing:0.2em;text-align:center;">
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary btn-sm">Complete Session</button>
                </form>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        </div>
    </div>
    <script>
    function toggleSessionReassign(sid) {
        var el = document.getElementById('session-reassign-' + sid);
        if (el) el.style.display = (el.style.display === 'none' || !el.style.display) ? '' : 'none';
    }
    </script>
    <?php endif; ?>

    <?php if (in_array($status, ['completed','declined']) && !empty($assigned_therapists)): ?>
    <div style="margin-bottom:1rem;padding:0.85rem 1rem;background:var(--bg3);border-radius:10px;border:1px solid var(--border2);">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:1rem;flex-wrap:wrap;">
            <!-- Therapists -->
            <div style="flex:1;min-width:0;">
                <div style="font-size:0.78rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.75rem;">
                    Therapist<?php echo count($assigned_therapists)>1?'s':''; ?>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:0.5rem;">
                <?php foreach ($assigned_therapists as $at): ?>
                    <div style="display:flex;align-items:center;gap:0.55rem;padding:0.45rem 0.75rem;background:var(--bg2);border-radius:8px;border:1px solid var(--border);">
                        <div style="width:26px;height:26px;border-radius:50%;flex-shrink:0;background:linear-gradient(135deg,var(--gold),var(--rust));display:flex;align-items:center;justify-content:center;font-weight:700;color:#fff;font-size:0.78rem;"><?php echo strtoupper(substr($at['full_name'],0,1)); ?></div>
                        <span style="font-size:0.85rem;font-weight:600;color:var(--brown);"><?php echo htmlspecialchars($at['full_name']); ?></span>
                        <?php if ($at['notes']): ?><span style="font-size:0.7rem;color:var(--gray);">— <?php echo htmlspecialchars($at['notes']); ?></span><?php endif; ?>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>


    <!-- ══ EXTRA SERVICES ════════════════════════════════════════════════ -->
    <?php if (in_array($status, ['pending','approved','assigned','completed'])): ?>
    <div style="margin-bottom:1rem;">
        <?php if (!empty($extra_services)): ?>
        <div style="background:var(--bg3);border:1px solid var(--border2);border-radius:10px;padding:0.85rem 1rem;margin-bottom:0.6rem;">
            <div style="font-size:0.75rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.65rem;">Extra Services (<?php echo count($extra_services); ?>)</div>
            <?php $extra_total = 0; foreach ($extra_services as $es): $extra_total += floatval($es['charged_price']); ?>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:0.75rem;padding:0.5rem 0.6rem;margin-bottom:0.3rem;background:var(--bg2);border-radius:8px;border:1px solid var(--border);flex-wrap:wrap;">
                <div style="display:flex;align-items:center;gap:0.55rem;flex:1;min-width:0;">
                    <div style="width:28px;height:28px;border-radius:8px;flex-shrink:0;background:linear-gradient(135deg,#0d6efd22,#0d6efd44);display:flex;align-items:center;justify-content:center;font-size:0.75rem;"></div>
                    <div style="min-width:0;">
                        <div style="font-size:0.85rem;font-weight:600;color:var(--brown);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">
                            <?php echo htmlspecialchars($es['svc_name']); ?>
                        </div>
                        <?php if ((int)($es['total_sessions'] ?? 1) > 1): ?>
                        <div style="display:flex;align-items:center;gap:0.3rem;flex-wrap:wrap;margin-top:0.15rem;">
                            <span style="font-size:0.72rem;font-weight:400;color:var(--gray);">Session <?php echo (int)$es['session_number']; ?> of <?php echo (int)$es['total_sessions']; ?></span>
                            <?php if ($es['session_status'] === 'completed'): ?>
                            <span style="font-size:0.63rem;background:rgba(45,138,78,0.12);color:#2d8a4e;padding:0.05rem 0.4rem;border-radius:20px;border:1px solid rgba(45,138,78,0.25);white-space:nowrap;">✓ Done</span>
                            <?php else: ?>
                            <span style="font-size:0.63rem;background:rgba(201,106,44,0.1);color:var(--gold);padding:0.05rem 0.4rem;border-radius:20px;border:1px solid rgba(201,106,44,0.25);white-space:nowrap;">Pending</span>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <div style="font-size:0.7rem;color:var(--gray);">
                        <?php echo htmlspecialchars($es['person_label']); ?>
                        &nbsp;·&nbsp; <?php echo ucfirst($es['payment_method']); ?>
                        <?php if (!empty($es['commission']) && floatval($es['commission']) > 0): ?> &nbsp;·&nbsp; Comm: <strong>₱<?php echo number_format(floatval($es['commission']), 2); ?></strong><?php endif; ?>
                        <?php if ($es['notes']): ?> &nbsp;·&nbsp; <?php echo htmlspecialchars($es['notes']); ?><?php endif; ?>
                        </div>
                        <?php if (in_array($status, ['pending', 'assigned'])): ?>
                        <?php
                        $_es_svc_id = (int)$es['service_id'];
                        $_es_date_esc = $conn->real_escape_string($a['appointment_date']);
                        $_es_th_res = $conn->query("
                            SELECT t.id, t.full_name,
                                (SELECT COUNT(*) FROM therapist_specialty_services
                                 WHERE therapist_id=t.id AND service_id={$_es_svc_id}) +
                                (SELECT COUNT(*) FROM therapist_specialties ts2
                                 JOIN services s2 ON s2.category_id=ts2.category_id
                                 WHERE ts2.therapist_id=t.id AND s2.id={$_es_svc_id}) AS has_specialty,
                                (SELECT COUNT(*) FROM therapist_attendance ta
                                 WHERE ta.therapist_id=t.id
                                   AND ta.duty_date=DATE('{$_es_date_esc}')
                                   AND ta.time_out IS NULL) AS on_duty
                            FROM therapists t
                            ORDER BY has_specialty DESC, t.full_name ASC
                        ");
                        $_es_therapists = $_es_th_res ? $_es_th_res->fetch_all(MYSQLI_ASSOC) : [];
                        ?>
                        <div style="margin-top:0.3rem;">
                            <select name="therapist_id" required data-extra-therapist-select
                                    data-aes-id="<?php echo $es['id']; ?>"
                                    data-appt-id="<?php echo $appt_id; ?>"
                                    onchange="autoSaveExtraSlot(this)"
                                    style="width:100%;padding:0.35rem 0.55rem;border:1px solid #c8a46e;border-radius:7px;background:#fff;color:#1a1a1a;font-size:0.78rem;">
                                <option value="" style="color:#1a1a1a;">— Select therapist —</option>
                                <option value="__any__" style="color:#1a1a1a;font-weight:600;"
                                        <?php echo ($es['therapist_id'] === null) ? 'selected' : ''; ?>>
                                    — Any Available —
                                </option>
                                <?php foreach ($_es_therapists as $_est):
                                    $_est_is_current = ($es['therapist_id'] !== null && (int)$_est['id'] === (int)$es['therapist_id']);
                                    if ($_est['has_specialty'] <= 0 && !$_est_is_current) continue;
                                    $_est_sel = $_est_is_current ? 'selected' : '';
                                    $_est_lbl = htmlspecialchars($_est['full_name']);
                                    if (!$_est['on_duty']) $_est_lbl .= ' — Off duty';
                                    if ($_est['has_specialty'] <= 0) $_est_lbl .= ' No longer qualified';
                                ?>
                                <option value="<?php echo $_est['id']; ?>" <?php echo $_est_sel; ?>><?php echo $_est_lbl; ?></option>
                                <?php endforeach; ?>
                            </select>
                            <span class="slot-saved-indicator" style="font-size:0.72rem;color:#2d8a4e;font-weight:600;min-height:1em;display:block;"></span>
                        </div>
                        <?php elseif (!empty($es['therapist_name'])): ?>
                        <div style="font-size:0.72rem;color:var(--gray);margin-top:0.15rem;"><?php echo htmlspecialchars($es['therapist_name']); ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <div style="display:flex;align-items:center;gap:0.5rem;flex-shrink:0;">
                    <span style="font-weight:700;color:var(--gold);font-size:0.9rem;">₱<?php echo number_format($es['charged_price'],2); ?></span>
                    <?php if ((int)($es['total_sessions'] ?? 1) > 1 && $es['session_status'] === 'pending'): ?>
                    <button type="button" onclick="completeExtraSession(<?php echo (int)$appt_id; ?>, <?php echo (int)$es['id']; ?>, this)"
                            style="font-size:0.68rem;padding:0.2rem 0.55rem;background:rgba(45,138,78,0.12);color:#2d8a4e;border-radius:5px;border:1px solid rgba(45,138,78,0.25);font-weight:700;cursor:pointer;">
                        Mark Session Complete
                    </button>
                    <?php endif; ?>
                    <?php if (in_array($status,['approved','assigned'])): ?>
                    <a href="appointments.php?remove_extra=<?php echo $es['id']; ?>&filter=<?php echo $filter; ?>"
                       onclick="var _h=this.href;event.preventDefault();uiConfirm('Remove this extra service?').then(ok=>{if(ok)window.location.href=_h;})"
                       style="font-size:0.68rem;padding:0.15rem 0.45rem;background:rgba(220,53,69,0.12);color:#ff6b7a;border-radius:5px;text-decoration:none;border:1px solid rgba(220,53,69,0.2);">✕</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
            <div style="text-align:right;font-size:0.78rem;color:var(--gray);padding-top:0.5rem;border-top:1px solid var(--border2);margin-top:0.3rem;">Extra services total: <strong style="color:var(--gold);">₱<?php echo number_format($extra_total,2); ?></strong></div>
        </div>
        <?php endif; ?>

        <?php if (in_array($status, ['approved', 'assigned'])): ?>
        <button type="button" onclick="openExtraServiceModal(<?php echo $appt_id; ?>, <?php echo (int)$people; ?>)"
                style="padding:0.38rem 0.9rem;border-radius:7px;border:1.5px dashed var(--gold);background:rgba(201,106,44,0.06);color:var(--gold);font-size:0.82rem;font-weight:700;cursor:pointer;transition:all .15s;"
                onmouseover="this.style.background='rgba(201,106,44,0.12)'"
                onmouseout="this.style.background='rgba(201,106,44,0.06)'">
            Add Service
        </button>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php
    // Slotting and Rotation — a pending, walk-in-sourced appointment with no
    // resource yet must have one assigned before it can be approved. Online-sourced
    // ones are auto-assigned silently server-side at approve_pending time instead,
    // so no picker is shown for them here.
    $_slot_needs_picker = ($status === 'pending' && empty($a['resource_id']) && (int)$a['user_id'] === $_slotting_walkin_customer_id);
    if ($_slot_needs_picker):
        $rp_prefix     = 'res' . $appt_id;
        $rp_field_name = 'resource_id_' . $appt_id;
        $rp_required   = true;
    ?>
    <div style="margin-bottom:0.75rem;padding:0.75rem;background:var(--bg3);border-radius:10px;border:1px solid var(--border2);">
        <?php include __DIR__ . '/_resource_picker.php'; ?>
    </div>
    <script>
    rpInit('<?php echo $rp_prefix; ?>',
           <?php echo json_encode(suggest_resource_type_for_service((int)$a['service_id'])); ?>, 0);
    rpSetWindow('<?php echo $rp_prefix; ?>',
                <?php echo json_encode($a['appointment_date']); ?>,
                <?php echo (int)($a['duration_minutes'] ?: $a['session_time'] ?: 60); ?>);
    </script>
    <?php endif; ?>

    <!-- ══ ACTION BUTTONS ═════════════════════════════════════════════════ -->
    <div style="display:flex;gap:0.6rem;flex-wrap:wrap;align-items:center;">
        <?php if (!empty($pm_row['booking_group']) && ($pm_row['payment_status'] ?? '') !== 'paid' && in_array($status, ['assigned', 'approved'])): ?>
            <button type="button" class="btn btn-sm" onclick="openGroupPay('<?php echo htmlspecialchars($pm_row['booking_group'], ENT_QUOTES); ?>')"
                    style="background:#C96A2C;color:#fff;border:1px solid #C96A2C;">Pay for group</button>
        <?php endif; ?>
        <?php if ($status==='pending'): ?>
            <script>
            (window._apptExtras = window._apptExtras || {})[<?php echo $appt_id; ?>] = <?php echo json_encode(array_map(function($e){ return ['id'=>(int)$e['id'],'name'=>$e['svc_name'],'price'=>(float)$e['charged_price']]; }, $extra_services)); ?>;
            </script>
            <button type="button" class="btn btn-success btn-sm" data-approve-btn
                    onclick="submitApprove(<?php echo $appt_id; ?>)"
                    <?php if ($t_count < $people): ?>
                    disabled title="Select a therapist (or Any Available) for all <?php echo $people; ?> slot(s) first"
                    style="opacity:0.5;cursor:not-allowed;"
                    <?php endif; ?>>Approve / Assign</button>
            <form method="POST" style="margin:0;display:flex;align-items:center;gap:0.4rem;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action"  value="decline">
                <input type="hidden" name="appt_id" value="<?php echo $appt_id; ?>">
                <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
                <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>" class="btn btn-danger btn-sm"
                        <?php if (is_cashier()): ?>onclick="uiConfirm('Decline this appointment?').then(ok=>{if(!ok)return;openPinGate('Decline Appointment',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Decline this appointment?').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>Decline</button>
            </form>

        <?php elseif ($status === 'assigned'): ?>
            <?php
            // Bill lines for Check-In modal (main service + extras). For Session 1 of a
            // 2-session package, the customer pays the FULL combined package total here
            // (charged_price on this row is only Session 1's own split, e.g. ₱459 of a
            // ₱899 package) — $pm_row['total_amount'] already equals the combined total
            // by construction (Step 3), same figure the card's own "Price" box shows.
            // Normal appointments, and a 2-session service booked in "1 Session" mode,
            // are completely unaffected — still their own charged_price, as always.
            $_bill_lines = $is_two_session_card
                ? [['name' => $a['service_name'] . ' (2-Session Package)', 'price' => floatval($pm_row['total_amount'] ?? 0)]]
                : [['name' => $a['service_name'], 'price' => floatval($a['charged_price'] ?? 0)]];
            foreach ($extra_services as $_be) { $_bill_lines[] = ['name' => $_be['svc_name'], 'price' => floatval($_be['charged_price'])]; }
            $_checkin_bill_title = $is_two_session_card ? 'Buong Bill (2-Session Package)' : 'Buong Bill';
            ?>
            <script>
            (window._apptExtras = window._apptExtras || {})[<?php echo $appt_id; ?>] = <?php echo json_encode(array_map(function($e){ return ['id'=>(int)$e['id'],'name'=>$e['svc_name'],'price'=>(float)$e['charged_price']]; }, $extra_services)); ?>;
            </script>
            <button type="button" class="btn btn-success btn-sm" data-checkin-btn
                    data-paid="<?php echo ($pm_row['payment_status'] ?? '') === 'paid' ? '1' : '0'; ?>"
                    data-bill-json='<?php echo htmlspecialchars(json_encode($_bill_lines), ENT_QUOTES); ?>'
                    onclick="openCheckinModal(<?php echo $appt_id; ?>,'<?php echo htmlspecialchars(addslashes($a['full_name'])); ?>', null, '<?php echo htmlspecialchars(addslashes($_checkin_bill_title)); ?>', <?php echo floatval($a['advance_payment'] ?? 0); ?>)"
                    <?php if ($_has_unassigned_therapist): ?>
                    disabled title="Assign a specific therapist to all services first"
                    style="opacity:0.5;cursor:not-allowed;"
                    <?php endif; ?>>Check In</button>
            <form method="POST" style="margin:0;display:flex;align-items:center;gap:0.4rem;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action"  value="decline">
                <input type="hidden" name="appt_id" value="<?php echo $appt_id; ?>">
                <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
                <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>" class="btn btn-danger btn-sm"
                        <?php if (is_cashier()): ?>onclick="uiConfirm('Decline this appointment?').then(ok=>{if(!ok)return;openPinGate('Decline Appointment',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Decline this appointment?').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>Decline</button>
            </form>

        <?php elseif ($status === 'approved'): ?>
            <!-- Hidden form submitted by the Complete Payment modal -->
            <form id="complete-form-<?php echo $appt_id; ?>" method="POST" style="display:none;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action"              value="complete">
                <input type="hidden" name="appt_id"             value="<?php echo $appt_id; ?>">
                <input type="hidden" name="complete_pay_method"  id="cp-method-<?php echo $appt_id; ?>"  value="cash">
                <input type="hidden" name="complete_unpaid_billto" id="cp-unpaid-billto-<?php echo $appt_id; ?>" value="">
                <input type="hidden" name="celebration_discount" id="cp-celeb-<?php echo $appt_id; ?>"   value="0">
                <input type="hidden" name="advance_payment"      id="cp-advance-<?php echo $appt_id; ?>" value="0">
                <input type="hidden" name="complete_disc_type"   id="cp-cdtype-<?php echo $appt_id; ?>"  value="none">
                <input type="hidden" name="complete_voucher_type" id="cp-cvtype-<?php echo $appt_id; ?>" value="cash">
                <input type="hidden" name="complete_voucher_value" id="cp-cvvalue-<?php echo $appt_id; ?>" value="0">
                <?php if (is_cashier()): ?>
                <input type="hidden" name="pin" id="cp-pin-<?php echo $appt_id; ?>" value="">
                <?php endif; ?>
            </form>
            <?php
            $_cm_orig   = floatval($pm_row['total_amount']    ?? 0);
            $_cm_bdisc  = floatval($pm_row['discount_amount'] ?? 0);
            $_cm_bdtype = $pm_row['discount_type'] ?? 'none';
            $_cm_paid   = ($pm_row['payment_status'] === 'paid') ? floatval($pm_row['final_amount'] ?? 0) : 0.0;
            // Every extra counts toward the bill total here, paid or not: a paid one
            // was folded into $_cm_paid (final_amount) at check-in already (see the
            // checkin_appointment handler above), so TOTAL DUE below nets back down
            // to exactly the still-unpaid extras instead of double-charging for ones
            // already settled.
            $_cm_extras = 0.0;
            foreach ($extra_services as $_ces) {
                $_cm_extras += floatval($_ces['charged_price']);
            }
            ?>
            <script>
            (window.cmData = window.cmData || {})[<?php echo $appt_id; ?>] = {
                name:           '<?php echo htmlspecialchars(addslashes($a['full_name'])); ?>',
                originalTotal:  <?php echo $_cm_orig; ?>,
                bookingDisc:    <?php echo $_cm_bdisc; ?>,
                bookingDiscType:'<?php echo htmlspecialchars(addslashes($_cm_bdtype)); ?>',
                extrasTotal:    <?php echo $_cm_extras; ?>,
                alreadyPaid:    <?php echo $_cm_paid; ?>,
                paymentStatus:  '<?php echo htmlspecialchars($pm_row['payment_status'] ?? 'unpaid'); ?>',
                advancePayment: <?php echo floatval($a['advance_payment'] ?? 0); ?>
            };
            </script>
            <?php
            $_cp_unassigned = false;
            foreach ($assigned_therapists as $_cp_at) {
                if ($_cp_at['therapist_id'] === null) { $_cp_unassigned = true; break; }
            }
            ?>
            <?php if (!$is_session_pkg_card): ?>
                <?php if ($_cp_unassigned): ?>
                <button type="button" class="btn btn-primary btn-sm" disabled
                        title="Assign a specific therapist (not &quot;Any Available&quot;) first"
                        style="opacity:0.5;cursor:not-allowed;">Mark Complete</button>
                <span style="font-size:0.72rem;color:var(--gray);font-style:italic;">Assign a specific therapist first</span>
                <?php else: ?>
                <button type="button" class="btn btn-primary btn-sm"
                        onclick="openCompleteModal(<?php echo $appt_id; ?>)">Mark Complete</button>
                <?php endif; ?>
            <?php else: ?>
            <span style="font-size:0.78rem;color:var(--gray);font-style:italic;">Use "Complete Session" above to progress this package.</span>
            <?php endif; ?>
            <form method="POST" style="margin:0;display:flex;align-items:center;gap:0.4rem;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action"  value="decline">
                <input type="hidden" name="appt_id" value="<?php echo $appt_id; ?>">
                <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
                <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>" class="btn btn-danger btn-sm"
                        <?php if (is_cashier()): ?>onclick="uiConfirm('Decline this appointment?').then(ok=>{if(!ok)return;openPinGate('Decline Appointment',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Decline this appointment?').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>Decline</button>
            </form>

        <?php elseif ($status === 'completed' && is_full_access()): ?>
            <form method="POST" style="margin:0;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action"  value="revert_complete">
                <input type="hidden" name="appt_id" value="<?php echo $appt_id; ?>">
                <button type="button" class="btn btn-secondary btn-sm"
                        style="background:transparent;border:1px solid #6b7280;color:#6b7280;"
                        onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Revert completion for this appointment?\n\nThis will reset it to Assigned, zero the commission, and remove any daily report rows for this appointment.').then(ok=>{if(ok)_f.submit()})">
                    Revert Completion
                </button>
            </form>
        <?php endif; ?>

        <?php if (in_array($status, ['pending','assigned'])): ?>
        <button type="button" class="btn btn-secondary btn-sm" onclick="toggleReschedule(<?php echo $appt_id; ?>)">Reschedule</button>
        <button type="button"
                onclick="openEditModal(
                    <?php echo $appt_id; ?>,
                    <?php echo $a['service_id']; ?>,
                    '<?php echo $a['appointment_date']; ?>',
                    '<?php echo $a['service_type']; ?>',
                    <?php echo $a['people_count']??1; ?>,
                    '<?php echo htmlspecialchars(addslashes($a['customer_note']??''), ENT_QUOTES, 'UTF-8'); ?>',
                    '<?php echo htmlspecialchars(addslashes(implode(', ', array_column($assigned_therapists, 'full_name'))), ENT_QUOTES, 'UTF-8'); ?>',
                    '<?php echo $status; ?>'
                )"
                class="btn btn-secondary btn-sm">Edit</button>
        <button type="button"
                onclick="toggleCancel(<?php echo $appt_id; ?>)"
                style="padding:0.35rem 0.8rem;border-radius:7px;border:1px solid #6b7280;background:transparent;color:#6b7280;font-size:0.82rem;font-weight:600;cursor:pointer;">
            Cancel Booking
        </button>
        <?php if ($status === 'assigned'): ?>
        <form method="POST" style="margin:0;display:inline;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action"        value="cancel">
            <input type="hidden" name="appt_id"       value="<?php echo $appt_id; ?>">
            <input type="hidden" name="cancel_reason" value="No-show — customer did not arrive">
            <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
            <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>"
                    style="padding:0.35rem 0.8rem;border-radius:7px;border:1px solid #d97706;background:transparent;color:#d97706;font-size:0.82rem;font-weight:600;cursor:pointer;"
                    <?php if (is_cashier()): ?>onclick="uiConfirm('Mark this appointment as a no-show?\n\nThe appointment will be cancelled and the customer will be notified. This cannot be undone.').then(ok=>{if(!ok)return;openPinGate('Mark No-Show',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Mark this appointment as a no-show?\n\nThe appointment will be cancelled and the customer will be notified. This cannot be undone.').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>
                No-Show
            </button>
        </form>
        <?php endif; ?>
        <?php endif; ?>

        <?php if (in_array($status, ['pending','assigned','approved'])):
            $_ra_duration  = (int)($a['duration_minutes'] ?: $a['session_time'] ?: 60);
            $_ra_suggested = suggest_resource_type_for_service((int)$a['service_id']);
            $_ra_res       = !empty($a['resource_id']) ? ($resource_map[(int)$a['resource_id']] ?? null) : null;
            $_ra_label     = $_ra_res ? $_ra_res['name'] : '';
        ?>
        <button type="button" class="btn btn-secondary btn-sm"
                onclick="openResourceAssignModal(<?php echo $appt_id; ?>, '<?php echo $a['appointment_date']; ?>', <?php echo $_ra_duration; ?>, '<?php echo $_ra_suggested; ?>', '<?php echo htmlspecialchars(addslashes($_ra_label), ENT_QUOTES, 'UTF-8'); ?>')">
            <?php echo $_ra_label ? htmlspecialchars($_ra_label) : 'Assign Room/Chair/HS'; ?>
        </button>
        <?php endif; ?>
    </div>

    <?php if (in_array($status, ['pending','assigned'])): ?>
    <!-- Reschedule inline form -->
    <div id="reschedule-<?php echo $appt_id; ?>" style="display:none;margin-top:0.85rem;padding:1rem 1.1rem;background:var(--bg3);border-radius:10px;border:1px solid var(--border2);">
        <div style="font-size:0.78rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.65rem;">Reschedule Appointment</div>
        <form method="POST" style="display:flex;gap:0.75rem;flex-wrap:wrap;align-items:flex-end;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action"  value="reschedule">
            <input type="hidden" name="appt_id" value="<?php echo $appt_id; ?>">
            <div>
                <label style="font-size:0.75rem;color:var(--gray);display:block;margin-bottom:3px;">New Date</label>
                <input type="date" name="new_date" required value="<?php echo date('Y-m-d', strtotime($a['appointment_date'])); ?>" min="<?php echo date('Y-m-d'); ?>"
                       style="padding:0.4rem 0.65rem;border:1px solid var(--border2);border-radius:7px;background:var(--bg2);color:var(--brown);font-size:0.85rem;">
            </div>
            <div>
                <label style="font-size:0.75rem;color:var(--gray);display:block;margin-bottom:3px;">New Time</label>
                <input type="time" name="new_time" required value="<?php echo date('H:i', strtotime($a['appointment_date'])); ?>"
                       style="padding:0.4rem 0.65rem;border:1px solid var(--border2);border-radius:7px;background:var(--bg2);color:var(--brown);font-size:0.85rem;">
            </div>
            <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
            <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>" class="btn btn-primary btn-sm"
                    <?php if (is_cashier()): ?>onclick="uiConfirm('Reschedule this appointment?').then(ok=>{if(!ok)return;openPinGate('Reschedule Appointment',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Reschedule this appointment?').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>Confirm Reschedule</button>
            <button type="button" class="btn btn-secondary btn-sm" onclick="toggleReschedule(<?php echo $appt_id; ?>)">Cancel</button>
        </form>
    </div>

    <!-- Cancel inline form -->
    <div id="cancel-<?php echo $appt_id; ?>" style="display:none;margin-top:0.85rem;padding:1rem 1.1rem;background:#fef2f2;border-radius:10px;border:1px solid #fecaca;">
        <div style="font-size:0.78rem;font-weight:700;color:#991b1b;text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.65rem;">Cancel Booking — Admin Correction</div>
        <form method="POST" style="display:flex;flex-direction:column;gap:0.6rem;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action"  value="cancel">
            <input type="hidden" name="appt_id" value="<?php echo $appt_id; ?>">
            <div>
                <label style="font-size:0.75rem;color:#991b1b;display:block;margin-bottom:3px;">Reason for cancellation <span style="font-weight:400;color:var(--gray);">(optional)</span></label>
                <input type="text" name="cancel_reason" placeholder="e.g. Customer called to cancel, personal reason..."
                       style="width:100%;padding:0.4rem 0.65rem;border:1px solid #fecaca;border-radius:7px;background:#fff;color:var(--brown);font-size:0.85rem;box-sizing:border-box;">
            </div>
            <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
            <div style="display:flex;gap:0.6rem;">
                <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>" class="btn btn-danger btn-sm"
                        <?php if (is_cashier()): ?>onclick="uiConfirm('Cancel this booking as an admin correction?\n\nUse this only for booking mistakes, not for missed appointments. This cannot be undone.').then(ok=>{if(!ok)return;openPinGate('Cancel Booking',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Cancel this booking as an admin correction?\n\nUse this only for booking mistakes, not for missed appointments. This cannot be undone.').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>Confirm Cancellation</button>
                <button type="button" class="btn btn-secondary btn-sm" onclick="toggleCancel(<?php echo $appt_id; ?>)">Back</button>
            </div>
        </form>
    </div>


    <?php endif; ?>

    <?php if ($status === 'cancelled' && !empty($a['cancel_reason'])): ?>
    <div style="margin-top:0.75rem;padding:0.6rem 0.85rem;background:#f9fafb;border-radius:8px;border:1px solid #e5e7eb;font-size:0.8rem;color:#374151;">
        <strong>Cancellation reason:</strong> <?php echo htmlspecialchars($a['cancel_reason']); ?>
    </div>
    <?php endif; ?>

    <?php if ($is_two_session_card): $s2_id = (int)$_session2['id']; $s2_status = $_session2['status'];
        [$_s2bbg,$_s2bfg,$_s2blabel] = $badge[$s2_status] ?? ['#e2e3e5','#41464b',ucfirst($s2_status)];
        $_s2_people  = max(1, intval($_session2['people_count'] ?? 1));
        $_s2_t_count = (int)($_session2['therapist_count'] ?? 0);
        $_s2_slot_therapist_map = [];
        foreach ($_session2_assigned_therapists as $_s2sm) {
            $_s2_slot_therapist_map[(int)($_s2sm['person_slot'] ?? 0)] = $_s2sm;
        }
    ?>
    <!-- ══ NESTED SESSION 2 ═══════════════════════════════════════════════ -->
    <div class="nested-session-block" data-appt-id="<?php echo $s2_id; ?>"
         style="margin-top:0.9rem;padding:0.95rem 1.05rem;background:#fdf4ff;border:1.5px dashed #e9a4f1;border-radius:12px;">
        <div style="display:flex;align-items:center;justify-content:space-between;gap:0.75rem;margin-bottom:0.65rem;flex-wrap:wrap;">
            <span style="font-size:0.78rem;font-weight:700;color:#a21caf;text-transform:uppercase;letter-spacing:0.05em;">Session 2</span>
            <span style="background:<?php echo $_s2bbg; ?>;color:<?php echo $_s2bfg; ?>;padding:0.2rem 0.7rem;border-radius:20px;font-size:0.72rem;font-weight:700;"><?php echo $_s2blabel; ?></span>
        </div>
        <div style="font-size:0.88rem;color:var(--brown);font-weight:600;margin-bottom:0.15rem;">
            <?php echo date('F d, Y — h:i A', strtotime($_session2['appointment_date'])); ?>
        </div>
        <?php if ($s2_status === 'pending'): ?>
        <div style="font-size:0.76rem;color:#92400e;margin-bottom:0.6rem;">No therapist assigned yet</div>
        <?php endif; ?>

        <?php if (in_array($s2_status, ['pending','assigned'])): ?>
        <div style="background:var(--bg2);border:1px solid var(--border2);border-radius:10px;padding:0.85rem 0.95rem;margin-bottom:0.6rem;">
            <div style="font-size:0.72rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.6rem;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.4rem;">
                <span>Therapist Assignment
                    <span data-filled-counter data-total-required="<?php echo $_s2_people; ?>"
                          style="font-weight:400;color:<?php echo $_s2_t_count>=$_s2_people?'var(--green)':'var(--gold)'; ?>;">
                        — <?php echo $_s2_t_count; ?>/<?php echo $_s2_people; ?> filled
                    </span>
                </span>
                <?php if ($_s2_t_count < $_s2_people): ?>
                <span style="font-size:0.66rem;background:#fff3cd;color:#664d03;padding:0.12rem 0.45rem;border-radius:20px;font-weight:700;">
                    <?php echo $s2_status==='assigned' ? 'Edit assignment' : 'Required before approving'; ?>
                </span>
                <?php elseif ($s2_status === 'assigned'): ?>
                <span style="font-size:0.66rem;background:#d1fae5;color:#065f46;padding:0.12rem 0.45rem;border-radius:20px;font-weight:700;">✓ All covered</span>
                <?php endif; ?>
            </div>

            <div style="display:flex;flex-direction:column;gap:0.4rem;margin-bottom:0.55rem;">
            <?php for ($_s2p = 1; $_s2p <= $_s2_people; $_s2p++):
                $_s2_st = $_s2_slot_therapist_map[$_s2p] ?? null;
            ?>
                <div class="therapist-slot-row" data-person-slot="<?php echo $_s2p; ?>" style="display:flex;align-items:center;gap:0.5rem;">
                    <span style="font-size:0.76rem;font-weight:600;color:var(--gray);white-space:nowrap;">Person <?php echo $_s2p; ?></span>
                    <select data-person-slot="<?php echo $_s2p; ?>"
                            onchange="autoSaveSlot(this, <?php echo $s2_id; ?>)"
                            style="flex:1;padding:0.35rem 0.55rem;border:1px solid #c8a46e;border-radius:7px;background:#fff;color:#1a1a1a;font-size:0.8rem;">
                        <option value="" style="color:#1a1a1a;">— Select therapist —</option>
                        <option value="__any__" style="color:#1a1a1a;font-weight:600;"
                                <?php echo (array_key_exists($_s2p, $_session2_raw_slot_tid) && $_session2_raw_slot_tid[$_s2p] === null) ? 'selected' : ''; ?>>
                            — Any Available —
                        </option>
                        <?php foreach ($_session2_inline_therapists as $_s2topt):
                            $_s2_is_current = (!empty($_s2_st) && (int)$_s2_st['therapist_id'] === (int)$_s2topt['id']);
                            if ($_s2topt['has_specialty'] <= 0 && !$_s2_is_current) continue;
                            $_s2_lbl = htmlspecialchars($_s2topt['full_name']);
                            if (!$_s2topt['on_duty']) $_s2_lbl .= ' — Off duty';
                            if ($_s2topt['has_specialty'] <= 0) $_s2_lbl .= ' No longer qualified';
                            $_s2_selected = $_s2_is_current;
                        ?>
                        <option value="<?php echo $_s2topt['id']; ?>" <?php echo $_s2_selected ? 'selected' : ''; ?>>
                            <?php echo $_s2_lbl; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <span class="slot-saved-indicator" style="font-size:0.7rem;color:#2d8a4e;font-weight:600;min-width:3.5rem;"></span>
                </div>
            <?php endfor; ?>
            </div>

            <a href="assign_therapist.php?appt_id=<?php echo $s2_id; ?>"
               style="display:block;font-size:0.72rem;color:var(--gold);text-align:center;text-decoration:none;margin-bottom:0.5rem;">
                ↗ Advanced assignment (separate page)
            </a>

            <?php if ($s2_status === 'pending'): ?>
            <button type="button" class="btn btn-success btn-sm" data-approve-btn
                    onclick="submitApprove(<?php echo $s2_id; ?>)"
                    style="width:100%;<?php echo $_s2_t_count < $_s2_people ? 'opacity:0.5;cursor:not-allowed;' : ''; ?>"
                    <?php if ($_s2_t_count < $_s2_people): ?>
                    disabled title="Select a therapist (or Any Available) for all <?php echo $_s2_people; ?> slot(s) first"
                    <?php endif; ?>>Approve / Assign</button>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:center;">
        <?php if ($s2_status === 'approved'): ?>
            <!-- Hidden form submitted by the shared Complete Payment modal -->
            <form id="complete-form-<?php echo $s2_id; ?>" method="POST" style="display:none;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action"              value="complete">
                <input type="hidden" name="appt_id"             value="<?php echo $s2_id; ?>">
                <input type="hidden" name="complete_pay_method"  id="cp-method-<?php echo $s2_id; ?>"  value="cash">
                <input type="hidden" name="complete_unpaid_billto" id="cp-unpaid-billto-<?php echo $s2_id; ?>" value="">
                <input type="hidden" name="celebration_discount" id="cp-celeb-<?php echo $s2_id; ?>"   value="0">
                <input type="hidden" name="advance_payment"      id="cp-advance-<?php echo $s2_id; ?>" value="0">
                <input type="hidden" name="complete_disc_type"   id="cp-cdtype-<?php echo $s2_id; ?>"  value="none">
                <input type="hidden" name="complete_voucher_type" id="cp-cvtype-<?php echo $s2_id; ?>" value="cash">
                <input type="hidden" name="complete_voucher_value" id="cp-cvvalue-<?php echo $s2_id; ?>" value="0">
                <?php if (is_cashier()): ?>
                <input type="hidden" name="pin" id="cp-pin-<?php echo $s2_id; ?>" value="">
                <?php endif; ?>
            </form>
            <?php
            // Session 2 shares Session 1's order ($pm_row) — 2-session packages are paid as
            // one combined total, so by the time Session 2 completes the order is typically
            // already 'paid' (settled at Session 1's completion) and this becomes a simple
            // "mark done" confirmation rather than a new payment collection. The bill-line
            // "Original session" amount below is Session 2's OWN split charged_price (not
            // the combined order total) so the breakdown reads correctly — display only,
            // never read by the backend complete handler.
            ?>
            <script>
            (window.cmData = window.cmData || {})[<?php echo $s2_id; ?>] = {
                name:           '<?php echo htmlspecialchars(addslashes($display_name)); ?>',
                originalTotal:  <?php echo floatval($_session2['charged_price'] ?? 0); ?>,
                bookingDisc:    <?php echo floatval($pm_row['discount_amount'] ?? 0); ?>,
                bookingDiscType:'<?php echo htmlspecialchars(addslashes($pm_row['discount_type'] ?? 'none')); ?>',
                extrasTotal:    0,
                alreadyPaid:    <?php echo ($pm_row['payment_status'] === 'paid') ? floatval($pm_row['final_amount'] ?? 0) : 0.0; ?>,
                paymentStatus:  '<?php echo htmlspecialchars($pm_row['payment_status'] ?? 'unpaid'); ?>',
                advancePayment: <?php echo floatval($_session2['advance_payment'] ?? 0); ?>
            };
            </script>
            <?php
            $_s2_cp_unassigned = false;
            foreach ($_session2_assigned_therapists as $_s2_cp_at) {
                if ($_s2_cp_at['therapist_id'] === null) { $_s2_cp_unassigned = true; break; }
            }
            ?>
            <?php if ($_s2_cp_unassigned): ?>
            <button type="button" class="btn btn-primary btn-sm" disabled
                    title="Assign a specific therapist (not &quot;Any Available&quot;) first"
                    style="opacity:0.5;cursor:not-allowed;">Mark Complete</button>
            <span style="font-size:0.72rem;color:var(--gray);font-style:italic;">Assign a specific therapist first</span>
            <?php else: ?>
            <button type="button" class="btn btn-primary btn-sm" onclick="openCompleteModal(<?php echo $s2_id; ?>)">Mark Complete</button>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($s2_status === 'assigned'): ?>
            <button type="button" class="btn btn-success btn-sm"
                    onclick="openCheckinModal(<?php echo $s2_id; ?>, '<?php echo htmlspecialchars(addslashes($display_name)); ?>', <?php echo json_encode([['name' => $a['service_name'] . ' (Session 2)', 'price' => floatval($_session2['charged_price'] ?? 0)]]); ?>, null, <?php echo floatval($_session2['advance_payment'] ?? 0); ?>)">
                Check In
            </button>
            <form method="POST" style="margin:0;display:inline;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action"        value="cancel">
                <input type="hidden" name="appt_id"       value="<?php echo $s2_id; ?>">
                <input type="hidden" name="cancel_reason" value="No-show — customer did not arrive">
                <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
                <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>"
                        style="padding:0.35rem 0.8rem;border-radius:7px;border:1px solid #d97706;background:transparent;color:#d97706;font-size:0.82rem;font-weight:600;cursor:pointer;"
                        <?php if (is_cashier()): ?>onclick="uiConfirm('Mark Session 2 as a no-show?\n\nThe appointment will be cancelled and the customer will be notified. This cannot be undone.').then(ok=>{if(!ok)return;openPinGate('Mark No-Show',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Mark Session 2 as a no-show?\n\nThe appointment will be cancelled and the customer will be notified. This cannot be undone.').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>
                    No-Show
                </button>
            </form>
        <?php endif; ?>

        <?php if (in_array($s2_status, ['pending','assigned'])): ?>
            <button type="button" class="btn btn-secondary btn-sm" onclick="toggleReschedule(<?php echo $s2_id; ?>)">Reschedule</button>
            <button type="button"
                    onclick="toggleCancel(<?php echo $s2_id; ?>)"
                    style="padding:0.35rem 0.8rem;border-radius:7px;border:1px solid #6b7280;background:transparent;color:#6b7280;font-size:0.82rem;font-weight:600;cursor:pointer;">
                Cancel Booking
            </button>
        <?php endif; ?>
        </div>

        <?php if (in_array($s2_status, ['pending','assigned'])): ?>
        <!-- Session 2 reschedule inline form -->
        <div id="reschedule-<?php echo $s2_id; ?>" style="display:none;margin-top:0.75rem;padding:0.85rem 0.95rem;background:var(--bg2);border-radius:10px;border:1px solid var(--border2);">
            <div style="font-size:0.75rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.55rem;">Reschedule Session 2</div>
            <form method="POST" style="display:flex;gap:0.65rem;flex-wrap:wrap;align-items:flex-end;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action"  value="reschedule">
                <input type="hidden" name="appt_id" value="<?php echo $s2_id; ?>">
                <div>
                    <label style="font-size:0.72rem;color:var(--gray);display:block;margin-bottom:3px;">New Date</label>
                    <input type="date" name="new_date" required value="<?php echo date('Y-m-d', strtotime($_session2['appointment_date'])); ?>" min="<?php echo date('Y-m-d'); ?>"
                           style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:7px;background:#fff;color:var(--brown);font-size:0.82rem;">
                </div>
                <div>
                    <label style="font-size:0.72rem;color:var(--gray);display:block;margin-bottom:3px;">New Time</label>
                    <input type="time" name="new_time" required value="<?php echo date('H:i', strtotime($_session2['appointment_date'])); ?>"
                           style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:7px;background:#fff;color:var(--brown);font-size:0.82rem;">
                </div>
                <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
                <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>" class="btn btn-primary btn-sm"
                        <?php if (is_cashier()): ?>onclick="uiConfirm('Reschedule Session 2?').then(ok=>{if(!ok)return;openPinGate('Reschedule Appointment',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Reschedule Session 2?').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>Confirm Reschedule</button>
                <button type="button" class="btn btn-secondary btn-sm" onclick="toggleReschedule(<?php echo $s2_id; ?>)">Cancel</button>
            </form>
        </div>

        <!-- Session 2 cancel inline form -->
        <div id="cancel-<?php echo $s2_id; ?>" style="display:none;margin-top:0.75rem;padding:0.85rem 0.95rem;background:#fef2f2;border-radius:10px;border:1px solid #fecaca;">
            <div style="font-size:0.75rem;font-weight:700;color:#991b1b;text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.55rem;">Cancel Session 2 — Admin Correction</div>
            <form method="POST" style="display:flex;flex-direction:column;gap:0.5rem;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action"  value="cancel">
                <input type="hidden" name="appt_id" value="<?php echo $s2_id; ?>">
                <div>
                    <label style="font-size:0.72rem;color:#991b1b;display:block;margin-bottom:3px;">Reason for cancellation <span style="font-weight:400;color:var(--gray);">(optional)</span></label>
                    <input type="text" name="cancel_reason" placeholder="e.g. Customer called to cancel, personal reason..."
                           style="width:100%;padding:0.4rem 0.65rem;border:1px solid #fecaca;border-radius:7px;background:#fff;color:var(--brown);font-size:0.82rem;box-sizing:border-box;">
                </div>
                <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
                <div style="display:flex;gap:0.5rem;">
                    <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>" class="btn btn-danger btn-sm"
                            <?php if (is_cashier()): ?>onclick="uiConfirm('Cancel Session 2 as an admin correction?\n\nThis cannot be undone.').then(ok=>{if(!ok)return;openPinGate('Cancel Booking',this.closest('form'))})"<?php else: ?>onclick="var _f=this.closest('form');event.preventDefault();uiConfirm('Cancel Session 2 as an admin correction?\n\nThis cannot be undone.').then(ok=>{if(ok)_f.submit()})"<?php endif; ?>>Confirm Cancellation</button>
                    <button type="button" class="btn btn-secondary btn-sm" onclick="toggleCancel(<?php echo $s2_id; ?>)">Back</button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <?php if (!empty($_session2['cancel_reason']) && in_array($s2_status, ['cancelled','declined'])): ?>
        <div style="margin-top:0.65rem;padding:0.5rem 0.75rem;background:#f9fafb;border-radius:8px;border:1px solid #e5e7eb;font-size:0.78rem;color:#374151;">
            <strong>Cancellation reason:</strong> <?php echo htmlspecialchars($_session2['cancel_reason']); ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

</div>
</div>

<?php
}; // end $render_card

if (empty($appointments)): ?>
<div class="panel"><div class="panel-body" style="text-align:center;padding:3rem;color:var(--gray);">
    <div style="font-size:2.5rem;margin-bottom:0.75rem;"></div>
    <p>No appointments found<?php echo $filter_date ? ' on '.date('F d, Y', strtotime($filter_date)) : ''; ?>.</p>
</div></div>
<?php else: ?>

<!-- ── CUSTOMER SEARCH ────────────────────────────────────────────────────── -->
<div class="appt-search-wrap">
    <span class="appt-search-icon"></span>
    <input type="search" id="apptSearchInput" class="appt-search-input"
           placeholder="Search by name, service, or date…"
           oninput="filterAdminAppointments(this.value)"
           autocomplete="off">
    <button type="button" id="apptSearchClear" class="appt-search-clear" onclick="clearApptSearch()" style="display:none;">✕</button>
</div>
<div id="appt-no-results" style="display:none;text-align:center;padding:2rem 1rem;color:var(--gray);font-size:0.9rem;background:var(--bg3);border-radius:12px;margin-bottom:1rem;">
    No appointments match your search.
</div>

<!-- ══ KANBAN BOARD ═══════════════════════════════════════════════════════════ -->
<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:1.25rem;margin-bottom:2rem;align-items:start;">

    <!-- ── PENDING ──────────────────────────────────────────────────────────── -->
    <div data-kanban-col="pending" style="background:var(--bg3);border-radius:14px;border:1.5px solid #f59e0b55;overflow:hidden;">
        <div style="padding:0.85rem 1.1rem;background:#fef9f0;border-bottom:1.5px solid #f59e0b55;display:flex;align-items:center;gap:0.6rem;">
            <span style="font-size:1rem;"></span>
            <div>
                <span style="font-weight:800;color:#92400e;font-size:0.9rem;text-transform:uppercase;letter-spacing:0.06em;">Pending</span>
                <p style="font-size:0.72rem;color:var(--gray);margin:2px 0 0;font-weight:400;">Awaiting therapist assignment</p>
            </div>
            <span style="margin-left:auto;background:#f59e0b;color:#fff;border-radius:20px;padding:0.1rem 0.55rem;font-size:0.72rem;font-weight:700;"><?php echo count($pending_rows); ?></span>
        </div>
        <div style="padding:0.75rem;display:flex;flex-direction:column;gap:0.75rem;min-height:80px;">
            <?php if (empty($pending_rows)): ?>
            <p style="color:var(--gray);font-size:0.82rem;text-align:center;padding:1.5rem 0;margin:0;">No pending appointments</p>
            <?php else: foreach ($pending_rows as $a) { $render_card($a); } endif; ?>
        </div>
    </div>

    <!-- ── ASSIGNED ─────────────────────────────────────────────────────────── -->
    <div data-kanban-col="assigned" style="background:var(--bg3);border-radius:14px;border:1.5px solid #0d6efd55;overflow:hidden;">
        <div style="padding:0.85rem 1.1rem;background:#f0f4ff;border-bottom:1.5px solid #0d6efd55;display:flex;align-items:center;gap:0.6rem;">
            <span style="font-size:1rem;"></span>
            <div>
                <span style="font-weight:800;color:#084298;font-size:0.9rem;text-transform:uppercase;letter-spacing:0.06em;">Assigned</span>
                <p style="font-size:0.72rem;color:var(--gray);margin:2px 0 0;font-weight:400;">Awaiting customer arrival</p>
            </div>
            <span style="margin-left:auto;background:#0d6efd;color:#fff;border-radius:20px;padding:0.1rem 0.55rem;font-size:0.72rem;font-weight:700;"><?php echo count($assigned_rows); ?></span>
        </div>
        <div style="padding:0.75rem;display:flex;flex-direction:column;gap:0.75rem;min-height:80px;">
            <?php if (empty($assigned_rows)): ?>
            <p style="color:var(--gray);font-size:0.82rem;text-align:center;padding:1.5rem 0;margin:0;">No assigned appointments</p>
            <?php else: foreach ($assigned_rows as $a) { $render_card($a); } endif; ?>
        </div>
    </div>

    <!-- ── APPROVED ─────────────────────────────────────────────────────────── -->
    <div data-kanban-col="approved" style="background:var(--bg3);border-radius:14px;border:1.5px solid #16a34a55;overflow:hidden;">
        <div style="padding:0.85rem 1.1rem;background:#f0fff4;border-bottom:1.5px solid #16a34a55;display:flex;align-items:center;gap:0.6rem;">
            <span style="font-size:1rem;"></span>
            <div>
                <span style="font-weight:800;color:#065f46;font-size:0.9rem;text-transform:uppercase;letter-spacing:0.06em;">Approved</span>
                <p style="font-size:0.72rem;color:var(--gray);margin:2px 0 0;font-weight:400;">Customer checked in</p>
            </div>
            <span style="margin-left:auto;background:#16a34a;color:#fff;border-radius:20px;padding:0.1rem 0.55rem;font-size:0.72rem;font-weight:700;"><?php echo count($approved_rows); ?></span>
        </div>
        <div style="padding:0.75rem;display:flex;flex-direction:column;gap:0.75rem;min-height:80px;">
            <?php if (empty($approved_rows)): ?>
            <p style="color:var(--gray);font-size:0.82rem;text-align:center;padding:1.5rem 0;margin:0;">No approved appointments</p>
            <?php else: foreach ($approved_rows as $a) { $render_card($a); } endif; ?>
        </div>
    </div>

</div><!-- end kanban grid -->

<!-- ══ HISTORY ════════════════════════════════════════════════════════════════ -->
<?php if (!empty($history_rows)): ?>
<details id="history-section" style="margin-bottom:1.5rem;" <?php echo in_array($filter, ['completed','declined','cancelled']) ? 'open' : ''; ?>>
    <summary style="cursor:pointer;padding:0.85rem 1.1rem;background:var(--bg3);border-radius:12px;border:1px solid var(--border2);display:flex;align-items:center;gap:0.6rem;list-style:none;font-weight:700;color:var(--brown);font-size:0.9rem;user-select:none;">
        History — completed, declined &amp; cancelled
        <span style="margin-left:0.4rem;background:#6b7280;color:#fff;border-radius:20px;padding:0.1rem 0.55rem;font-size:0.72rem;font-weight:700;"><?php echo count($history_rows); ?></span>
        <span style="margin-left:auto;font-size:0.75rem;font-weight:400;color:var(--gray);">click to toggle</span>
    </summary>
    <div style="margin-top:0.75rem;display:flex;flex-direction:column;gap:0.75rem;">
        <?php foreach ($history_rows as $a) { $render_card($a); } ?>
    </div>
</details>
<?php endif; ?>

<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const msg = document.getElementById('flash-msg');
    if (msg) msg.scrollIntoView({ behavior: 'smooth', block: 'center' });
});

const style = document.createElement('style');
style.textContent = `@keyframes pulse { 0%,100%{opacity:1} 50%{opacity:0.6} }`;
document.head.appendChild(style);

function toggleAssignSession(apptId, sessionNumber) {
    const el = document.getElementById('assign-session-form-' + apptId + '-' + sessionNumber);
    if (el) el.style.display = (el.style.display === 'none' || !el.style.display) ? 'block' : 'none';
}

function toggleReschedule(apptId) {
    const el = document.getElementById('reschedule-' + apptId);
    const cancelEl = document.getElementById('cancel-' + apptId);
    if (cancelEl) cancelEl.style.display = 'none';
    if (el) el.style.display = el.style.display === 'none' ? '' : 'none';
}

function toggleCancel(apptId) {
    const el = document.getElementById('cancel-' + apptId);
    const reschedEl = document.getElementById('reschedule-' + apptId);
    if (reschedEl) reschedEl.style.display = 'none';
    if (el) el.style.display = el.style.display === 'none' ? '' : 'none';
}


function highlightPaymentMethod() {
    document.querySelectorAll('[id^="pm-label-"]').forEach(function(lbl) {
        var radio = lbl.querySelector('input[type="radio"]');
        lbl.style.borderColor = radio.checked ? 'var(--brown)' : 'var(--border2)';
        lbl.style.background  = radio.checked ? 'var(--bg3)'   : '';
        lbl.style.fontWeight  = radio.checked ? '700'          : '400';
    });
}
document.addEventListener('DOMContentLoaded', highlightPaymentMethod);

const apptRateConfig = <?php
    $rate_configs = [];
    foreach ($appointments as $a) {
        $rate_configs[$a['id']] = [
            'rate_type'  => $a['rate_type']  ?? 'regular',
            'partner_id' => $a['partner_id'] ?? null,
        ];
    }
    echo json_encode($rate_configs);
?>;

const partnerRatesData = <?php
    $pr_data = [];
    $pr_res = $conn->query("SELECT partner_id, service_id, price FROM partner_rates");
    while ($pr_r = $pr_res->fetch_assoc()) {
        $pr_data[$pr_r['partner_id']][$pr_r['service_id']] = $pr_r['price'];
    }
    echo json_encode($pr_data);
?>;

const svcQualifiedMap = <?php echo json_encode((object)$svc_qualified_map); ?>;

// Default service_durations row's promo pricing per service — mirrors
// get_active_duration_price() so the modal's price preview already shows
// the promo price while a promo window is live, same as what the server
// will independently (and authoritatively) compute on submit.
const svcDurationPricing = <?php echo json_encode((object)$svc_duration_pricing); ?>;
// Every duration/session-count variant per service, for the Add Extra
// Service modal's duration picker — see updateExtraDurationPicker().
const svcAllDurations = <?php echo json_encode((object)$svc_all_durations); ?>;

function getActiveDurationPriceJs(pricing) {
    if (!pricing) return { price: 0, is_promo_active: false };
    if (pricing.price_mode !== 'promo' || !pricing.promo_start_time || !pricing.promo_end_time) {
        return { price: pricing.regular_price, is_promo_active: false };
    }
    const toSeconds = t => { const p = t.split(':').map(Number); return (p[0]||0)*3600 + (p[1]||0)*60 + (p[2]||0); };
    const now   = new Date();
    const nowS  = now.getHours()*3600 + now.getMinutes()*60 + now.getSeconds();
    const start = toSeconds(pricing.promo_start_time);
    const end   = toSeconds(pricing.promo_end_time);
    const active = (start <= end) ? (nowS >= start && nowS < end) : (nowS >= start || nowS < end);
    return active
        ? { price: pricing.promo_price, is_promo_active: true }
        : { price: pricing.regular_price, is_promo_active: false };
}

function updateExtraTherapist(svcId) {
    const sel  = document.getElementById('extra-modal-therapist');
    const note = document.getElementById('extra-modal-therapist-note');
    if (!sel) return;
    const list = (svcQualifiedMap && svcQualifiedMap[svcId]) ? svcQualifiedMap[svcId] : [];
    sel.innerHTML = '<option value="">— Select therapist —</option>';
    if (svcId && list.length === 0) {
        if (note) { note.textContent = 'No qualified therapists for this service.'; note.style.display = ''; }
    } else {
        if (note) note.style.display = 'none';
        list.forEach(function(t) {
            const o = document.createElement('option');
            o.value = t.id;
            let lbl = t.name;
            if (t.on_break) lbl += ' On break';
            else if (t.out) lbl += ' — Checked out';
            o.textContent = lbl;
            o.disabled = t.on_break || t.out;
            sel.appendChild(o);
        });
    }
}

// ════════════════════════════════════════════════════════
//  ADD EXTRA SERVICE MODAL
// ════════════════════════════════════════════════════════
let extraModalApptId = 0;

function openExtraServiceModal(apptId, peopleCount) {
    extraModalApptId = apptId;
    document.getElementById('extra-modal-appt-id').value = apptId;

    const personSel = document.getElementById('extra-modal-person');
    personSel.innerHTML = '';
    for (let pi = 1; pi <= (peopleCount || 1); pi++) {
        const o = document.createElement('option');
        o.value = 'Person ' + pi;
        o.textContent = 'Person ' + pi + (pi === 1 ? ' (Primary)' : '');
        personSel.appendChild(o);
    }

    const cfg = apptRateConfig[apptId] || {};
    const rateLabels = { regular: 'Regular', home: 'Home', hotel: 'Hotel', influencer: 'Influencer' };
    document.getElementById('extraSvcRateBadge').textContent = 'Rate: ' + (rateLabels[cfg.rate_type] || 'Regular');

    extraModalSubmitAttempted = false;
    document.getElementById('extra-modal-search').value = '';
    document.getElementById('extra-modal-notes').value = '';
    clearExtraServiceSelection();
    filterExtraServiceList('');

    document.getElementById('extraServiceModal').style.display = 'flex';
}

function closeExtraServiceModal() {
    document.getElementById('extraServiceModal').style.display = 'none';
    extraModalApptId = 0;
}

function filterExtraServiceList(query) {
    const q = query.trim().toLowerCase();
    const groups = document.querySelectorAll('#extra-modal-svc-list .extra-svc-group');
    let anyVisible = false;
    groups.forEach(function(group) {
        let groupHasMatch = false;
        group.querySelectorAll('.extra-svc-row').forEach(function(row) {
            const match = !q || row.dataset.name.includes(q);
            row.style.display = match ? '' : 'none';
            if (match) groupHasMatch = true;
        });
        group.style.display = groupHasMatch ? '' : 'none';
        if (groupHasMatch) anyVisible = true;
    });
    document.getElementById('extra-modal-no-results').style.display = anyVisible ? 'none' : '';
}

// Which duration/session-count variant is currently chosen for svcId, from
// the radio list updateExtraDurationPicker() builds — falls back to the
// service's first variant (same convention as everywhere else) when the
// hidden input hasn't been set yet.
function getChosenExtraDurationVariant(svcId) {
    const durations = svcAllDurations[svcId] || [];
    if (!durations.length) return null;
    const selId = parseInt(document.getElementById('extra-modal-duration-id')?.value || 0);
    return durations.find(d => d.id === selId) || durations[0];
}

// Builds the duration/session-count picker (radio list) for svcId. Services
// with only one variant (the common case) never show it at all — nothing
// changes for them. Mirrors walkin.php's own duration picker UX.
function updateExtraDurationPicker(svcId) {
    const section = document.getElementById('extra-modal-duration-section');
    const options = document.getElementById('extra-modal-duration-options');
    const hidden  = document.getElementById('extra-modal-duration-id');
    if (!section || !options || !hidden) return;
    const durations = svcAllDurations[svcId] || [];
    if (durations.length <= 1) {
        section.style.display = 'none';
        options.innerHTML = '';
        hidden.value = durations.length ? durations[0].id : '';
        return;
    }
    section.style.display = '';
    options.innerHTML = '';
    const fmt = n => parseFloat(n).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
    durations.forEach(function(d, i) {
        const wrap = document.createElement('label');
        wrap.style.cssText = 'display:flex;align-items:center;gap:0.5rem;padding:0.45rem 0.65rem;'
            + 'border:1px solid var(--border2);border-radius:7px;margin-bottom:0.3rem;'
            + 'cursor:pointer;background:var(--bg3);font-size:0.82rem;';
        const priceLabel = d.is_promo_active ? ('₱' + fmt(d.active_price) + ' (Promo)') : ('₱' + fmt(d.active_price));
        const sessionLabel = d.session_count > 1 ? (' × ' + d.session_count + ' sessions') : '';
        wrap.innerHTML = '<input type="radio" name="extra_duration_radio" value="' + d.id + '" ' + (i === 0 ? 'checked' : '') + '>'
            + '<span>' + d.duration_minutes + ' mins' + sessionLabel + ' — ' + priceLabel + '</span>';
        options.appendChild(wrap);
    });
    hidden.value = durations[0].id;
    options.querySelectorAll('input[name="extra_duration_radio"]').forEach(function(radio) {
        radio.addEventListener('change', function() {
            hidden.value = this.value;
            applyExtraPricing(svcId);
        });
    });
}

// Recomputes the price preview for svcId using whichever duration variant
// is currently chosen (see getChosenExtraDurationVariant above) — same
// rate-type formula selectExtraService always used, just driven by the
// chosen variant's own regular/promo/active price instead of always the
// service's default duration.
function applyExtraPricing(svcId) {
    const cfg       = apptRateConfig[extraModalApptId] || {};
    const rateType  = cfg.rate_type  || 'regular';
    const partnerId = cfg.partner_id || null;
    const variant   = getChosenExtraDurationVariant(svcId);
    const pricing   = variant || svcDurationPricing[svcId]; // no duration rows at all — same fallback as before
    const active    = variant
        ? { price: variant.active_price, is_promo_active: variant.is_promo_active }
        : getActiveDurationPriceJs(pricing);
    const priceInp  = document.getElementById('extra-modal-price');
    const hintEl    = document.getElementById('extra-modal-price-hint');

    let charged = active.price, formula = active.is_promo_active ? 'Promo price (active now)' : 'Regular price';
    switch (rateType) {
        case 'home':
            // Legacy estimate formula, kept as-is -- the server computes the
            // real charge from the service's actual home_service_price.
            const regPrice = pricing ? pricing.regular_price : 0;
            charged = (regPrice * 2) + 300;
            formula = `(₱${regPrice.toFixed(2)} × 2) + ₱300`;
            break;
        case 'hotel':
            if (partnerId && partnerRatesData[partnerId]?.[svcId] !== undefined) {
                charged = parseFloat(partnerRatesData[partnerId][svcId]);
                formula = 'Partner rate';
            } else {
                charged = active.price;
                formula = (partnerId ? 'No partner rate — using ' : '') + (active.is_promo_active ? 'promo price' : 'regular price');
            }
            break;
        case 'influencer':
            charged = 0;
            formula = 'Complimentary — ₱0';
            break;
    }
    if (variant && variant.session_count > 1) formula += ` (${variant.session_count}-session package total)`;
    if (priceInp) priceInp.value = charged.toFixed(2);
    if (hintEl)  hintEl.textContent = formula;
}

function selectExtraService(svcId, svcName) {
    document.getElementById('extra-modal-svc-id').value = svcId;
    document.getElementById('extra-modal-selected-name').textContent = svcName;
    document.getElementById('extra-modal-selected').style.display = 'flex';
    document.getElementById('extra-modal-search').style.display = 'none';
    document.getElementById('extra-modal-svc-list').style.display = 'none';

    updateExtraDurationPicker(svcId);
    applyExtraPricing(svcId);
    updateExtraTherapist(svcId);
    validateExtraModalForm();
}

function clearExtraServiceSelection() {
    document.getElementById('extra-modal-svc-id').value = '';
    document.getElementById('extra-modal-selected').style.display = 'none';
    document.getElementById('extra-modal-search').style.display = '';
    document.getElementById('extra-modal-svc-list').style.display = '';
    document.getElementById('extra-modal-price').value = '';
    document.getElementById('extra-modal-price-hint').textContent = '';
    const durSection = document.getElementById('extra-modal-duration-section');
    if (durSection) durSection.style.display = 'none';
    const durHidden = document.getElementById('extra-modal-duration-id');
    if (durHidden) durHidden.value = '';
    updateExtraTherapist(0);
    validateExtraModalForm();
}

let extraModalSubmitAttempted = false;

function validateExtraModalForm() {
    const svcOk     = !!document.getElementById('extra-modal-svc-id').value;
    const therapSel = document.getElementById('extra-modal-therapist');
    const therapOk  = parseInt(therapSel.value) > 0;
    const priceInp  = document.getElementById('extra-modal-price');
    const pv = priceInp.value.trim();
    const pn = parseFloat(pv);
    const priceOk = pv !== '' && !isNaN(pn) && pn >= 0;
    const valid = svcOk && therapOk && priceOk;

    // Only surface field-level error text after a submit was attempted,
    // so the modal doesn't open already showing red errors.
    if (extraModalSubmitAttempted) {
        const svcErr = document.getElementById('extra-modal-svc-err');
        if (svcErr) svcErr.style.display = svcOk ? 'none' : '';

        const therapErr = document.getElementById('extra-modal-therapist-err');
        if (therapErr) { therapErr.textContent = therapOk ? '' : 'Select a therapist'; therapErr.style.display = therapOk ? 'none' : ''; }

        const priceErr = document.getElementById('extra-modal-price-err');
        if (priceErr) { priceErr.textContent = priceOk ? '' : 'Enter a valid price'; priceErr.style.display = priceOk ? 'none' : ''; }
    }

    const confirmBtn = document.getElementById('extra-modal-confirm');
    confirmBtn.disabled = !valid;
    confirmBtn.style.opacity = valid ? '' : '0.5';
    confirmBtn.style.cursor  = valid ? '' : 'not-allowed';
    return valid;
}

document.addEventListener('DOMContentLoaded', function() {
    const form = document.getElementById('extraServiceForm');
    if (!form) return;
    form.addEventListener('submit', function(e) {
        extraModalSubmitAttempted = true;
        if (!validateExtraModalForm()) e.preventDefault();
    });
});

// ── Collapse / Expand card (smooth max-height transition + localStorage) ──────
function toggleApptCard(headerEl) {
    var card   = headerEl.closest('.appt-card');
    var detail = card ? card.querySelector('.appt-card-detail') : null;
    if (!detail) return;
    var apptId = card.dataset.apptId;
    var isOpen = detail.classList.contains('is-open');
    if (isOpen) {
        detail.classList.remove('is-open');
        headerEl.classList.remove('is-open');
        try { if (apptId) localStorage.removeItem('appt-open-' + apptId); } catch(e) {}
    } else {
        detail.classList.add('is-open');
        headerEl.classList.add('is-open');
        try { if (apptId) localStorage.setItem('appt-open-' + apptId, '1'); } catch(e) {}
    }
}

// Restore previously-open cards on page load
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.appt-card').forEach(function(card) {
        var apptId = card.dataset.apptId;
        if (!apptId) return;
        try {
            if (localStorage.getItem('appt-open-' + apptId) === '1') {
                var detail = card.querySelector('.appt-card-detail');
                var header = card.querySelector('.appt-card-header');
                if (detail) detail.classList.add('is-open');
                if (header) header.classList.add('is-open');
            }
        } catch(e) {}
    });
});

// ── Search / Filter ───────────────────────────────────────────────────────────
function filterAdminAppointments(query) {
    var q        = (query || '').trim().toLowerCase();
    var cards    = document.querySelectorAll('.appt-card');
    var clearBtn = document.getElementById('apptSearchClear');
    if (clearBtn) clearBtn.style.display = q ? '' : 'none';

    var totalVisible = 0;

    cards.forEach(function(card) {
        var search = (card.dataset.search || '').toLowerCase();
        var match  = !q || search.indexOf(q) !== -1;
        card.style.display = match ? '' : 'none';
        if (match) totalVisible++;
    });

    // Show/hide kanban columns based on whether they have visible cards
    document.querySelectorAll('[data-kanban-col]').forEach(function(col) {
        var visibleInCol = 0;
        col.querySelectorAll('.appt-card').forEach(function(c) {
            if (c.style.display !== 'none') visibleInCol++;
        });
        col.style.opacity = (q && visibleInCol === 0) ? '0.4' : '';
    });

    // Show/hide history section
    var historySec = document.getElementById('history-section');
    if (historySec) {
        var visibleInHistory = 0;
        historySec.querySelectorAll('.appt-card').forEach(function(c) {
            if (c.style.display !== 'none') visibleInHistory++;
        });
        historySec.style.opacity = (q && visibleInHistory === 0) ? '0.4' : '';
    }

    // Global "no results" message
    var noResults = document.getElementById('appt-no-results');
    if (noResults) noResults.style.display = (q && totalVisible === 0) ? '' : 'none';
}

function clearApptSearch() {
    var inp = document.getElementById('apptSearchInput');
    if (inp) { inp.value = ''; inp.focus(); }
    filterAdminAppointments('');
}

// ── New-appointment live banner ───────────────────────────────────────────────
(function() {
    var lastSeenId = 0;
    document.querySelectorAll('.appt-card[data-appt-id]').forEach(function(el) {
        var id = parseInt(el.getAttribute('data-appt-id'), 10);
        if (id > lastSeenId) lastSeenId = id;
    });

    var params     = new URLSearchParams(window.location.search);
    var filterDate = params.get('filter_date') || params.get('appt_date') || '';
    var range      = params.get('range') || '';

    var banner = null;

    function showBanner(count) {
        if (!banner) {
            banner = document.createElement('div');
            banner.style.cssText = 'position:fixed;top:1rem;left:50%;transform:translateX(-50%);'
                + 'background:#C96A2C;color:#fff;font-size:0.85rem;font-weight:700;'
                + 'padding:0.5rem 1.25rem;border-radius:999px;cursor:pointer;z-index:99999;'
                + 'box-shadow:0 4px 16px rgba(0,0,0,0.22);white-space:nowrap;';
            banner.onclick = function() { window.location.reload(); };
            document.body.appendChild(banner);
        }
        banner.textContent = '' + count + ' new appointment' + (count === 1 ? '' : 's') + ' — Click to view';
    }

    function pollNewAppts() {
        var url = 'appt_poll.php?since_id=' + lastSeenId
            + '&filter_date=' + encodeURIComponent(filterDate)
            + '&range=' + encodeURIComponent(range);
        fetch(url, { credentials: 'same-origin' })
            .then(function(r) { return r.ok ? r.json() : null; })
            .then(function(data) {
                if (data && data.new_count > 0) showBanner(data.new_count);
            })
            .catch(function() { /* silent — network hiccup, keep last known state */ });
    }

    setInterval(pollNewAppts, 3000);
})();

// ── COMPLETE PAYMENT MODAL ────────────────────────────────────────────────────
var cmData  = window.cmData || {};
var cmState = { apptId: 0, payMethod: 'cash', discType: 'none' };

function cmFmt(n) {
    return parseFloat(n).toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
}
function cmDiscLabel(type) {
    return {none:'None', voucher:'Voucher', senior:'Senior Citizen (20%)', pwd:'PWD (20%)', employee:'Staff (<?php echo STAFF_DISCOUNT_PCT; ?>%)', celebration:'Celebration Discount'}[type] || type;
}

function cmSetDiscount(type) {
    cmState.discType = type;
    ['none','voucher','senior','pwd','employee','celebration'].forEach(function(t) {
        var btn = document.getElementById('cm-discbtn-' + t);
        if (!btn) return;
        btn.style.borderColor = (t === type) ? 'var(--gold)' : 'var(--border2)';
        btn.style.background  = (t === type) ? '#fff8f2'    : 'var(--bg3)';
    });
    document.getElementById('cm-voucher-inputs').style.display    = (type === 'voucher')     ? 'block' : 'none';
    document.getElementById('cm-celeb-inputs').style.display      = (type === 'celebration') ? 'block' : 'none';
    cmRecompute();
}

function cmRecompute() {
    var orig    = cmState.originalTotal  || 0;
    var bDisc   = cmState.bookingDisc    || 0;
    var extras  = cmState.extrasTotal    || 0;
    var already = cmState.alreadyPaid    || 0;
    var vtype   = document.getElementById('cm-voucher-type')?.value  || 'cash';
    var vvalue  = parseFloat(document.getElementById('cm-voucher-value')?.value) || 0;

    // Always run full formula so extras-with-balance are never hidden behind the
    // isPaid shortcut. isPaid affects only visual styling, not the payment gate.
    var gross = orig + extras;

    var cdAmt = 0;
    var dtype = cmState.discType;
    if (dtype === 'senior' || dtype === 'pwd') {
        cdAmt = Math.round(gross * 0.20 * 100) / 100;
    } else if (dtype === 'employee') {
        cdAmt = Math.round(gross * <?php echo STAFF_DISCOUNT_PCT; ?>) / 100;
    } else if (dtype === 'celebration') {
        var cpct = parseFloat(document.getElementById('cm-celeb-pct')?.value) || 0;
        cdAmt = Math.round(gross * Math.min(100, cpct) / 100 * 100) / 100;
    } else if (dtype === 'voucher') {
        if (vtype === 'percent') {
            cdAmt = Math.round(gross * Math.min(100, vvalue) / 100 * 100) / 100;
        } else {
            cdAmt = Math.min(Math.max(0, vvalue), gross);
        }
    }
    cdAmt = Math.max(0, Math.min(cdAmt, Math.max(0, gross - bDisc)));

    // When `already` > 0 (e.g. Pay Now was used at check-in), the advance was
    // necessarily already folded into that fully-paid amount -- subtracting it
    // again here would double-count the same money. Only apply it standalone
    // when the order hasn't been paid yet (Pay Later path).
    var advPay   = already > 0 ? 0 : (parseFloat(document.getElementById('cm-advance-pay')?.value) || 0);
    var totalDue = Math.max(0, gross - bDisc - cdAmt - advPay - already);

    // Build breakdown
    var rs = 'display:flex;justify-content:space-between;margin-bottom:0.28rem;';
    var gray = 'color:var(--gray);';
    var amber = 'color:#b45309;';
    var rust  = 'color:#C96A2C;';
    var html = '';
    html += '<div style="' + rs + '"><span style="' + gray + '">Original session</span><span>₱' + cmFmt(orig) + '</span></div>';
    if (extras > 0) html += '<div style="' + rs + '"><span style="' + gray + '">Extra services</span><span>₱' + cmFmt(extras) + '</span></div>';
    html += '<div style="' + rs + 'border-top:1px solid var(--border2);padding-top:0.28rem;margin-top:0.1rem;font-weight:600;"><span>Subtotal</span><span>₱' + cmFmt(gross) + '</span></div>';
    if (bDisc > 0) html += '<div style="' + rs + '"><span style="' + amber + '">' + cmDiscLabel(cmState.bookingDiscType) + ' (booking)</span><span style="' + amber + '">−₱' + cmFmt(bDisc) + '</span></div>';
    if (cdAmt > 0) {
        var cdLabel = cmDiscLabel(dtype);
        if (dtype === 'voucher')     cdLabel += ' (' + (vtype === 'percent' ? vvalue + '% off' : '₱ off') + ')';
        if (dtype === 'celebration') cdLabel += ' (' + (parseFloat(document.getElementById('cm-celeb-pct')?.value)||0) + '% off)';
        html += '<div style="' + rs + '"><span style="' + amber + '">' + cdLabel + '</span><span style="' + amber + '">−₱' + cmFmt(cdAmt) + '</span></div>';
    }
    if (advPay > 0) html += '<div style="' + rs + '"><span style="' + rust + '">Advance (pre-recorded)</span><span style="' + rust + '">−₱' + cmFmt(advPay) + '</span></div>';
    if (already > 0) {
        var alrStyle = cmState.isPaid ? 'color:#198754;font-weight:600;' : gray;
        var alrLabel = cmState.isPaid ? 'Paid at check-in' : 'Already paid';
        html += '<div style="' + rs + '"><span style="' + alrStyle + '">' + alrLabel + '</span><span style="' + alrStyle + '">−₱' + cmFmt(already) + '</span></div>';
    }
    var tcolor = totalDue > 0 ? 'var(--brown)' : '#198754';
    html += '<div style="' + rs + 'border-top:1px solid var(--border2);padding-top:0.4rem;margin-top:0.15rem;font-weight:700;font-size:0.9rem;"><span>TOTAL DUE</span><span style="color:' + tcolor + ';">₱' + cmFmt(totalDue) + '</span></div>';
    document.getElementById('cm-breakdown').innerHTML = html;

    var noPayEl  = document.getElementById('cm-no-payment');
    var paySecEl = document.getElementById('cm-payment-section');
    if (totalDue <= 0) {
        noPayEl.style.display  = 'block';
        paySecEl.style.display = 'none';
    } else {
        noPayEl.style.display  = 'none';
        paySecEl.style.display = 'block';
        cmSelectPayment(cmState.payMethod || 'cash');
    }
}

function openCompleteModal(apptId) {
    var data = cmData[apptId];
    if (!data) return;
    cmState.apptId         = apptId;
    cmState.payMethod      = 'cash';
    cmState.discType       = 'none';
    var unpaidBillto = document.getElementById('cm-unpaid-billto');
    if (unpaidBillto) unpaidBillto.value = '';
    var unpaidNameWrap = document.getElementById('cm-unpaid-name-wrap');
    if (unpaidNameWrap) unpaidNameWrap.style.display = 'none';
    cmState.originalTotal  = data.originalTotal;
    cmState.bookingDisc    = data.bookingDisc;
    cmState.bookingDiscType= data.bookingDiscType;
    cmState.extrasTotal    = data.extrasTotal;
    cmState.alreadyPaid    = data.alreadyPaid;
    cmState.isPaid         = (data.paymentStatus === 'paid');

    document.getElementById('cm-customer-name').textContent = data.name;

    var noticeEl = document.getElementById('cm-booking-disc-notice');
    var noticeText = document.getElementById('cm-booking-disc-text');
    if (data.bookingDisc > 0) {
        noticeEl.style.display = 'block';
        noticeText.textContent = 'Already applied at booking: ' + cmDiscLabel(data.bookingDiscType) + ' −₱' + cmFmt(data.bookingDisc);
    } else {
        noticeEl.style.display = 'none';
    }

    var vtype  = document.getElementById('cm-voucher-type');
    var vvalue = document.getElementById('cm-voucher-value');
    if (vtype)  vtype.value  = 'cash';
    if (vvalue) vvalue.value = '0';
    var pinErr = document.getElementById('cm-pin-error');
    var pinInp = document.getElementById('cm-pin-input');
    if (pinErr) pinErr.textContent = '';
    if (pinInp) pinInp.value = '';

    // Show/hide discount section based on whether payment was already collected
    var discSec = document.getElementById('cm-disc-section');
    var voucherInputs = document.getElementById('cm-voucher-inputs');
    if (discSec)      discSec.style.display      = cmState.isPaid ? 'none' : 'block';
    if (voucherInputs) voucherInputs.style.display = 'none';

    // Advance payment — pre-fill from booking record
    var advRow = document.getElementById('cm-advance-row');
    var advInp = document.getElementById('cm-advance-pay');
    var advAmt = data.advancePayment || 0;
    if (advInp) advInp.value = advAmt;
    if (advRow) advRow.style.display = advAmt > 0 ? 'block' : 'none';
    // Also prime the hidden form input so it posts even if modal is skipped
    var hiddenAdv = document.getElementById('cp-advance-' + apptId);
    if (hiddenAdv) hiddenAdv.value = advAmt;

    cmSetDiscount('none'); // resets buttons + calls cmRecompute
    document.getElementById('completeModal').style.display = 'flex';
    if (pinInp) setTimeout(function() { pinInp.focus(); }, 120);
}

function closeCompleteModal() {
    document.getElementById('completeModal').style.display = 'none';
}

function cmSelectPayment(method) {
    cmState.payMethod = method;
    ['cash','card','qrph','bank','unpaid'].forEach(function(m) {
        var btn = document.getElementById('cm-pay-' + m);
        if (!btn) return;
        btn.style.borderColor = m === method ? '#C96A2C' : '#e5e7eb';
        btn.style.background  = m === method ? '#fff8f2' : '';
    });
    var nameWrap = document.getElementById('cm-unpaid-name-wrap');
    if (nameWrap) nameWrap.style.display = (method === 'unpaid') ? 'block' : 'none';
}

function submitComplete() {
    var confirmBtn = document.getElementById('cm-confirm-btn');
    if (confirmBtn) { confirmBtn.disabled = true; confirmBtn.textContent = 'Processing…'; }
    var pinInp = document.getElementById('cm-pin-input');
    var pinErr = document.getElementById('cm-pin-error');
    if (pinErr) pinErr.textContent = '';
    if (_isCashier && pinInp) {
        var pin = pinInp.value.trim();
        if (!/^\d{4}$/.test(pin)) {
            if (pinErr) pinErr.textContent = 'Please enter your 4-digit PIN.';
            pinInp.focus(); return;
        }
        var hiddenPin = document.getElementById('cp-pin-' + cmState.apptId);
        if (hiddenPin) hiddenPin.value = pin;
    }
    var hiddenMethod  = document.getElementById('cp-method-'  + cmState.apptId);
    var hiddenCdType  = document.getElementById('cp-cdtype-'  + cmState.apptId);
    var hiddenCvType  = document.getElementById('cp-cvtype-'  + cmState.apptId);
    var hiddenCvVal   = document.getElementById('cp-cvvalue-' + cmState.apptId);
    var hiddenAdv     = document.getElementById('cp-advance-' + cmState.apptId);
    var hiddenBillto  = document.getElementById('cp-unpaid-billto-' + cmState.apptId);
    if (hiddenBillto)  hiddenBillto.value  = document.getElementById('cm-unpaid-billto')?.value || '';
    if (hiddenMethod)  hiddenMethod.value  = cmState.payMethod;
    if (hiddenCdType)  hiddenCdType.value  = cmState.discType;
    if (cmState.discType === 'celebration') {
        if (hiddenCvType) hiddenCvType.value = 'percent';
        if (hiddenCvVal)  hiddenCvVal.value  = document.getElementById('cm-celeb-pct')?.value || '0';
    } else {
        if (hiddenCvType) hiddenCvType.value = document.getElementById('cm-voucher-type')?.value  || 'cash';
        if (hiddenCvVal)  hiddenCvVal.value  = document.getElementById('cm-voucher-value')?.value || '0';
    }
    if (hiddenAdv)     hiddenAdv.value     = parseFloat(document.getElementById('cm-advance-pay')?.value) || 0;
    closeCompleteModal();
    var form = document.getElementById('complete-form-' + cmState.apptId);
    if (form) form.submit();
}
</script>

<!-- ══ APPROVE + DISCOUNT FLOW ═══════════════════════════════════════════════ -->

<!-- Hidden approve form submitted after both discount + PIN verified -->
<form method="POST" id="appt-approve-form" style="display:none;">
    <?php echo csrf_field(); ?>
    <input type="hidden" name="action"              value="approve">
    <input type="hidden" name="appt_id"             id="approve-appt-id"         value="">
    <input type="hidden" name="appt_discount_type"  id="approve-discount-type"   value="none">
    <input type="hidden" name="appt_voucher_type"   id="approve-voucher-type"    value="cash">
    <input type="hidden" name="appt_discount_value" id="approve-discount-value"  value="0">
    <input type="hidden" name="appt_payment_method" id="approve-payment-method"  value="cash">
    <?php if (is_cashier()): ?><input type="hidden" name="pin" id="approve-pin-input" value=""><?php endif; ?>
</form>

<!-- STEP 1: Discount Modal -->
<div id="discountModal" style="display:none;position:fixed;inset:0;z-index:9998;
     background:rgba(30,20,10,0.5);backdrop-filter:blur(4px);
     align-items:center;justify-content:center;">
    <div style="background:#fff;border-radius:16px;padding:2rem 1.75rem;
                max-width:420px;width:92vw;box-shadow:0 24px 60px rgba(0,0,0,0.2);
                animation:popIn .3s cubic-bezier(.34,1.56,.64,1);">
        <div style="text-align:center;margin-bottom:1.25rem;">
            <div style="width:52px;height:52px;border-radius:50%;background:linear-gradient(135deg,#f59e0b,#d97706);display:flex;align-items:center;justify-content:center;font-size:1.4rem;margin:0 auto 0.75rem;"></div>
            <div style="font-size:1.05rem;font-weight:700;color:var(--brown);">Assign Therapist</div>
            <div style="font-size:0.8rem;color:var(--gray);margin-top:0.3rem;" id="discModalCustomer"></div>
        </div>
        <div id="modal-online-paid-info" style="display:none;background:rgba(22,163,74,0.08);border:1px solid rgba(22,163,74,0.2);border-radius:10px;padding:0.85rem;text-align:center;font-size:0.85rem;color:#0a3622;margin-bottom:1rem;">
            This appointment was paid online via <strong id="modal-online-method-label"></strong>. Verify and assign the therapist.
        </div>
        <div id="modal-discount-section" style="display:none;">
        <p style="font-size:0.82rem;color:var(--gray);text-align:center;margin-bottom:1rem;">Does this customer have a discount or voucher?</p>
        <div style="display:grid;grid-template-columns:repeat(6,1fr);gap:0.4rem;margin-bottom:1rem;">
            <?php foreach (['none'=>['None',''],'senior'=>['Senior','20% off'],'pwd'=>['PWD','20% off'],'employee'=>['Staff',STAFF_DISCOUNT_PCT . '% off']] as $dtype => [$dlbl, $dsub]): ?>
            <div id="dmod-btn-<?php echo $dtype; ?>"
                 onclick="selectDiscModal('<?php echo $dtype; ?>')"
                 style="padding:0.6rem 0.4rem;border:2px solid #e5e7eb;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;<?php echo $dtype==='none'?'border-color:#C96A2C;background:#fff8f2;':''; ?>">
                <div style="font-size:0.72rem;font-weight:700;margin-top:2px;"><?php echo $dlbl; ?></div>
                <?php if ($dsub): ?><div style="font-size:0.65rem;color:#6b7280;"><?php echo $dsub; ?></div><?php endif; ?>
            </div>
            <?php endforeach; ?>
            <button type="button" id="dmod-btn-voucher" onclick="selectDiscModal('voucher')"
                    style="padding:0.55rem 0.4rem;border:2px solid #e5e7eb;border-radius:8px;
                           background:#fff;cursor:pointer;font-size:0.75rem;font-weight:600;
                           color:#374151;text-align:center;transition:all .15s;">
                <br>Voucher
            </button>
            <button type="button" id="dmod-btn-gift_card" onclick="selectDiscModal('gift_card')"
                    style="padding:0.55rem 0.4rem;border:2px solid #e5e7eb;border-radius:8px;
                           background:#fff;cursor:pointer;font-size:0.75rem;font-weight:600;
                           color:#374151;text-align:center;transition:all .15s;">
                <br>Gift Card
            </button>
        </div>
        <div id="dmod-voucher-area" style="display:none;background:#fef9f0;
             border:1px solid #f59e0b;border-radius:10px;padding:0.85rem;margin-bottom:0.85rem;">
            <div style="font-size:0.8rem;font-weight:600;color:#92400e;margin-bottom:0.5rem;"
                 id="dmod-voucher-label">Enter Discount Details</div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                <div>
                    <label style="font-size:0.72rem;color:#6b7280;display:block;margin-bottom:3px;">Type</label>
                    <select id="dmod-voucher-type" onchange="updateDiscModalPreview()"
                            style="width:100%;padding:0.45rem 0.6rem;border:1px solid #e5e7eb;
                                   border-radius:7px;font-size:0.82rem;color:#1a1a1a;background:#fff;">
                        <option value="cash">₱ Fixed Amount Off</option>
                        <option value="percent">% Percentage Off</option>
                    </select>
                </div>
                <div>
                    <label style="font-size:0.72rem;color:#6b7280;display:block;margin-bottom:3px;">Amount</label>
                    <input type="number" id="dmod-voucher-value" min="0" step="0.01"
                           placeholder="e.g. 100 or 30"
                           oninput="updateDiscModalPreview()"
                           style="width:100%;padding:0.45rem 0.6rem;border:1px solid #e5e7eb;
                                  border-radius:7px;font-size:0.82rem;box-sizing:border-box;
                                  color:#1a1a1a;background:#fff;">
                </div>
            </div>
            <div style="font-size:0.72rem;color:#6b7280;margin-top:0.4rem;" id="dmod-voucher-hint">
                Enter ₱ amount or % to deduct from the total.
            </div>
        </div>
        </div><!-- /modal-discount-section -->

        <!-- Payment method selection (hidden — payment collected at check-in) -->
        <div id="modal-payment-section" style="display:none;margin-bottom:1rem;">
            <div style="font-size:0.78rem;font-weight:700;color:var(--brown);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.5rem;">Payment Method</div>
            <div style="display:grid;grid-template-columns:repeat(6,1fr);gap:0.4rem;">
                <div id="dmod-pay-cash"
                     onclick="selectPayModal('cash')"
                     style="padding:0.6rem 0.3rem;border:2px solid #C96A2C;background:#fff8f2;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;">
                    <div style="font-size:1rem;"></div>
                    <div style="font-size:0.68rem;font-weight:700;margin-top:2px;color:#3B2A1A;">Cash</div>
                </div>
                <div id="dmod-pay-qrph"
                     onclick="selectPayModal('qrph')"
                     style="padding:0.6rem 0.3rem;border:2px solid #e5e7eb;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;">
                    <div style="font-size:1rem;"></div>
                    <div style="font-size:0.68rem;font-weight:700;margin-top:2px;color:#3B2A1A;">QR Ph</div>
                </div>
                <div id="dmod-pay-gcash"
                     onclick="selectPayModal('gcash')"
                     style="padding:0.6rem 0.3rem;border:2px solid #e5e7eb;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;">
                    <div style="font-size:1rem;"></div>
                    <div style="font-size:0.68rem;font-weight:700;margin-top:2px;color:#3B2A1A;">GCash</div>
                </div>
                <div id="dmod-pay-maya"
                     onclick="selectPayModal('maya')"
                     style="padding:0.6rem 0.3rem;border:2px solid #e5e7eb;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;">
                    <div style="font-size:1rem;"></div>
                    <div style="font-size:0.68rem;font-weight:700;margin-top:2px;color:#3B2A1A;">Maya</div>
                </div>
                <div id="dmod-pay-bpi_debit"
                     onclick="selectPayModal('bpi_debit')"
                     style="padding:0.6rem 0.3rem;border:2px solid #e5e7eb;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;">
                    <div style="font-size:1rem;"></div>
                    <div style="font-size:0.68rem;font-weight:700;margin-top:2px;color:#3B2A1A;">BPI Debit</div>
                </div>
                <div id="dmod-pay-bpi_credit"
                     onclick="selectPayModal('bpi_credit')"
                     style="padding:0.6rem 0.3rem;border:2px solid #e5e7eb;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;">
                    <div style="font-size:1rem;"></div>
                    <div style="font-size:0.68rem;font-weight:700;margin-top:2px;color:#3B2A1A;">BPI Credit</div>
                </div>
            </div>
        </div>
        <p id="modal-checkin-note"
           style="font-size:0.83rem;color:var(--gray);text-align:center;
                  margin:0 0 1rem;padding:0.6rem;
                  background:var(--bg3,#f5f5f5);border-radius:8px;">
            Discount and payment will be collected when the customer arrives for Check In.
        </p>
        <div id="dmod-preview" style="display:none;background:rgba(22,163,74,0.08);border:1px solid rgba(22,163,74,0.3);border-radius:8px;padding:0.6rem 0.85rem;font-size:0.82rem;color:#15803d;margin-bottom:0.85rem;"></div>
        <div style="display:flex;gap:0.65rem;margin-top:0.5rem;">
            <button type="button" onclick="closeDiscountModal()" class="btn btn-secondary" style="flex:1;">Cancel</button>
            <button type="button" onclick="proceedToPIN()" class="btn btn-primary" style="flex:2;">Next: Enter PIN →</button>
        </div>
    </div>
</div>

<!-- STEP 2: PIN Modal -->
<div id="pinModal" style="display:none;position:fixed;inset:0;z-index:9999;
     background:rgba(30,20,10,0.55);backdrop-filter:blur(4px);
     align-items:center;justify-content:center;">
    <div style="background:#fff;border-radius:16px;padding:2rem 1.75rem;
                max-width:380px;width:92vw;box-shadow:0 24px 60px rgba(0,0,0,0.22);
                animation:popIn .3s cubic-bezier(.34,1.56,.64,1);">
        <div style="text-align:center;margin-bottom:1.25rem;">
            <div style="width:52px;height:52px;border-radius:50%;background:linear-gradient(135deg,var(--rust),var(--brown));display:flex;align-items:center;justify-content:center;font-size:1.4rem;margin:0 auto 0.75rem;"></div>
            <div style="font-size:1.05rem;font-weight:700;color:var(--brown);">Confirm Approval</div>
            <div style="font-size:0.8rem;color:var(--gray);margin-top:0.3rem;" id="pinModalDesc"></div>
        </div>
        <?php if (!is_cashier()): ?>
        <div style="background:rgba(25,135,84,0.08);border:1px solid rgba(25,135,84,0.2);border-radius:10px;padding:0.85rem;text-align:center;font-size:0.85rem;color:#0a3622;margin-bottom:1rem;">
            Logged in as <strong><?php echo htmlspecialchars($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Admin'); ?></strong>. No PIN required.
        </div>
        <?php else: ?>
        <div id="pinInputArea">
            <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;text-align:center;margin-bottom:0.65rem;text-transform:uppercase;letter-spacing:.05em;">Enter your 4-digit PIN</label>
            <input type="password" id="pinInput" maxlength="4" inputmode="numeric" placeholder="• • • •"
                   style="width:100%;padding:0.85rem;border:2px solid var(--border2);border-radius:10px;font-size:1.6rem;text-align:center;letter-spacing:0.4em;color:var(--brown);background:var(--bg3);box-sizing:border-box;font-family:monospace;transition:border-color .15s;"
                   oninput="this.value=this.value.replace(/\D/g,'')">
            <div id="pinError" style="color:#dc2626;font-size:0.78rem;text-align:center;margin-top:0.5rem;min-height:1.1em;"></div>
        </div>
        <?php endif; ?>
        <div style="display:flex;gap:0.65rem;margin-top:1.1rem;">
            <button type="button" onclick="closePinModal()" class="btn btn-secondary" style="flex:1;">← Back</button>
            <button type="button" id="pinConfirmBtn" onclick="submitApproval()" class="btn btn-primary" style="flex:2;">Approve</button>
        </div>
        <div style="margin-top:0.85rem;text-align:center;font-size:0.72rem;color:var(--gray);">Action recorded under your name for accountability.</div>
    </div>
</div>

<!-- ══ CHECK-IN MODAL ═════════════════════════════════════════════════════════ -->
<!-- ══ PAY FOR GROUP (Book Now bookings) ═══════════════════════════════════ -->
<div id="groupPayModal" style="display:none;position:fixed;inset:0;z-index:9998;background:rgba(59,42,26,0.5);align-items:center;justify-content:center;padding:1rem;">
    <div style="background:#fff;border-radius:14px;width:100%;max-width:520px;max-height:90vh;overflow-y:auto;box-shadow:0 18px 50px rgba(0,0,0,0.2);">
        <div style="display:flex;justify-content:space-between;align-items:center;padding:1rem 1.25rem;border-bottom:1px solid var(--border2);background:var(--bg3);">
            <strong style="color:var(--brown);">Pay for group</strong>
            <button type="button" onclick="closeGroupPay()" style="border:0;background:none;font-size:1.1rem;cursor:pointer;color:var(--gray);">✕</button>
        </div>
        <div style="padding:1rem 1.25rem;">
            <p style="font-size:0.78rem;color:var(--gray);margin:0 0 0.75rem;">Tick the guests this payment covers. Each guest's discount applies to their own services only.</p>
            <div id="gp-guests" style="display:flex;flex-direction:column;gap:0.6rem;"></div>
            <label style="font-size:0.78rem;font-weight:600;color:var(--brown);display:block;margin:1rem 0 0.4rem;">Payment Method</label>
            <select id="gp-method" style="width:100%;padding:0.55rem 0.75rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);font-size:0.88rem;">
                <option value="cash">Cash</option><option value="gcash">GCash</option>
                <option value="maya">Maya</option><option value="card">Card</option><option value="qrph">QR Ph</option>
            </select>
            <div style="display:flex;justify-content:space-between;font-weight:800;font-size:1rem;color:var(--brown);margin-top:1rem;padding-top:0.6rem;border-top:1px solid var(--border2);">
                <span>Collect now</span><span id="gp-total">₱0.00</span>
            </div>
            <?php if (is_cashier()): ?>
            <label style="font-size:0.78rem;font-weight:600;color:var(--brown);display:block;margin:0.9rem 0 0.4rem;">Receptionist PIN</label>
            <input type="password" id="gp-pin-input" maxlength="4" placeholder="••••" inputmode="numeric"
                   style="width:110px;padding:0.5rem;border:1px solid var(--border2);border-radius:8px;text-align:center;letter-spacing:0.25em;">
            <?php endif; ?>
            <div style="display:flex;gap:0.5rem;margin-top:1.1rem;">
                <button type="button" class="btn btn-secondary" style="flex:1;" onclick="closeGroupPay()">Cancel</button>
                <button type="button" class="btn btn-primary" style="flex:2;" id="gp-submit" onclick="submitGroupPay()">Record payment</button>
            </div>
        </div>
        <form id="groupPayForm" method="POST" style="display:none;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="pay_group">
            <input type="hidden" name="booking_group" id="gp-group" value="">
            <input type="hidden" name="guest_discounts" id="gp-discounts" value="{}">
            <input type="hidden" name="pay_method" id="gp-method-hidden" value="cash">
            <?php if (is_cashier()): ?><input type="hidden" name="pin" id="gp-pin-hidden" value=""><?php endif; ?>
        </form>
    </div>
</div>
<script>
var GP_DISC = [['none', 'None', 0], ['senior', 'Senior 20%', 20], ['pwd', 'PWD 20%', 20], ['employee', 'Staff <?php echo STAFF_DISCOUNT_PCT; ?>%', <?php echo STAFF_DISCOUNT_PCT; ?>]];
var _gpGuests = [];
function _gpEsc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
function openGroupPay(group) {
    document.getElementById('gp-group').value = group;
    document.getElementById('gp-guests').innerHTML = '<div style="color:var(--gray);font-size:0.82rem;">Loading…</div>';
    document.getElementById('groupPayModal').style.display = 'flex';
    fetch('appointments.php?ajax=group_bill&group=' + encodeURIComponent(group), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (data) { _gpGuests = (data.guests || []).map(function (g) { g.on = true; g.disc = 'none'; return g; }); gpRender(); })
        .catch(function () { document.getElementById('gp-guests').innerHTML = '<div style="color:var(--red);font-size:0.82rem;">Could not load the group. Close and try again.</div>'; });
}
function closeGroupPay() { document.getElementById('groupPayModal').style.display = 'none'; }
function gpRender() {
    var box = document.getElementById('gp-guests');
    if (!_gpGuests.length) { box.innerHTML = '<div style="color:var(--gray);font-size:0.82rem;">Everyone in this group has already paid.</div>'; gpTotal(); return; }
    box.innerHTML = _gpGuests.map(function (g, i) {
        var pct = GP_DISC.filter(function (d) { return d[0] === g.disc; })[0][2];
        var due = Math.max(0, g.subtotal - Math.round((g.eligible !== undefined ? Math.min(g.eligible, g.subtotal) : g.subtotal) * pct) / 100 - (g.advance || 0));
        return '<div style="border:1px solid var(--border2);border-radius:10px;padding:0.6rem 0.75rem;' + (g.on ? '' : 'opacity:0.55;') + '">' +
            '<label style="display:flex;justify-content:space-between;align-items:center;gap:0.5rem;font-weight:700;color:var(--brown);cursor:pointer;">' +
            '<span><input type="checkbox" ' + (g.on ? 'checked' : '') + ' onchange="_gpGuests[' + i + '].on=this.checked;gpRender()"> ' + _gpEsc(g.name) + '</span>' +
            '<span>₱' + due.toFixed(2) + '</span></label>' +
            g.services.map(function (s) { return '<div style="display:flex;justify-content:space-between;font-size:0.75rem;color:var(--gray);padding-left:1.4rem;"><span>' + _gpEsc(s.name) + '</span><span>₱' + s.amount.toFixed(2) + '</span></div>'; }).join('') +
            (g.advance > 0 ? '<div style="display:flex;justify-content:space-between;font-size:0.75rem;color:#C96A2C;padding-left:1.4rem;"><span>Advance paid at booking</span><span>−₱' + g.advance.toFixed(2) + '</span></div>' : '') +
            '<div style="display:flex;flex-wrap:wrap;gap:0.3rem;padding-left:1.4rem;margin-top:0.4rem;">' +
            GP_DISC.map(function (d) { var sel = g.disc === d[0]; return '<button type="button" onclick="_gpGuests[' + i + '].disc=\'' + d[0] + '\';gpRender()" style="border:1px solid ' + (sel ? '#C96A2C' : 'var(--border2)') + ';background:' + (sel ? '#C96A2C' : '#fff') + ';color:' + (sel ? '#fff' : 'var(--brown)') + ';border-radius:20px;padding:0.15rem 0.55rem;font-size:0.7rem;font-weight:700;cursor:pointer;">' + d[1] + '</button>'; }).join('') +
            '</div></div>';
    }).join('');
    gpTotal();
}
function gpTotal() {
    var t = 0, any = false;
    _gpGuests.forEach(function (g) { if (!g.on) return; any = true; var pct = GP_DISC.filter(function (d) { return d[0] === g.disc; })[0][2]; t += Math.max(0, g.subtotal - Math.round((g.eligible !== undefined ? Math.min(g.eligible, g.subtotal) : g.subtotal) * pct) / 100 - (g.advance || 0)); });
    document.getElementById('gp-total').textContent = '₱' + t.toFixed(2);
    document.getElementById('gp-submit').disabled = !any;
}
function submitGroupPay() {
    var map = {};
    _gpGuests.forEach(function (g) { if (g.on) map[g.name] = g.disc; });
    if (!Object.keys(map).length) { uiAlert('Tick at least one guest.'); return; }
    document.getElementById('gp-discounts').value = JSON.stringify(map);
    document.getElementById('gp-method-hidden').value = document.getElementById('gp-method').value;
    var pinV = document.getElementById('gp-pin-input'), pinH = document.getElementById('gp-pin-hidden');
    if (pinV && pinH) { if (!/^\d{4}$/.test(pinV.value)) { uiAlert('Enter your 4-digit PIN.'); return; } pinH.value = pinV.value; }
    document.getElementById('gp-submit').disabled = true;
    document.getElementById('groupPayForm').submit();
}
</script>

<div id="checkinModal" style="display:none;position:fixed;inset:0;z-index:9998;
     background:rgba(30,20,10,0.5);backdrop-filter:blur(4px);
     align-items:center;justify-content:center;">
    <div style="background:#fff;border-radius:16px;padding:2rem 1.75rem;
                max-width:400px;width:92vw;box-shadow:0 24px 60px rgba(0,0,0,0.2);
                animation:popIn .3s cubic-bezier(.34,1.56,.64,1);">
        <div style="text-align:center;margin-bottom:1.25rem;">
            <div style="width:52px;height:52px;border-radius:50%;background:linear-gradient(135deg,#22c55e,#16a34a);display:flex;align-items:center;justify-content:center;font-size:1.4rem;margin:0 auto 0.75rem;"></div>
            <div style="font-size:1.05rem;font-weight:700;color:var(--brown);">Customer Check-In</div>
            <div style="font-size:0.8rem;color:var(--gray);margin-top:0.3rem;" id="ciCustomerName"></div>
        </div>

        <!-- Bill summary -->
        <div id="checkin-bill-summary" style="margin-bottom:1rem;padding:0.8rem;background:var(--bg3);border-radius:10px;">
            <div id="checkin-bill-title" style="font-size:0.78rem;font-weight:700;color:var(--brown);margin-bottom:0.5rem;">Buong Bill</div>
            <div id="checkin-bill-lines"></div>
            <div id="checkin-discount-line" style="display:none;justify-content:space-between;font-size:0.8rem;color:#dc3545;margin-top:0.25rem;">
                <span>Discount</span><span class="disc-amt">−₱0.00</span>
            </div>
            <div id="checkin-advance-line" style="display:none;justify-content:space-between;font-size:0.8rem;color:#C96A2C;margin-top:0.25rem;">
                <span>Advance (pre-recorded)</span><span class="adv-amt">−₱0.00</span>
            </div>
            <div style="display:flex;justify-content:space-between;font-weight:800;padding-top:0.5rem;border-top:1px solid var(--border2);margin-top:0.4rem;font-size:0.88rem;">
                <span>Total<span id="checkin-total-label" style="font-weight:400;font-size:0.7rem;color:var(--gray);display:none;"> (remaining to collect)</span></span>
                <span id="checkin-bill-total">₱0.00</span>
            </div>
        </div>

        <!-- Pay Now / Pay Later toggle -->
        <div id="ci-paid-notice" style="display:none;background:#d1e7dd;border:1px solid #198754;border-radius:8px;padding:0.75rem 0.9rem;font-size:0.82rem;color:#0f5132;margin-bottom:1rem;">
            Already paid (group payment). Nothing to collect at check-in.
        </div>
        <div id="ci-pay-timing">
        <div style="font-size:0.78rem;font-weight:700;color:var(--brown);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.5rem;">Payment Timing</div>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;margin-bottom:1rem;">
            <button type="button" id="ci-pay-now-btn" onclick="setCheckinPayMode('now')"
                    style="padding:0.65rem 0.5rem;border:2px solid var(--border2);border-radius:10px;background:#fff;font-size:0.85rem;font-weight:600;cursor:pointer;transition:all .15s;">
                Pay Now
            </button>
            <button type="button" id="ci-pay-later-btn" onclick="setCheckinPayMode('later')"
                    style="padding:0.65rem 0.5rem;border:2px solid var(--border2);border-radius:10px;background:#fff;font-size:0.85rem;font-weight:600;cursor:pointer;transition:all .15s;">
                Pay Later
            </button>
        </div>
        </div>

        <!-- Payment method + discount (Pay Now only) -->
        <div id="ci-pay-method-wrap" style="display:none;margin-bottom:1rem;">
            <label style="font-size:0.78rem;font-weight:600;color:var(--brown);display:block;margin-bottom:0.4rem;">Payment Method</label>
            <select id="ci-pay-method-select"
                    style="width:100%;padding:0.55rem 0.75rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);font-size:0.88rem;color:#1a1a1a;">
                <option value="cash">Cash</option>
                <option value="gcash">GCash</option>
                <option value="maya">Maya</option>
                <option value="card">Card</option>
                <option value="qrph">QR Ph</option>
            </select>
            <div style="margin-top:0.65rem;">
                <label style="font-size:0.78rem;font-weight:600;color:var(--brown);display:block;margin-bottom:0.4rem;">Discount</label>
                <select id="ci-discount-type" onchange="ciToggleVoucherInput()"
                        style="width:100%;padding:0.55rem 0.75rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);font-size:0.88rem;color:#1a1a1a;">
                    <option value="none">None</option>
                    <option value="pwd">PWD (20%)</option>
                    <option value="senior">Senior Citizen (20%)</option>
                    <option value="employee">Employee (<?php echo STAFF_DISCOUNT_PCT; ?>%)</option>
                    <option value="voucher">Voucher</option>
                </select>
                <div id="ci-voucher-wrap" style="display:none;margin-top:0.5rem;">
                    <div style="display:flex;gap:0.4rem;margin-bottom:0.4rem;">
                        <button type="button" id="ci-voucher-type-percent"
                                onclick="ciSetVoucherType('percent')"
                                style="flex:1;padding:0.4rem;border:1px solid var(--border2);border-radius:8px;background:var(--gold);color:#fff;font-size:0.78rem;font-weight:600;cursor:pointer;">
                            % Percentage
                        </button>
                        <button type="button" id="ci-voucher-type-fixed"
                                onclick="ciSetVoucherType('fixed')"
                                style="flex:1;padding:0.4rem;border:1px solid var(--border2);border-radius:8px;background:transparent;color:var(--brown);font-size:0.78rem;font-weight:600;cursor:pointer;">
                            ₱ Fixed Amount
                        </button>
                    </div>
                    <input type="number" id="ci-voucher-value" step="0.01" min="0"
                           placeholder="e.g. 20 (para sa 20%)"
                           oninput="ciRecomputeTotal()"
                           style="width:100%;padding:0.5rem;border:1px solid var(--border2);border-radius:8px;font-size:0.85rem;color:#1a1a1a;background:var(--bg3);box-sizing:border-box;">
                </div>
            </div>
        </div>

        <!-- Pay Later notice -->
        <div id="ci-pay-later-notice" style="display:none;background:#fef9f0;border:1px solid #f59e0b;border-radius:8px;padding:0.75rem 0.9rem;font-size:0.82rem;color:#92400e;margin-bottom:1rem;">
            Payment will be collected when the session is completed.
        </div>

        <form id="checkinForm" method="POST" style="display:none;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action"      value="checkin_appointment">
            <input type="hidden" name="appt_id"     id="ci-appt-id"    value="">
            <input type="hidden" name="pay_choice"    id="ci-pay-choice"    value="">
            <input type="hidden" name="pay_method"    id="ci-pay-method"    value="">
            <input type="hidden" name="discount_type"  id="ci-disc-type"    value="none">
            <input type="hidden" name="voucher_type"   id="ci-vchr-type"    value="cash">
            <input type="hidden" name="voucher_value"  id="ci-vchr-value"   value="0">
            <?php if (is_cashier()): ?><input type="hidden" name="pin" id="ci-pin-hidden" value=""><?php endif; ?>
        </form>

        <?php if (is_cashier()): ?>
        <div style="margin-bottom:0.75rem;">
            <label style="font-size:0.78rem;font-weight:600;color:var(--brown);display:block;margin-bottom:4px;">Your 4-digit PIN</label>
            <input type="password" id="ci-pin-input" maxlength="4" placeholder="••••"
                   style="width:100%;padding:0.5rem 0.75rem;border:1px solid var(--border2);border-radius:8px;
                          background:var(--bg3);color:var(--brown);font-size:1rem;box-sizing:border-box;letter-spacing:0.3em;text-align:center;">
        </div>
        <?php endif; ?>

        <div style="display:flex;gap:0.65rem;margin-top:0.5rem;">
            <button type="button" onclick="closeCheckinModal()" class="btn btn-secondary" style="flex:1;">Cancel</button>
            <button type="button" onclick="submitCheckin()" class="btn btn-success" style="flex:2;">Confirm Check-In</button>
        </div>
    </div>
</div>

<!-- ══ COMPLETE PAYMENT MODAL ══════════════════════════════════════════════ -->
<div id="completeModal" style="display:none;position:fixed;inset:0;z-index:9998;
     background:rgba(30,20,10,0.5);backdrop-filter:blur(4px);
     align-items:center;justify-content:center;">
    <div style="background:#fff;border-radius:16px;padding:2rem 1.75rem;
                max-width:440px;width:92vw;box-shadow:0 24px 60px rgba(0,0,0,0.2);
                animation:popIn .3s cubic-bezier(.34,1.56,.64,1);">
        <div style="text-align:center;margin-bottom:1.25rem;">
            <div style="width:52px;height:52px;border-radius:50%;background:linear-gradient(135deg,#f59e0b,#d97706);display:flex;align-items:center;justify-content:center;font-size:1.4rem;margin:0 auto 0.75rem;"></div>
            <div style="font-size:1.05rem;font-weight:700;color:var(--brown);">Mark Session Complete</div>
            <div style="font-size:0.8rem;color:var(--gray);margin-top:0.3rem;" id="cm-customer-name"></div>
        </div>

        <!-- Booking discount notice (shown if order already has a booking discount) -->
        <div id="cm-booking-disc-notice" style="display:none;background:#fef9f0;border:1px solid #f59e0b;border-radius:8px;padding:0.6rem 0.85rem;margin-bottom:0.75rem;font-size:0.8rem;color:#92400e;">
            <div style="font-weight:700;" id="cm-booking-disc-text"></div>
            <div style="font-size:0.74rem;color:#b45309;margin-top:2px;">Any discount selected below will ADD to this.</div>
        </div>

        <!-- Completion discount selector -->
        <div id="cm-disc-section" style="margin-bottom:0.65rem;">
            <div style="font-size:0.78rem;font-weight:700;color:var(--brown);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.5rem;">Completion Discount</div>
            <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:0.35rem;margin-bottom:0.35rem;">
                <button type="button" id="cm-discbtn-none"     onclick="cmSetDiscount('none')"
                    style="padding:0.5rem 0.2rem;border:2px solid var(--gold);border-radius:8px;background:#fff8f2;cursor:pointer;text-align:center;font-size:0.72rem;font-weight:600;">None</button>
                <button type="button" id="cm-discbtn-voucher"  onclick="cmSetDiscount('voucher')"
                    style="padding:0.5rem 0.2rem;border:2px solid var(--border2);border-radius:8px;background:var(--bg3);cursor:pointer;text-align:center;font-size:0.72rem;font-weight:600;">Voucher</button>
                <button type="button" id="cm-discbtn-celebration" onclick="cmSetDiscount('celebration')"
                    style="padding:0.5rem 0.2rem;border:2px solid var(--border2);border-radius:8px;background:var(--bg3);cursor:pointer;text-align:center;font-size:0.72rem;font-weight:600;">Celebration<br><small style="font-weight:400;">% off</small></button>
            </div>
            <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:0.35rem;">
                <button type="button" id="cm-discbtn-senior"   onclick="cmSetDiscount('senior')"
                    style="padding:0.5rem 0.2rem;border:2px solid var(--border2);border-radius:8px;background:var(--bg3);cursor:pointer;text-align:center;font-size:0.72rem;font-weight:600;">Senior<br><small style="font-weight:400;">20%</small></button>
                <button type="button" id="cm-discbtn-pwd"      onclick="cmSetDiscount('pwd')"
                    style="padding:0.5rem 0.2rem;border:2px solid var(--border2);border-radius:8px;background:var(--bg3);cursor:pointer;text-align:center;font-size:0.72rem;font-weight:600;">PWD<br><small style="font-weight:400;">20%</small></button>
                <button type="button" id="cm-discbtn-employee" onclick="cmSetDiscount('employee')"
                    style="padding:0.5rem 0.2rem;border:2px solid var(--border2);border-radius:8px;background:var(--bg3);cursor:pointer;text-align:center;font-size:0.72rem;font-weight:600;">Staff<br><small style="font-weight:400;">50%</small></button>
            </div>
        </div>

        <!-- Voucher inputs (shown only when voucher selected) -->
        <div id="cm-voucher-inputs" style="display:none;background:#fef9f0;border:1px solid #f59e0b;border-radius:8px;padding:0.75rem;margin-bottom:0.65rem;">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                <div>
                    <label style="font-size:0.72rem;color:var(--gray);display:block;margin-bottom:3px;font-weight:600;">Voucher Type</label>
                    <select id="cm-voucher-type" onchange="cmRecompute()"
                            style="width:100%;padding:0.45rem 0.6rem;border:1px solid var(--border2);border-radius:7px;font-size:0.82rem;background:var(--bg3);">
                        <option value="cash">Cash Off (₱)</option>
                        <option value="percent">% Percentage Off</option>
                    </select>
                </div>
                <div>
                    <label style="font-size:0.72rem;color:var(--gray);display:block;margin-bottom:3px;font-weight:600;">Amount</label>
                    <input type="number" id="cm-voucher-value" min="0" step="0.01" placeholder="0.00" value="0"
                           oninput="cmRecompute()"
                           style="width:100%;padding:0.45rem 0.6rem;border:1px solid var(--border2);border-radius:7px;font-size:0.82rem;box-sizing:border-box;background:var(--bg3);">
                </div>
            </div>
        </div>

        <!-- Celebration discount inputs (shown only when celebration selected) -->
        <div id="cm-celeb-inputs" style="display:none;background:#fef0ff;border:1px solid #d946ef;border-radius:8px;padding:0.75rem;margin-bottom:0.65rem;">
            <div style="font-size:0.72rem;color:#7e22ce;font-weight:600;margin-bottom:0.4rem;">Enter discount percentage for this celebration</div>
            <div style="display:flex;align-items:center;gap:0.5rem;">
                <input type="number" id="cm-celeb-pct" min="0" max="100" step="0.01" placeholder="e.g. 10" value=""
                       oninput="cmRecompute()"
                       style="width:120px;padding:0.45rem 0.6rem;border:1px solid #d946ef;border-radius:7px;font-size:0.9rem;font-weight:700;text-align:center;box-sizing:border-box;">
                <span style="font-size:0.85rem;color:#7e22ce;font-weight:600;">% off the total</span>
            </div>
        </div>

        <!-- Advance payment pre-recorded at booking (hidden when 0) -->
        <div id="cm-advance-row" style="display:none;margin-bottom:0.65rem;background:#fff8f2;border:1px solid rgba(201,106,44,0.3);border-radius:10px;padding:0.6rem 0.85rem;">
            <div style="display:flex;align-items:center;justify-content:space-between;gap:0.5rem;">
                <div>
                    <span style="font-size:0.78rem;font-weight:700;color:#C96A2C;">Advance Payment</span>
                    <span style="font-size:0.72rem;color:var(--gray);margin-left:0.35rem;">(recorded on booking)</span>
                </div>
                <input type="number" id="cm-advance-pay" step="0.01" min="0" value="0"
                       oninput="cmRecompute()"
                       style="width:110px;padding:0.3rem 0.5rem;border:1px solid rgba(201,106,44,0.4);border-radius:7px;background:#fff;font-size:0.85rem;font-weight:700;color:#C96A2C;text-align:right;">
            </div>
        </div>

        <!-- Live breakdown (populated by cmRecompute) -->
        <div id="cm-breakdown" style="background:var(--bg3);border-radius:10px;padding:0.85rem 1rem;margin-bottom:0.85rem;font-size:0.83rem;"></div>

        <!-- No payment needed -->
        <div id="cm-no-payment" style="display:none;background:rgba(22,163,74,0.08);border:1px solid rgba(22,163,74,0.2);border-radius:10px;padding:0.85rem;text-align:center;font-size:0.85rem;color:#0a3622;margin-bottom:1rem;">
            All payments already collected. No outstanding balance.
        </div>

        <!-- Payment method selector (shown only when TOTAL DUE > 0) -->
        <div id="cm-payment-section" style="display:none;margin-bottom:1rem;">
            <div style="font-size:0.78rem;font-weight:700;color:var(--brown);text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.5rem;">Payment Method</div>
            <div style="display:grid;grid-template-columns:repeat(4,1fr);gap:0.5rem;">
                <div id="cm-pay-cash" onclick="cmSelectPayment('cash')"
                     style="padding:0.7rem 0.4rem;border:2px solid #C96A2C;background:#fff8f2;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;">
                    <div style="font-size:1rem;"></div>
                    <div style="font-size:0.72rem;font-weight:700;margin-top:2px;color:#3B2A1A;">Cash</div>
                </div>
                <div id="cm-pay-card" onclick="cmSelectPayment('card')"
                     style="padding:0.7rem 0.4rem;border:2px solid #e5e7eb;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;">
                    <div style="font-size:1rem;"></div>
                    <div style="font-size:0.72rem;font-weight:700;margin-top:2px;color:#3B2A1A;">Card</div>
                </div>
                <div id="cm-pay-qrph" onclick="cmSelectPayment('qrph')"
                     style="padding:0.7rem 0.4rem;border:2px solid #e5e7eb;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;">
                    <div style="font-size:1rem;"></div>
                    <div style="font-size:0.72rem;font-weight:700;margin-top:2px;color:#3B2A1A;">QR Ph</div>
                </div>
                <div id="cm-pay-bank" onclick="cmSelectPayment('bank')"
                     style="padding:0.7rem 0.4rem;border:2px solid #e5e7eb;border-radius:10px;text-align:center;cursor:pointer;transition:all .15s;">
                    <div style="font-size:1rem;"></div>
                    <div style="font-size:0.72rem;font-weight:700;margin-top:2px;color:#3B2A1A;">Bank Transfer</div>
                </div>
            </div>
            <div id="cm-pay-unpaid" onclick="cmSelectPayment('unpaid')"
                 style="margin-top:0.5rem;padding:0.6rem 0.75rem;border:2px dashed #e5e7eb;border-radius:10px;cursor:pointer;transition:all .15s;">
                <div style="font-size:0.82rem;font-weight:700;color:#92400e;">Unpaid — Charge to Account</div>
                <div style="font-size:0.7rem;color:var(--gray);margin-top:2px;">Corporate/hotel billing — records this as a receivable in Unpaids Corp instead of collecting payment now.</div>
            </div>
            <div id="cm-unpaid-name-wrap" style="display:none;margin-top:0.6rem;">
                <label style="font-size:0.75rem;font-weight:600;color:var(--brown);display:block;margin-bottom:4px;">Bill To (Company / Client Name)</label>
                <input type="text" id="cm-unpaid-billto" placeholder="e.g. Iloilo Grand Hotel — leave blank to use customer name"
                       style="width:100%;padding:0.5rem 0.75rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.83rem;box-sizing:border-box;">
            </div>
        </div>

        <?php if (is_cashier()): ?>
        <div style="margin-bottom:1rem;">
            <label style="font-size:0.78rem;font-weight:600;color:var(--brown);display:block;margin-bottom:4px;">Your 4-digit PIN</label>
            <input type="password" id="cm-pin-input" maxlength="4" placeholder="••••"
                   style="width:100%;padding:0.5rem 0.75rem;border:1px solid var(--border2);border-radius:8px;
                          background:var(--bg3);color:var(--brown);font-size:1rem;box-sizing:border-box;
                          letter-spacing:0.3em;text-align:center;">
            <div id="cm-pin-error" style="color:#dc2626;font-size:0.78rem;margin-top:0.4rem;min-height:1.1em;"></div>
        </div>
        <?php endif; ?>

        <div style="display:flex;gap:0.65rem;margin-top:0.5rem;">
            <button type="button" onclick="closeCompleteModal()" class="btn btn-secondary" style="flex:1;">Cancel</button>
            <button type="button" onclick="submitComplete()" class="btn btn-primary" style="flex:2;" id="cm-confirm-btn">Complete Session</button>
        </div>
        <div style="margin-top:0.85rem;text-align:center;font-size:0.72rem;color:var(--gray);">Action recorded under your name for accountability.</div>
    </div>
</div>

<style>
@keyframes popIn { from { transform:scale(.85);opacity:0; } to { transform:scale(1);opacity:1; } }
#pinInput:focus { outline:none;border-color:var(--rust); }

/* ── Appointment Cards ────────────────────────────────────────────────────── */
.appt-card {
    background:#fff;
    border-radius:10px;
    box-shadow:0 1px 5px rgba(0,0,0,0.07);
    margin-bottom:0.55rem;
    overflow:hidden;
    transition:box-shadow .15s;
}
.appt-card:last-child { margin-bottom:0; }
.appt-card:hover { box-shadow:0 3px 10px rgba(0,0,0,0.11); }

.appt-card-header {
    display:flex;
    align-items:center;
    gap:0.6rem;
    padding:0.6rem 0.85rem;
    cursor:pointer;
    user-select:none;
    background:#fff;
    border-bottom:1px solid transparent;
    transition:background .12s;
}
.appt-card-header:hover { background:var(--bg3,#f7f5f2); }
.appt-card-header.is-open { border-bottom-color:var(--border2,#e5e0d8); }

.appt-name {
    font-size:0.875rem;
    font-weight:700;
    color:var(--brown,#3B2A1A);
    margin:0 0 0.15rem;
    line-height:1.3;
}
.appt-svc {
    font-size:0.75rem;
    color:var(--gray,#6b7280);
    margin:0 0 0.12rem;
    font-weight:500;
}
.appt-time {
    font-size:0.73rem;
    color:var(--gray,#6b7280);
    margin:0;
}
.appt-chev {
    font-style:normal;
    font-size:0.85rem;
    color:var(--gray,#6b7280);
    transition:transform .15s;
    flex-shrink:0;
}
.appt-card-header.is-open .appt-chev { transform:rotate(180deg); }

.appt-card-detail {
    max-height:0;
    overflow:hidden;
    opacity:0;
    padding:0 1rem;
    border-top:1px solid transparent;
    transition:max-height 0.38s ease, opacity 0.25s ease, padding 0.28s ease, border-color 0.28s ease;
}
.appt-card-detail.is-open {
    max-height:2200px;
    opacity:1;
    padding:0.85rem 1rem 1rem;
    border-top-color:var(--border2,#e5e0d8);
}

/* ── Search bar ───────────────────────────────────────────────────────────── */
.appt-search-wrap {
    position:relative;
    margin-bottom:1.1rem;
    display:flex;
    align-items:center;
}
.appt-search-icon {
    position:absolute;
    left:0.85rem;
    font-size:0.9rem;
    pointer-events:none;
    opacity:0.55;
}
.appt-search-input {
    width:100%;
    padding:0.55rem 2.5rem 0.55rem 2.4rem;
    border:1.5px solid var(--border2,#e5e0d8);
    border-radius:10px;
    background:var(--bg3,#f7f5f2);
    color:var(--brown,#3B2A1A);
    font-size:0.9rem;
    outline:none;
    box-sizing:border-box;
    transition:border-color .15s, box-shadow .15s;
}
.appt-search-input:focus {
    border-color:var(--rust,#A94F1D);
    box-shadow:0 0 0 3px rgba(169,79,29,0.12);
    background:#fff;
}
.appt-search-clear {
    position:absolute;
    right:0.75rem;
    background:none;
    border:none;
    color:var(--gray,#6b7280);
    cursor:pointer;
    font-size:0.85rem;
    padding:0.2rem 0.3rem;
    border-radius:4px;
    line-height:1;
}
.appt-search-clear:hover { color:var(--rust,#A94F1D); }

</style>

<script>
let _approveApptId = 0;
let _discountType  = 'none';
let _paymentMethod = 'cash';
const _isCashier   = <?php echo is_cashier() ? 'true' : 'false'; ?>;
let _apptOrderAmounts = {};
<?php
$oa_map = [];
foreach ($appointments as $appt_row) {
    if (!empty($appt_row['order_item_id'])) {
        $oa_stmt = $conn->prepare("SELECT o.total_amount FROM orders o JOIN order_items oi ON oi.order_id=o.id WHERE oi.id=?");
        $oa_stmt->bind_param("i", $appt_row['order_item_id']); $oa_stmt->execute();
        $oa_r = $oa_stmt->get_result()->fetch_assoc(); $oa_stmt->close();
        if ($oa_r) $oa_map[$appt_row['id']] = floatval($oa_r['total_amount']);
    }
}
echo '_apptOrderAmounts = ' . json_encode($oa_map) . ';';
?>

function openDiscountModal(apptId, customerName, isOnlinePaid, onlineMethod) {
    _approveApptId = apptId;
    _discountType  = 'none';
    _paymentMethod = 'cash';
    document.getElementById('approve-appt-id').value = apptId;
    document.getElementById('discModalCustomer').textContent = 'Customer: ' + customerName;
    document.getElementById('dmod-preview').style.display = 'none';
    document.getElementById('dmod-voucher-area').style.display = 'none';
    document.getElementById('dmod-voucher-value').value = '';
    selectDiscModal('none');
    selectPayModal('cash');

    var discSec     = document.getElementById('modal-discount-section');
    var onlineSec   = document.getElementById('modal-online-paid-info');
    var methLabel   = document.getElementById('modal-online-method-label');
    var checkinNote = document.getElementById('modal-checkin-note');
    if (isOnlinePaid) {
        if (discSec)     discSec.style.display     = 'none';
        if (onlineSec)   onlineSec.style.display    = 'block';
        if (checkinNote) checkinNote.style.display  = 'none';
        if (methLabel) {
            var _ml = {cash:'Cash',qrph:'QR Ph',gcash:'GCash',maya:'Maya',bpi_debit:'BPI Debit',bpi_credit:'BPI Credit'};
            methLabel.textContent = _ml[onlineMethod] || onlineMethod;
        }
    } else {
        if (discSec)     discSec.style.display     = 'block';
        if (onlineSec)   onlineSec.style.display    = 'none';
        if (checkinNote) checkinNote.style.display  = 'block';
    }

    document.getElementById('discountModal').style.display = 'flex';
}
function closeDiscountModal() {
    document.getElementById('discountModal').style.display = 'none';
}

function selectPayModal(method) {
    _paymentMethod = method;
    ['cash','qrph','gcash','maya','bpi_debit','bpi_credit'].forEach(m => {
        const btn = document.getElementById('dmod-pay-' + m);
        if (!btn) return;
        btn.style.borderColor = m === method ? '#C96A2C' : '#e5e7eb';
        btn.style.background  = m === method ? '#fff8f2' : '';
    });
}

function selectDiscModal(type) {
    _discountType = type;
    ['none','voucher','gift_card','senior','pwd','employee'].forEach(t => {
        const btn = document.getElementById('dmod-btn-' + t);
        if (!btn) return;
        btn.style.borderColor = t === type ? '#C96A2C' : '#e5e7eb';
        btn.style.background  = t === type ? '#fff8f2' : '';
    });
    const isVoucherLike = (type === 'voucher' || type === 'gift_card');
    document.getElementById('dmod-voucher-area').style.display = isVoucherLike ? 'block' : 'none';
    if (isVoucherLike) {
        const label = type === 'gift_card' ? 'Gift Card Details' : 'Voucher Details';
        document.getElementById('dmod-voucher-label').textContent = label;
        const hint = type === 'gift_card'
            ? 'Enter the gift card value to deduct from total.'
            : 'Enter voucher discount amount or percentage.';
        document.getElementById('dmod-voucher-hint').textContent = hint;
    }
    updateDiscModalPreview();
}

function updateDiscModalPreview() {
    const preview = document.getElementById('dmod-preview');
    const orig    = _apptOrderAmounts[_approveApptId] || 0;
    if (!orig || _discountType === 'none') { preview.style.display = 'none'; return; }
    let discAmt = 0, label = '';
    if (_discountType === 'senior') {
        discAmt = orig * 0.20; label = 'Senior Citizen Discount (20%)';
    } else if (_discountType === 'pwd') {
        discAmt = orig * 0.20; label = 'PWD Discount (20%)';
    } else if (_discountType === 'employee') {
        discAmt = orig * <?php echo STAFF_DISCOUNT_PCT; ?> / 100; label = 'Employee Discount (<?php echo STAFF_DISCOUNT_PCT; ?>%)';
    } else if (_discountType === 'voucher' || _discountType === 'gift_card') {
        const vType = document.getElementById('dmod-voucher-type').value;
        const vVal  = parseFloat(document.getElementById('dmod-voucher-value').value || 0);
        discAmt = vType === 'percent' ? orig * (vVal / 100) : Math.min(vVal, orig);
        const icon = _discountType === 'gift_card' ? 'Gift Card' : 'Voucher';
        label = vType === 'percent' ? `${icon} (${vVal}% off)` : `${icon} (₱${vVal} off)`;
    }
    const final = Math.max(0, orig - discAmt);
    if (discAmt > 0) {
        preview.style.display = 'block';
        preview.innerHTML = `${label}<br>Original: ₱${orig.toLocaleString('en-PH',{minimumFractionDigits:2})} → <strong>Discount: −₱${discAmt.toLocaleString('en-PH',{minimumFractionDigits:2})}</strong> → <strong>Final: ₱${final.toLocaleString('en-PH',{minimumFractionDigits:2})}</strong>`;
    } else {
        preview.style.display = 'none';
    }
}

function proceedToPIN() {
    const vType = document.getElementById('dmod-voucher-type')?.value || 'cash';
    const vVal  = document.getElementById('dmod-voucher-value')?.value || '0';
    document.getElementById('approve-discount-type').value  = _discountType;
    document.getElementById('approve-voucher-type').value   = vType;
    document.getElementById('approve-discount-value').value =
        (_discountType === 'voucher' || _discountType === 'gift_card') ? vVal : '0';
    document.getElementById('approve-payment-method').value = _paymentMethod;
    closeDiscountModal();

    const orig    = _apptOrderAmounts[_approveApptId] || 0;
    const _payLabels = {cash:'Cash', gcash:'GCash', maya:'Maya', bpi_debit:'BPI Debit', bpi_credit:'BPI Credit'};
    const payLabel = _payLabels[_paymentMethod] || 'Cash';
    let desc = `Approving · ${payLabel}`;
    if (_discountType !== 'none') {
        const vv = parseFloat(vVal || 0);
        const vt = vType;
        let discAmt = 0;
        if (_discountType === 'senior' || _discountType === 'pwd') discAmt = orig * 0.20;
        else if (_discountType === 'employee') discAmt = orig * <?php echo STAFF_DISCOUNT_PCT; ?> / 100;
        else if (_discountType === 'voucher' || _discountType === 'gift_card')
            discAmt = vt === 'percent' ? orig * (vv / 100) : Math.min(vv, orig);
        const final = Math.max(0, orig - discAmt);
        const icon = _discountType === 'gift_card' ? 'Gift Card' : _discountType === 'voucher' ? 'Voucher' : _discountType;
        desc = `Approving · ${payLabel} · ${icon} discount — Final: ₱${final.toLocaleString('en-PH',{minimumFractionDigits:2})}`;
    }
    document.getElementById('pinModalDesc').textContent = desc;

    if (_isCashier && document.getElementById('pinInput')) {
        document.getElementById('pinInput').value = '';
        document.getElementById('pinError').textContent = '';
    }
    document.getElementById('pinModal').style.display = 'flex';
    if (_isCashier) setTimeout(() => document.getElementById('pinInput')?.focus(), 120);
}

function closePinModal() {
    document.getElementById('pinModal').style.display = 'none';
}

// ── THE FIX: fetch() now posts to THIS page (window.location.pathname)
// instead of the hardcoded 'appointments.php' which pointed to the wrong file.
async function submitApproval() {
    const btn   = document.getElementById('pinConfirmBtn');
    const errEl = document.getElementById('pinError');
    if (errEl) errEl.textContent = '';

    const pin = _isCashier ? (document.getElementById('pinInput')?.value.trim() || '') : '';
    if (_isCashier && !/^\d{4}$/.test(pin)) {
        if (errEl) errEl.textContent = 'Please enter your 4-digit PIN.';
        document.getElementById('pinInput')?.focus(); return;
    }

    btn.disabled = true; btn.textContent = 'Verifying…';
    try {
        const fd = new FormData();
        fd.append('verify_pin_only', '1');
        fd.append('pin', pin);
        // POST to THIS file — window.location.pathname resolves correctly
        // regardless of what this admin page is named
        const res  = await fetch(window.location.pathname, { method: 'POST', body: fd });
        const data = await res.json();
        if (!data.ok) {
            if (errEl) errEl.textContent = data.error || 'Incorrect PIN.';
            if (document.getElementById('pinInput')) document.getElementById('pinInput').value = '';
            document.getElementById('pinInput')?.focus();
            btn.disabled = false; btn.textContent = 'Approve'; return;
        }
        closePinModal();
        // Pass PIN to hidden form field for server-side re-verification (cashier only)
        const approvePin = document.getElementById('approve-pin-input');
        if (approvePin) approvePin.value = pin;
        document.getElementById('appt-approve-form').submit();
    } catch(e) {
        if (errEl) errEl.textContent = 'Network error. Try again.';
        btn.disabled = false; btn.textContent = 'Assign Therapist';
    }
}

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        closeDiscountModal(); closePinModal();
        closeCheckinModal(); closeCompleteModal();
        closeEditModal(); closeAddServiceModal();
    }
    if (e.key === 'Enter' && document.getElementById('pinModal').style.display === 'flex') submitApproval();
});

// ── CHECK-IN MODAL JS ─────────────────────────────────────────────────────────
var _ciApptId = 0;
var _ciVoucherType = 'percent';

function openCheckinModal(apptId, customerName, billLines, billTitle, advanceAmount) {
    _ciApptId = apptId;
    document.getElementById('ciCustomerName').textContent = customerName || '';
    document.getElementById('ci-appt-id').value  = apptId;
    document.getElementById('ci-pay-choice').value = '';

    var titleEl = document.getElementById('checkin-bill-title');
    if (titleEl) titleEl.textContent = billTitle || 'Buong Bill';

    window._ciAdvance = parseFloat(advanceAmount) || 0;
    var advLineEl = document.getElementById('checkin-advance-line');
    var totalLabelEl = document.getElementById('checkin-total-label');
    if (advLineEl) {
        advLineEl.style.display = window._ciAdvance > 0 ? 'flex' : 'none';
        var advAmtSpan = advLineEl.querySelector('.adv-amt');
        if (advAmtSpan) advAmtSpan.textContent = '−₱' + window._ciAdvance.toFixed(2);
    }
    if (totalLabelEl) totalLabelEl.style.display = window._ciAdvance > 0 ? 'inline' : 'none';

    if (billLines) {
        // Nested Session 2 view passes its bill line(s) directly — it has no
        // .appt-card[data-appt-id] wrapper of its own to look up (by design, so it
        // never renders/searches as a standalone top-level card).
        window._ciBillLines = billLines;
    } else {
        // Populate bill summary from data-bill-json on the Check-In button
        var card = document.querySelector('.appt-card[data-appt-id="' + apptId + '"]');
        var checkinBtn = card ? card.querySelector('[data-checkin-btn]') : null;
        window._ciBillLines = [];
        try { window._ciBillLines = JSON.parse((checkinBtn && checkinBtn.dataset.billJson) || '[]'); } catch(e) {}
    }
    var linesEl = document.getElementById('checkin-bill-lines');
    if (linesEl) {
        linesEl.innerHTML = window._ciBillLines.map(function(line) {
            return '<div style="display:flex;justify-content:space-between;font-size:0.82rem;padding:0.2rem 0;"><span>' + line.name + '</span><span>₱' + line.price.toFixed(2) + '</span></div>';
        }).join('');
    }
    document.getElementById('ci-pay-method').value = '';
    // Reset toggles
    var nowBtn   = document.getElementById('ci-pay-now-btn');
    var laterBtn = document.getElementById('ci-pay-later-btn');
    if (nowBtn)   { nowBtn.style.borderColor = 'var(--border2)'; nowBtn.style.background = '#fff'; nowBtn.style.color = ''; }
    if (laterBtn) { laterBtn.style.borderColor = 'var(--border2)'; laterBtn.style.background = '#fff'; laterBtn.style.color = ''; }
    document.getElementById('ci-pay-method-wrap').style.display  = 'none';
    document.getElementById('ci-pay-later-notice').style.display = 'none';
    var mSel = document.getElementById('ci-pay-method-select');
    if (mSel) mSel.value = 'cash';
    var discSel = document.getElementById('ci-discount-type');
    if (discSel) { discSel.value = 'none'; ciToggleVoucherInput(); }
    _ciVoucherType = 'percent';
    ciSetVoucherType('percent');
    ciRecomputeTotal();
    var vchrVal = document.getElementById('ci-voucher-value');
    if (vchrVal) vchrVal.value = '';
    var pinInput = document.getElementById('ci-pin-input');
    if (pinInput) pinInput.value = '';
    // Already settled (e.g. "Pay for group"): check in without asking again.
    var _ciCard = document.querySelector('.appt-card[data-appt-id="' + apptId + '"]');
    var _ciBtn  = _ciCard ? _ciCard.querySelector('[data-checkin-btn]') : null;
    var _ciPaid = !!(_ciBtn && _ciBtn.dataset.paid === '1');
    document.getElementById('ci-paid-notice').style.display = _ciPaid ? 'block' : 'none';
    document.getElementById('ci-pay-timing').style.display  = _ciPaid ? 'none' : '';
    if (_ciPaid) document.getElementById('ci-pay-choice').value = 'later';
    document.getElementById('checkinModal').style.display = 'flex';
}

function closeCheckinModal() {
    document.getElementById('checkinModal').style.display = 'none';
    _ciApptId = 0;
}

function setCheckinPayMode(mode) {
    document.getElementById('ci-pay-choice').value = mode;
    document.getElementById('ci-pay-method-wrap').style.display  = mode === 'now'   ? 'block' : 'none';
    document.getElementById('ci-pay-later-notice').style.display = mode === 'later' ? 'block' : 'none';
    if (mode !== 'now') {
        // Reset discount when switching away from Pay Now
        var discSel = document.getElementById('ci-discount-type');
        if (discSel) { discSel.value = 'none'; ciToggleVoucherInput(); }
    }
    var nowBtn   = document.getElementById('ci-pay-now-btn');
    var laterBtn = document.getElementById('ci-pay-later-btn');
    if (nowBtn) {
        nowBtn.style.borderColor = mode === 'now' ? '#22c55e' : 'var(--border2)';
        nowBtn.style.background  = mode === 'now' ? '#f0fdf4' : '#fff';
        nowBtn.style.color       = mode === 'now' ? '#16a34a' : '';
    }
    if (laterBtn) {
        laterBtn.style.borderColor = mode === 'later' ? '#f59e0b' : 'var(--border2)';
        laterBtn.style.background  = mode === 'later' ? '#fef9f0' : '#fff';
        laterBtn.style.color       = mode === 'later' ? '#92400e' : '';
    }
}

function ciToggleVoucherInput() {
    var isVoucher = document.getElementById('ci-discount-type').value === 'voucher';
    document.getElementById('ci-voucher-wrap').style.display = isVoucher ? 'block' : 'none';
    ciRecomputeTotal();
}

function ciSetVoucherType(type) {
    _ciVoucherType = type;
    var pBtn = document.getElementById('ci-voucher-type-percent');
    var fBtn = document.getElementById('ci-voucher-type-fixed');
    if (pBtn) { pBtn.style.background = type === 'percent' ? 'var(--gold)' : 'transparent'; pBtn.style.color = type === 'percent' ? '#fff' : 'var(--brown)'; }
    if (fBtn) { fBtn.style.background = type === 'fixed'   ? 'var(--gold)' : 'transparent'; fBtn.style.color = type === 'fixed'   ? '#fff' : 'var(--brown)'; }
    var vIn = document.getElementById('ci-voucher-value');
    if (vIn) vIn.placeholder = type === 'percent' ? 'e.g. 20 (para sa 20%)' : 'e.g. 500 (para sa ₱500)';
    ciRecomputeTotal();
}

function ciRecomputeTotal() {
    var billLines = window._ciBillLines || [];
    var subtotal  = billLines.reduce(function(sum, l) { return sum + l.price; }, 0);
    var discType  = (document.getElementById('ci-discount-type') || {}).value || 'none';
    var discAmt   = 0;
    if (discType === 'pwd' || discType === 'senior') {
        discAmt = subtotal * 0.20;
    } else if (discType === 'employee') {
        discAmt = subtotal * <?php echo STAFF_DISCOUNT_PCT; ?> / 100;
    } else if (discType === 'voucher') {
        var vVal = parseFloat((document.getElementById('ci-voucher-value') || {}).value) || 0;
        if (_ciVoucherType === 'percent') {
            discAmt = subtotal * (Math.min(vVal, 100) / 100);
        } else {
            discAmt = Math.min(vVal, subtotal);
        }
    }
    var advance = window._ciAdvance || 0;
    var total = Math.max(0, subtotal - discAmt - advance);
    var totalEl = document.getElementById('checkin-bill-total');
    if (totalEl) totalEl.textContent = '₱' + total.toFixed(2);
    var discLineEl = document.getElementById('checkin-discount-line');
    if (discLineEl) {
        if (discAmt > 0) {
            discLineEl.style.display = 'flex';
            var amtSpan = discLineEl.querySelector('.disc-amt');
            if (amtSpan) amtSpan.textContent = '−₱' + discAmt.toFixed(2);
        } else {
            discLineEl.style.display = 'none';
        }
    }
}

function submitCheckin() {
    var choiceVal = document.getElementById('ci-pay-choice').value;
    if (!choiceVal) { uiAlert('Please choose Pay Now or Pay Later.'); return; }
    var mSel = document.getElementById('ci-pay-method-select');
    if (mSel) document.getElementById('ci-pay-method').value = mSel.value;
    // Stamp discount fields
    var discType  = document.getElementById('ci-discount-type');
    var vchrValue = document.getElementById('ci-voucher-value');
    document.getElementById('ci-disc-type').value  = discType  ? discType.value  : 'none';
    document.getElementById('ci-vchr-type').value  = _ciVoucherType;
    document.getElementById('ci-vchr-value').value = vchrValue ? (vchrValue.value || '0') : '0';
    var ciPinVisible = document.getElementById('ci-pin-input');
    var ciPinHidden  = document.getElementById('ci-pin-hidden');
    if (ciPinVisible && ciPinHidden) ciPinHidden.value = ciPinVisible.value;
    document.getElementById('checkinForm').submit();
}

// ── AUTO-SAVE THERAPIST ASSIGNMENT ───────────────────────────────────────────
// overrideApptId: used by the nested Session 2 view, which has no .appt-card
// wrapper of its own (by design — it must never become a standalone, globally
// scannable card). When provided, it is used directly instead of DOM traversal.
function autoSaveSlot(selectEl, overrideApptId) {
    if (!selectEl.value) return;
    var card = selectEl.closest('.appt-card, .nested-session-block');
    var apptId = overrideApptId || (card ? card.dataset.apptId : null);
    if (!apptId) return;
    var personSlot = selectEl.dataset.personSlot;
    selectEl.disabled = true;

    var fd = new FormData();
    fd.append('action',       'assign_person_slot');
    fd.append('appt_id',      apptId);
    fd.append('person_slot',  personSlot);
    fd.append('therapist_id', selectEl.value);
    fd.append('csrf_token',   pmGetCsrf());

    fetch(window.location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            selectEl.disabled = false;
            if (data.success) {
                var row = selectEl.closest('.therapist-slot-row');
                var ind = row ? row.querySelector('.slot-saved-indicator') : null;
                if (ind) { ind.textContent = '✓ Saved'; setTimeout(function() { ind.textContent = ''; }, 1200); }
                if (card) { updateFilledCounter(card); refreshCheckinButton(card); refreshApproveButton(card); }
            } else {
                alert(data.message || 'Failed to save.');
            }
        })
        .catch(function() { selectEl.disabled = false; alert('Network error — please try again.'); });
}

function autoSaveExtraSlot(selectEl) {
    if (!selectEl.value) return;
    var aesId  = selectEl.dataset.aesId;
    var apptId = selectEl.dataset.apptId;
    selectEl.disabled = true;

    var fd = new FormData();
    fd.append('action',       'assign_extra_therapist');
    fd.append('appt_id',      apptId);
    fd.append('aes_id',       aesId);
    fd.append('therapist_id', selectEl.value);
    fd.append('ajax',         '1');
    fd.append('csrf_token',   pmGetCsrf());

    fetch(window.location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            selectEl.disabled = false;
            if (data.success) {
                var ind = selectEl.parentElement ? selectEl.parentElement.querySelector('.slot-saved-indicator') : null;
                if (ind) { ind.textContent = '✓ Saved'; setTimeout(function() { ind.textContent = ''; }, 1200); }
                var card = selectEl.closest('.appt-card');
                if (card) { updateFilledCounter(card); refreshCheckinButton(card); refreshApproveButton(card); }
            } else {
                alert(data.message || 'Failed to save.');
            }
        })
        .catch(function() { selectEl.disabled = false; alert('Network error — please try again.'); });
}

// Marks one pending session of a multi-session extra (e.g. session 2 of a
// 2-session package added as an extra) as actually rendered. Works from any
// status this card is in, including a completed appointment someone has come
// back to on a later visit — see render_card's Extra Services block.
function completeExtraSession(apptId, extraId, btnEl) {
    uiConfirm('Mark this session as completed?').then(function(ok) {
        if (!ok) return;
        btnEl.disabled = true;
        var fd = new FormData();
        fd.append('action',     'complete_extra_session');
        fd.append('appt_id',    apptId);
        fd.append('extra_id',   extraId);
        fd.append('ajax',       '1');
        fd.append('csrf_token', pmGetCsrf());
        fetch(window.location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.success) {
                    window.location.reload();
                } else {
                    btnEl.disabled = false;
                    alert(data.message || 'Failed to update.');
                }
            })
            .catch(function() { btnEl.disabled = false; alert('Network error — please try again.'); });
    });
}

function showInlineSaved(el) {
    if (!el) return;
    var badge = document.createElement('span');
    badge.textContent = ' ✓ Saved';
    badge.style.cssText = 'color:#2d8a4e;font-size:0.72rem;font-weight:600;margin-left:6px;';
    el.insertAdjacentElement('afterend', badge);
    setTimeout(function() { badge.remove(); }, 1800);
}

// A 2-session card nests Session 2's own therapist-assignment controls (its own
// [data-filled-counter]/[data-person-slot]/[data-approve-btn]) inside a child
// .nested-session-block, which lives INSIDE the outer .appt-card. Plain
// querySelector(All) does not stop at that boundary, so Session 1's counters/
// buttons would otherwise silently pick up Session 2's elements (and vice
// versa is moot since nothing nests further inside .nested-session-block).
// These helpers scope matches to elements whose NEAREST .appt-card or
// .nested-session-block ancestor is exactly the cardEl being evaluated.
function apptOwnScope(el) { return el.closest('.appt-card, .nested-session-block'); }
function apptOwnQueryAll(cardEl, selector) {
    return Array.from(cardEl.querySelectorAll(selector)).filter(function(el) {
        return apptOwnScope(el) === cardEl;
    });
}
function apptOwnQuery(cardEl, selector) {
    var all = cardEl.querySelectorAll(selector);
    for (var i = 0; i < all.length; i++) {
        if (apptOwnScope(all[i]) === cardEl) return all[i];
    }
    return null;
}

function updateFilledCounter(cardEl) {
    var counterEl = apptOwnQuery(cardEl, '[data-filled-counter]');
    if (!counterEl) return;
    var primarySels = apptOwnQueryAll(cardEl, 'select[data-person-slot]');
    var total  = primarySels.length;
    var filled = primarySels.filter(function(s) { return s.value !== ''; }).length;
    counterEl.textContent = '— ' + filled + '/' + total + ' filled';
    counterEl.style.color = filled >= total ? 'var(--green)' : 'var(--gold)';
}

// ── LIVE CHECK-IN BUTTON VALIDATION ──────────────────────────────────────────
function refreshCheckinButton(cardEl) {
    var primarySels = apptOwnQueryAll(cardEl, 'select[data-person-slot]');
    var extraSels   = apptOwnQueryAll(cardEl, 'select[data-extra-therapist-select]');

    var primaryOk = primarySels.length > 0 && primarySels.every(
        function(s) { return !!s.value && s.value !== '__any__'; }
    );
    var extraOk = extraSels.every(
        function(s) { return !!s.value && s.value !== '__any__'; }
    );
    var allOk   = primaryOk && extraOk;

    var checkinBtn = apptOwnQuery(cardEl, '[data-checkin-btn]');
    if (checkinBtn) {
        checkinBtn.disabled      = !allOk;
        checkinBtn.title         = allOk ? '' : 'Assign a specific therapist to every service first';
        checkinBtn.style.opacity = allOk ? '1' : '0.5';
        checkinBtn.style.cursor  = allOk ? 'pointer' : 'not-allowed';
    }
}
document.querySelectorAll('.appt-card').forEach(refreshCheckinButton);

// ── APPROVE / ASSIGN BUTTON (pending cards only) ──────────────────────────────
function refreshApproveButton(cardEl) {
    var approveBtn = apptOwnQuery(cardEl, '[data-approve-btn]');
    if (!approveBtn) return; // not a pending card
    var primarySels = apptOwnQueryAll(cardEl, 'select[data-person-slot]');
    var extraSels   = apptOwnQueryAll(cardEl, 'select[data-extra-therapist-select]');
    var allSels     = primarySels.concat(extraSels);
    var allFilled   = allSels.length > 0 && allSels.every(function(s) { return !!s.value; });
    approveBtn.disabled      = !allFilled;
    approveBtn.style.opacity = allFilled ? '1' : '0.5';
    approveBtn.style.cursor  = allFilled ? 'pointer' : 'not-allowed';
    approveBtn.title         = allFilled ? '' : 'Select a therapist (or Any Available) for every slot first';
}
document.querySelectorAll('.appt-card').forEach(refreshApproveButton);
document.querySelectorAll('.nested-session-block').forEach(refreshApproveButton);

function submitApprove(apptId) {
    // Slotting and Rotation — a walk-in-sourced pending appointment with no
    // resource yet shows a required picker (prefix "res<id>"); block submit
    // until one is chosen. Online-sourced / already-assigned appointments have
    // no picker on the page, so rpGetSelected returns null and this is a no-op.
    var rpPrefix = 'res' + apptId;
    var hasPicker = document.getElementById('rp-input-' + rpPrefix) !== null;
    var resourceId = null;
    if (hasPicker) {
        if (!rpValidateRequired(rpPrefix)) return;
        resourceId = rpGetSelected(rpPrefix);
    }

    var fd = new FormData();
    fd.append('action',     'approve_pending');
    fd.append('appt_id',   apptId);
    if (resourceId) fd.append('resource_id', resourceId);
    fd.append('csrf_token', pmGetCsrf());
    fetch(window.location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.success) {
                if (data.warning) alert(data.warning);
                window.location.reload();
            } else {
                alert(data.message || 'Hindi na-approve.');
            }
        })
        .catch(function() { alert('Network error — please try again.'); });
}

// ── FULL EDIT APPOINTMENT ─────────────────────────────────────────────────────
function openEditModal(apptId, serviceId, currentDate, serviceType, peopleCount, notes, currentTherapistNames, apptStatus) {
    document.getElementById('edit_appt_id').value           = apptId;
    document.getElementById('edit_new_service_id').value    = serviceId;
    document.getElementById('edit_date_picker').value       = currentDate ? currentDate.substring(0,10) : '';
    document.getElementById('edit_service_type').value      = serviceType || 'regular';
    document.getElementById('edit_people_count').value      = peopleCount || 1;
    document.getElementById('edit_notes').value             = notes || '';
    document.getElementById('edit_booking_date').value      = currentDate || '';

    const thWrap = document.getElementById('edit_current_therapists_wrap');
    const thDisp = document.getElementById('edit_current_therapists_display');
    if (currentTherapistNames) {
        thDisp.textContent  = currentTherapistNames;
        thWrap.style.display = 'block';
    } else {
        thWrap.style.display = 'none';
    }
    document.getElementById('edit_reassign_therapist').value = '0';

    // Populate extra services list
    document.getElementById('edit-add-extra-wrap').style.display = 'none';
    // Assigned appointments now have the full Add Service form directly on the
    // card (same as approved), so hide this limited duplicate (no therapist
    // picker) here to avoid two different "add service" paths on one card.
    // Pending appointments have no card-level Add Service yet, so keep it there.
    const addExtraBtn = document.getElementById('edit-add-extra-btn');
    if (addExtraBtn) addExtraBtn.style.display = (apptStatus === 'assigned') ? 'none' : 'block';
    const listEl = document.getElementById('edit-extra-services-list');
    const extras = (window._apptExtras || {})[apptId] || [];
    if (extras.length === 0) {
        listEl.innerHTML = '<div style="font-size:0.78rem;color:var(--gray);">Walang extra service.</div>';
    } else {
        listEl.innerHTML = extras.map(function(e) {
            return '<div class="edit-extra-row" data-extra-id="' + e.id + '" style="display:flex;justify-content:space-between;align-items:center;padding:0.4rem 0;border-bottom:1px solid var(--border2);">' +
                '<span style="font-size:0.82rem;">' + e.name + ' — ₱' + e.price.toFixed(2) + '</span>' +
                '<button type="button" onclick="removeEditExtraService(this,' + e.id + ',' + apptId + ')" style="background:rgba(220,53,69,0.1);color:#dc3545;border:1px solid rgba(220,53,69,0.3);border-radius:6px;padding:0.2rem 0.5rem;font-size:0.75rem;cursor:pointer;">✕ Tanggalin</button>' +
                '</div>';
        }).join('');
    }
    // Store current apptId for submitAddExtraInEdit
    document.getElementById('editModal').dataset.apptId = apptId;

    document.getElementById('editModal').style.display = 'flex';
    if (currentDate) loadEditSlots(currentDate.substring(0,10), serviceId, parseInt(peopleCount)||1);
}
function closeEditModal() {
    document.getElementById('editModal').style.display = 'none';
}

// ── Assign Resource (Room / Chair / Head Spa) modal ───────────────────────────
var _resAssignApptId = 0;
function openResourceAssignModal(apptId, dateTime, durationMinutes, suggestedType, currentLabel) {
    _resAssignApptId = apptId;
    document.getElementById('resAssignCurrent').textContent = currentLabel
        ? ('Currently: ' + currentLabel)
        : 'No resource assigned yet.';
    document.getElementById('resAssignError').style.display = 'none';
    rpInit('resAssign', suggestedType, apptId);
    rpSetWindow('resAssign', dateTime, durationMinutes);
    document.getElementById('resAssignModal').style.display = 'flex';
}
function closeResAssignModal() {
    document.getElementById('resAssignModal').style.display = 'none';
}
function submitResourceAssign() {
    var resourceId = rpGetSelected('resAssign') || 0;
    var fd = new FormData();
    fd.append('action',      'set_resource');
    fd.append('appt_id',     _resAssignApptId);
    fd.append('resource_id', resourceId);
    fd.append('csrf_token',  document.querySelector('input[name="csrf_token"]').value);
    fetch(window.location.pathname + window.location.search, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                location.reload();
            } else {
                var errEl = document.getElementById('resAssignError');
                errEl.textContent = '' + (data.message || 'Could not save resource assignment.');
                errEl.style.display = 'block';
            }
        })
        .catch(() => {
            var errEl = document.getElementById('resAssignError');
            errEl.textContent = 'Could not save resource assignment. Please try again.';
            errEl.style.display = 'block';
        });
}

function removeEditExtraService(btnEl, extraId, apptId) {
    if (!confirm('Sigurado ka bang tatanggalin ito?')) return;
    var fd = new FormData();
    fd.append('action',     'remove_extra_service');
    fd.append('extra_id',   extraId);
    fd.append('appt_id',    apptId);
    fd.append('csrf_token', pmGetCsrf());
    fetch(window.location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.success) {
                var row = btnEl.closest('.edit-extra-row');
                if (row) row.remove();
                // Sync _apptExtras cache
                if (window._apptExtras && window._apptExtras[apptId]) {
                    window._apptExtras[apptId] = window._apptExtras[apptId].filter(function(e) { return e.id !== extraId; });
                }
                var listEl = document.getElementById('edit-extra-services-list');
                if (listEl && !listEl.querySelector('.edit-extra-row')) {
                    listEl.innerHTML = '<div style="font-size:0.78rem;color:var(--gray);">Walang extra service.</div>';
                }
            } else {
                alert(data.message || 'Hindi natanggal.');
            }
        })
        .catch(function() { alert('Network error.'); });
}

function openAddExtraServiceInEdit() {
    var wrap = document.getElementById('edit-add-extra-wrap');
    if (wrap) {
        wrap.style.display = wrap.style.display === 'none' ? 'block' : 'none';
        var svcSel = document.getElementById('edit-add-extra-svc-id');
        var priceIn = document.getElementById('edit-add-extra-price');
        if (svcSel) svcSel.value = '';
        if (priceIn) priceIn.value = '';
    }
}

function submitAddExtraInEdit() {
    var apptId  = document.getElementById('editModal').dataset.apptId;
    var svcSel  = document.getElementById('edit-add-extra-svc-id');
    var priceIn = document.getElementById('edit-add-extra-price');
    var svcId   = svcSel ? svcSel.value : '';
    var price   = priceIn ? priceIn.value : '';
    if (!svcId) { alert('Pumili ng serbisyo.'); return; }
    if (price === '' || isNaN(parseFloat(price)) || parseFloat(price) < 0) { alert('Maglagay ng tamang presyo.'); return; }
    var fd = new FormData();
    fd.append('action',                'add_extra_service');
    fd.append('appt_id',               apptId);
    fd.append('extra_svc_id',          svcId);
    fd.append('extra_therapist',       '0');
    fd.append('extra_price',           price);
    fd.append('person_label',          'Person 1');
    fd.append('extra_payment_method',  'cash');
    fd.append('extra_notes',           '');
    fd.append('ajax',                  '1');
    fd.append('csrf_token',            pmGetCsrf());
    fetch(window.location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.success) {
                // Update _apptExtras cache and refresh list
                window._apptExtras = window._apptExtras || {};
                window._apptExtras[apptId] = window._apptExtras[apptId] || [];
                var newEntry = { id: data.extra_id, name: data.name, price: data.price };
                window._apptExtras[apptId].push(newEntry);
                // Add row to list
                var listEl = document.getElementById('edit-extra-services-list');
                var placeholder = listEl ? listEl.querySelector('div[style*="color:var(--gray)"]') : null;
                if (placeholder) placeholder.remove();
                if (listEl) {
                    var row = document.createElement('div');
                    row.className = 'edit-extra-row';
                    row.dataset.extraId = data.extra_id;
                    row.style.cssText = 'display:flex;justify-content:space-between;align-items:center;padding:0.4rem 0;border-bottom:1px solid var(--border2);';
                    row.innerHTML = '<span style="font-size:0.82rem;">' + data.name + ' — ₱' + parseFloat(data.price).toFixed(2) + '</span>' +
                        '<button type="button" onclick="removeEditExtraService(this,' + data.extra_id + ',' + apptId + ')" style="background:rgba(220,53,69,0.1);color:#dc3545;border:1px solid rgba(220,53,69,0.3);border-radius:6px;padding:0.2rem 0.5rem;font-size:0.75rem;cursor:pointer;">✕ Tanggalin</button>';
                    listEl.appendChild(row);
                }
                document.getElementById('edit-add-extra-wrap').style.display = 'none';
            } else {
                alert(data.message || 'Hindi naidagdag.');
            }
        })
        .catch(function() { alert('Network error.'); });
}
function loadEditSlots(date, serviceId, people) {
    if (!date || !serviceId) return;
    const apptId   = document.getElementById('edit_appt_id').value;
    const rateType = document.getElementById('edit_service_type').value;
    const grid     = document.getElementById('edit-slot-grid');
    const loading  = document.getElementById('edit-slot-loading');
    grid.innerHTML = ''; loading.style.display = 'block';
    fetch(`slots.php?service_id=${serviceId}&date=${date}&people=${people}&rate_type=${rateType}`)
        .then(r => r.json())
        .then(data => {
            loading.style.display = 'none';
            if (!data.slots) return;
            data.slots.forEach(slot => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.textContent = slot.time_label;
                const isCurrentTime = document.getElementById('edit_booking_date').value?.includes(slot.datetime.substring(11,16));
                if (slot.status === 'unavailable' || slot.is_past) {
                    btn.disabled = true;
                    btn.style.cssText = 'padding:0.5rem;border-radius:8px;font-size:0.78rem;font-weight:600;border:1.5px solid #e5e7eb;background:#f9fafb;color:#9ca3af;cursor:not-allowed;opacity:0.6;';
                } else {
                    btn.style.cssText = 'padding:0.5rem;border-radius:8px;font-size:0.78rem;font-weight:600;cursor:pointer;transition:all .15s;border:1.5px solid ' + (isCurrentTime ? '#C96A2C' : 'var(--border2)') + ';background:' + (isCurrentTime ? '#C96A2C' : 'var(--bg3)') + ';color:' + (isCurrentTime ? '#fff' : 'var(--brown)') + ';';
                    btn.onclick = () => {
                        grid.querySelectorAll('button:not([disabled])').forEach(b => { b.style.background='var(--bg3)'; b.style.borderColor='var(--border2)'; b.style.color='var(--brown)'; });
                        btn.style.background = '#C96A2C'; btn.style.borderColor = '#C96A2C'; btn.style.color = '#fff';
                        document.getElementById('edit_booking_date').value = slot.datetime;
                    };
                }
                grid.appendChild(btn);
            });
        });
}

// ── ADD SERVICE TO EXISTING ORDER ─────────────────────────────────────────────
function openAddServiceModal(orderId, customerName) {
    document.getElementById('add_svc_order_id').value = orderId;
    document.getElementById('addSvcCustomerName').textContent = customerName;
    document.getElementById('add_svc_booking_date').value = '';
    document.getElementById('add-svc-slot-grid').innerHTML = '';
    document.getElementById('addServiceModal').style.display = 'flex';
}
function closeAddServiceModal() {
    document.getElementById('addServiceModal').style.display = 'none';
}
function loadAddSvcSlots() {
    const svcId  = document.getElementById('add_svc_service_id').value;
    const date   = document.getElementById('add_svc_date_picker').value;
    const people = parseInt(document.getElementById('add_svc_people').value)||1;
    if (!svcId || !date) return;
    const grid = document.getElementById('add-svc-slot-grid');
    grid.innerHTML = '<div style="color:var(--gray);font-size:0.82rem;">Loading...</div>';
    fetch(`slots.php?service_id=${svcId}&date=${date}&people=${people}`)
        .then(r => r.json())
        .then(data => {
            grid.innerHTML = '';
            if (!data.slots?.length) { grid.innerHTML = '<div style="color:#888;font-size:0.82rem;">No slots available</div>'; return; }
            data.slots.forEach(slot => {
                const btn = document.createElement('button');
                btn.type = 'button'; btn.textContent = slot.time_label;
                if (slot.status === 'unavailable' || slot.is_past) {
                    btn.disabled = true;
                    btn.style.cssText = 'padding:0.5rem;border-radius:8px;font-size:0.78rem;border:1.5px solid #e5e7eb;background:#f9fafb;color:#9ca3af;cursor:not-allowed;opacity:0.6;';
                } else {
                    btn.style.cssText = 'padding:0.5rem;border-radius:8px;font-size:0.78rem;font-weight:600;cursor:pointer;border:1.5px solid var(--border2);background:var(--bg3);color:var(--brown);transition:all .15s;';
                    btn.onclick = () => {
                        grid.querySelectorAll('button:not([disabled])').forEach(b => { b.style.background='var(--bg3)'; b.style.borderColor='var(--border2)'; b.style.color='var(--brown)'; });
                        btn.style.background='#C96A2C'; btn.style.borderColor='#C96A2C'; btn.style.color='#fff';
                        document.getElementById('add_svc_booking_date').value = slot.datetime;
                    };
                }
                grid.appendChild(btn);
            });
        });
}
</script>

<!-- ── ASSIGN RESOURCE MODAL (Room / Chair / Head Spa) ────────────────────── -->
<div id="resAssignModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:1000;align-items:center;justify-content:center;padding:1rem;">
    <div style="background:var(--bg2);border-radius:16px;padding:1.5rem;max-width:480px;width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 8px 40px rgba(0,0,0,0.2);">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;">
            <span style="font-weight:800;font-size:1rem;color:var(--brown);">Assign Room / Chair / Head Spa</span>
            <button onclick="closeResAssignModal()" style="background:none;border:none;font-size:1.2rem;cursor:pointer;color:var(--gray);">✕</button>
        </div>
        <div id="resAssignCurrent" style="font-size:0.78rem;color:var(--gray);margin-bottom:0.85rem;"></div>
        <?php $rp_prefix = 'resAssign'; $rp_field_name = 'resAssignResourceId'; $rp_required = false; include __DIR__ . '/_resource_picker.php'; ?>
        <div id="resAssignError" style="display:none;font-size:0.78rem;color:var(--rust);margin-top:0.6rem;"></div>
        <div style="display:flex;gap:0.75rem;margin-top:1.25rem;">
            <button type="button" class="btn btn-primary" onclick="submitResourceAssign()" style="flex:1;">Save</button>
            <button type="button" class="btn btn-secondary" onclick="closeResAssignModal()">Cancel</button>
        </div>
    </div>
</div>

<!-- ── EDIT APPOINTMENT MODAL ─────────────────────────────────────────────── -->
<?php $all_therapists_modal = $conn->query("SELECT id, full_name FROM therapists ORDER BY full_name ASC")->fetch_all(MYSQLI_ASSOC); ?>
<div id="editModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:1000;align-items:center;justify-content:center;padding:1rem;">
    <div style="background:var(--bg2);border-radius:16px;padding:1.5rem;max-width:520px;width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 8px 40px rgba(0,0,0,0.2);">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1.25rem;">
            <span style="font-weight:800;font-size:1rem;color:var(--brown);">Edit Appointment</span>
            <button onclick="closeEditModal()" style="background:none;border:none;font-size:1.2rem;cursor:pointer;color:var(--gray);">✕</button>
        </div>
        <!-- ── Extra Services section (populated by openEditModal via window._apptExtras) ── -->
        <div style="margin-bottom:1rem;padding:0.7rem;background:var(--bg3);border-radius:10px;">
            <div style="font-size:0.78rem;font-weight:700;color:var(--brown);margin-bottom:0.5rem;">Extra Services</div>
            <div id="edit-extra-services-list"></div>
            <button type="button" id="edit-add-extra-btn" onclick="openAddExtraServiceInEdit()"
                    style="margin-top:0.5rem;width:100%;padding:0.5rem;background:transparent;border:1px dashed var(--gold);border-radius:8px;color:var(--gold);font-weight:600;font-size:0.8rem;cursor:pointer;">
                Magdagdag ng Serbisyo
            </button>
            <?php $_edit_svcs = $conn->query("SELECT id, name, price FROM services ORDER BY name ASC")->fetch_all(MYSQLI_ASSOC); ?>
            <!-- Inline add-extra form (hidden by default) -->
            <div id="edit-add-extra-wrap" style="display:none;margin-top:0.75rem;padding:0.75rem;background:var(--bg2);border-radius:8px;border:1px solid var(--border2);">
                <div style="font-size:0.75rem;font-weight:700;color:var(--brown);margin-bottom:0.5rem;">Pumili ng Serbisyo</div>
                <select id="edit-add-extra-svc-id"
                        onchange="var o=this.options[this.selectedIndex];var p=document.getElementById('edit-add-extra-price');if(p&&o.dataset.price)p.value=parseFloat(o.dataset.price).toFixed(2);"
                        style="width:100%;padding:0.4rem 0.65rem;border:1px solid var(--border2);border-radius:7px;background:var(--bg3);color:var(--brown);font-size:0.82rem;margin-bottom:0.5rem;">
                    <option value="">— Pumili —</option>
                    <?php foreach ($_edit_svcs as $_esv2): ?>
                    <option value="<?php echo intval($_esv2['id']); ?>" data-price="<?php echo floatval($_esv2['price']); ?>">
                        <?php echo htmlspecialchars($_esv2['name']); ?> — ₱<?php echo number_format((float)$_esv2['price'],2); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <input type="number" id="edit-add-extra-price" min="0" step="0.01" placeholder="Presyo (₱)"
                       style="width:100%;padding:0.4rem 0.65rem;border:1px solid var(--border2);border-radius:7px;background:var(--bg3);color:var(--brown);font-size:0.82rem;margin-bottom:0.5rem;box-sizing:border-box;">
                <div style="display:flex;gap:0.5rem;">
                    <button type="button" onclick="submitAddExtraInEdit()"
                            style="flex:1;padding:0.4rem;background:#C96A2C;color:#fff;border:none;border-radius:7px;font-size:0.8rem;font-weight:600;cursor:pointer;">
                        Idagdag
                    </button>
                    <button type="button" onclick="document.getElementById('edit-add-extra-wrap').style.display='none';"
                            style="padding:0.4rem 0.75rem;background:transparent;border:1px solid var(--border2);border-radius:7px;font-size:0.8rem;cursor:pointer;">
                        ✕
                    </button>
                </div>
            </div>
        </div>

        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action"          value="edit_appointment">
            <input type="hidden" name="appt_id"         id="edit_appt_id">
            <input type="hidden" name="booking_date"    id="edit_booking_date">
            <div style="margin-bottom:0.85rem;">
                <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Service</label>
                <select name="new_service_id" id="edit_new_service_id"
                        style="width:100%;padding:0.55rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;"
                        onchange="loadEditSlots(document.getElementById('edit_date_picker').value, this.value, parseInt(document.getElementById('edit_people_count').value)||1)">
                    <?php foreach ($_edit_svcs as $_esv): ?>
                    <option value="<?php echo intval($_esv['id']); ?>">
                        <?php echo htmlspecialchars($_esv['name']); ?> — ₱<?php echo number_format((float)$_esv['price'], 2); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.85rem;margin-bottom:0.85rem;">
                <div>
                    <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Service Type</label>
                    <select name="service_type" id="edit_service_type"
                            style="width:100%;padding:0.55rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;"
                            onchange="loadEditSlots(document.getElementById('edit_date_picker').value, document.getElementById('edit_new_service_id').value, parseInt(document.getElementById('edit_people_count').value)||1)">
                        <option value="regular">Regular (On-site)</option>
                        <option value="home">Home Service</option>
                        <option value="hotel">Hotel/Partner</option>
                    </select>
                </div>
                <div>
                    <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Number of People</label>
                    <input type="number" name="people_count" id="edit_people_count" min="1" max="10" value="1"
                           style="width:100%;padding:0.55rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;"
                           onchange="loadEditSlots(document.getElementById('edit_date_picker').value, document.getElementById('edit_new_service_id').value, parseInt(this.value)||1)">
                </div>
            </div>
            <!-- Current therapist(s) — shown when present -->
            <div id="edit_current_therapists_wrap" style="display:none;margin-bottom:0.85rem;">
                <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Current Therapist(s)</label>
                <div id="edit_current_therapists_display"
                     style="padding:0.5rem 0.75rem;background:var(--bg3);border:1px solid var(--border2);
                            border-radius:8px;font-size:0.85rem;color:var(--brown);"></div>
            </div>
            <!-- Reassign therapist -->
            <div style="margin-bottom:0.85rem;">
                <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Reassign Therapist <span style="font-weight:400;color:var(--gray);">(optional)</span></label>
                <select name="reassign_therapist_id" id="edit_reassign_therapist"
                        style="width:100%;padding:0.55rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;">
                    <option value="0">— Keep current assignment —</option>
                    <?php foreach ($all_therapists_modal as $tm): ?>
                    <option value="<?php echo intval($tm['id']); ?>">
                        <?php echo htmlspecialchars($tm['full_name']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <div style="font-size:0.72rem;color:var(--gray);margin-top:3px;">
                    Selecting a therapist clears the current assignment and sets status back to pending.
                </div>
            </div>
            <div style="margin-bottom:0.85rem;">
                <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Date</label>
                <input type="date" id="edit_date_picker"
                       min="<?php echo date('Y-m-d'); ?>"
                       style="width:100%;padding:0.55rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;"
                       onchange="loadEditSlots(this.value, document.getElementById('edit_new_service_id').value, parseInt(document.getElementById('edit_people_count').value)||1)">
            </div>
            <div style="margin-bottom:0.85rem;">
                <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Available Time Slots</label>
                <div id="edit-slot-loading" style="display:none;font-size:0.8rem;color:var(--gray);">Loading slots...</div>
                <div id="edit-slot-grid" style="display:grid;grid-template-columns:repeat(4,1fr);gap:0.4rem;"></div>
            </div>
            <div style="margin-bottom:1rem;">
                <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Notes</label>
                <textarea name="notes" id="edit_notes" rows="2"
                          style="width:100%;padding:0.55rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;resize:vertical;box-sizing:border-box;"
                          placeholder="Special requests, address for home service..."></textarea>
            </div>
            <?php if (is_cashier()): ?><input type="hidden" name="pin" value=""><?php endif; ?>
            <div style="display:flex;gap:0.75rem;">
                <button type="<?php echo is_cashier() ? 'button' : 'submit'; ?>" class="btn btn-primary" style="flex:1;"
                        <?php if (is_cashier()): ?>onclick="openPinGate('Save Changes',this.closest('form'))"<?php endif; ?>>Save Changes</button>
                <button type="button" onclick="closeEditModal()" class="btn btn-secondary">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- ── ADD EXTRA SERVICE MODAL (appointment card) ────────────────────────── -->
<div id="extraServiceModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:1000;align-items:center;justify-content:center;padding:1rem;">
    <div style="background:var(--bg2);border-radius:16px;padding:1.5rem;max-width:480px;width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 8px 40px rgba(0,0,0,0.2);">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;">
            <span style="font-weight:800;font-size:1rem;color:var(--brown);">Add Extra Service</span>
            <span id="extraSvcRateBadge" style="font-size:0.7rem;background:var(--bg3);padding:0.15rem 0.55rem;border-radius:20px;color:var(--gray);font-weight:400;"></span>
        </div>
        <form method="POST" id="extraServiceForm" data-extra-svc="1">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action"      value="add_extra_service">
            <input type="hidden" name="appt_id"      id="extra-modal-appt-id">
            <input type="hidden" name="extra_svc_id" id="extra-modal-svc-id">
            <input type="hidden" name="extra_duration_id" id="extra-modal-duration-id">

            <div style="margin-bottom:0.75rem;">
                <label style="font-size:0.73rem;color:var(--gray);font-weight:600;display:block;margin-bottom:3px;">For which person?</label>
                <select name="person_label" id="extra-modal-person"
                        style="width:100%;padding:0.4rem 0.65rem;border:1px solid var(--border2);border-radius:7px;background:var(--bg3);color:var(--brown);font-size:0.85rem;"></select>
            </div>

            <div style="margin-bottom:0.75rem;">
                <label style="font-size:0.73rem;color:var(--gray);font-weight:600;display:block;margin-bottom:4px;">Service <span style="color:var(--rust);">*</span></label>
                <input type="text" id="extra-modal-search" placeholder="Search services…" autocomplete="off"
                       oninput="filterExtraServiceList(this.value)"
                       style="width:100%;padding:0.5rem 0.7rem;border:1px solid var(--border2);border-radius:7px;background:var(--bg3);color:var(--brown);font-size:0.85rem;box-sizing:border-box;">
                <div id="extra-modal-selected" style="display:none;margin-top:0.4rem;padding:0.5rem 0.7rem;border-radius:7px;background:var(--gold-dim);font-size:0.83rem;color:var(--brown);font-weight:600;align-items:center;justify-content:space-between;">
                    <span id="extra-modal-selected-name"></span>
                    <button type="button" onclick="clearExtraServiceSelection()" style="background:none;border:none;color:var(--rust);cursor:pointer;font-size:0.9rem;">✕</button>
                </div>
                <div id="extra-modal-svc-list" style="margin-top:0.4rem;max-height:200px;overflow-y:auto;border:1px solid var(--border2);border-radius:7px;background:var(--bg3);">
                    <?php foreach ($services_by_cat as $cat => $svcs): ?>
                    <div class="extra-svc-group">
                        <div style="padding:0.3rem 0.65rem;font-size:0.68rem;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:var(--gray);background:var(--bg4);position:sticky;top:0;">
                            <?php echo htmlspecialchars($cat); ?>
                        </div>
                        <?php foreach ($svcs as $sv):
                            $_row_d = $svc_duration_pricing[$sv['id']] ?? null;
                            $_row_promo = $_row_d && !empty($_row_d['is_promo_active']);
                        ?>
                        <div class="extra-svc-row" data-name="<?php echo htmlspecialchars(mb_strtolower($sv['name'])); ?>"
                             onclick='selectExtraService(<?php echo (int)$sv['id']; ?>, <?php echo json_encode($sv['name'], JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'
                             style="padding:0.45rem 0.65rem;font-size:0.83rem;color:var(--brown);cursor:pointer;border-top:1px solid var(--border2);display:flex;justify-content:space-between;align-items:center;gap:0.5rem;">
                            <span><?php echo htmlspecialchars($sv['name']); ?></span>
                            <span style="flex-shrink:0;display:flex;align-items:center;gap:0.35rem;">
                                <?php if ($_row_promo): ?>
                                <span style="text-decoration:line-through;color:var(--gray);font-size:0.78em;">₱<?php echo number_format($_row_d['regular_price'], 2); ?></span>
                                <span style="color:var(--brown);">₱<?php echo number_format($_row_d['active_price'], 2); ?></span>
                                <span style="font-size:0.63rem;background:#fdf4ff;color:#a21caf;padding:0.05rem 0.4rem;border-radius:20px;border:1px solid #d946ef;">Promo</span>
                                <?php else: ?>
                                <span style="color:var(--gray);">₱<?php echo number_format($sv['price'], 2); ?></span>
                                <?php endif; ?>
                            </span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endforeach; ?>
                    <div id="extra-modal-no-results" style="display:none;padding:1rem;text-align:center;color:var(--gray);font-size:0.8rem;">No services match.</div>
                </div>
                <span id="extra-modal-svc-err" style="font-size:0.68rem;color:var(--rust);margin-top:2px;display:none;">Select a service</span>
            </div>

            <div id="extra-modal-duration-section" style="display:none;margin-bottom:0.75rem;">
                <label style="font-size:0.73rem;color:var(--gray);font-weight:600;display:block;margin-bottom:4px;">Duration / Package</label>
                <div id="extra-modal-duration-options"></div>
            </div>

            <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.65rem;margin-bottom:0.75rem;">
                <div>
                    <label style="font-size:0.73rem;color:var(--gray);font-weight:600;display:block;margin-bottom:3px;">Charged Price (₱) <span style="color:var(--rust);">*</span></label>
                    <input type="number" name="extra_price" id="extra-modal-price" step="0.01" min="0" placeholder="0.00" required
                           oninput="validateExtraModalForm()"
                           style="width:100%;padding:0.4rem 0.65rem;border:1px solid var(--border2);border-radius:7px;background:var(--bg3);color:var(--brown);font-size:0.85rem;box-sizing:border-box;">
                    <div id="extra-modal-price-hint" style="font-size:0.68rem;color:var(--gray);margin-top:2px;"></div>
                    <span id="extra-modal-price-err" style="font-size:0.68rem;color:var(--rust);margin-top:2px;display:none;"></span>
                </div>
                <div>
                    <label style="font-size:0.73rem;color:var(--gray);font-weight:600;display:block;margin-bottom:3px;">Therapist (optional)</label>
                    <select name="extra_therapist" id="extra-modal-therapist" required onchange="validateExtraModalForm()"
                            style="width:100%;padding:0.4rem 0.65rem;border:1px solid var(--border2);border-radius:7px;background:var(--bg3);color:var(--brown);font-size:0.83rem;"></select>
                    <div id="extra-modal-therapist-note" style="font-size:0.68rem;color:var(--gray);margin-top:2px;display:none;"></div>
                    <span id="extra-modal-therapist-err" style="font-size:0.68rem;color:var(--rust);margin-top:2px;display:none;"></span>
                </div>
            </div>

            <div style="margin-bottom:0.85rem;">
                <label style="font-size:0.73rem;color:var(--gray);font-weight:600;display:block;margin-bottom:3px;">Notes (optional)</label>
                <input type="text" name="extra_notes" id="extra-modal-notes" placeholder="e.g. VIP guest, specific request..."
                       style="width:100%;padding:0.4rem 0.65rem;border:1px solid var(--border2);border-radius:7px;background:var(--bg3);color:var(--brown);font-size:0.83rem;box-sizing:border-box;">
            </div>

            <div style="margin-bottom:0.85rem;padding:0.6rem 0.8rem;background:rgba(201,106,44,0.06);border:1px dashed var(--gold);border-radius:8px;font-size:0.75rem;color:#78350f;">
                Payment for extra services is collected when you mark the session complete.
            </div>

            <div style="display:flex;gap:0.6rem;">
                <button type="submit" id="extra-modal-confirm" class="btn btn-primary" style="flex:1;opacity:0.5;cursor:not-allowed;" disabled>Confirm Add Service</button>
                <button type="button" class="btn btn-secondary" onclick="closeExtraServiceModal()">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- ── ADD SERVICE MODAL ──────────────────────────────────────────────────── -->
<div id="addServiceModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.5);z-index:1000;align-items:center;justify-content:center;padding:1rem;">
    <div style="background:var(--bg2);border-radius:16px;padding:1.5rem;max-width:520px;width:100%;max-height:90vh;overflow-y:auto;box-shadow:0 8px 40px rgba(0,0,0,0.2);">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1.25rem;">
            <span style="font-weight:800;font-size:1rem;color:var(--brown);">Add Service to Order</span>
            <button onclick="closeAddServiceModal()" style="background:none;border:none;font-size:1.2rem;cursor:pointer;color:var(--gray);">✕</button>
        </div>
        <div style="font-size:0.8rem;color:var(--gray);margin-bottom:1rem;" id="addSvcCustomerName"></div>
        <form method="POST">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action"    value="add_service_to_order">
            <input type="hidden" name="order_id"  id="add_svc_order_id">
            <input type="hidden" name="booking_date" id="add_svc_booking_date">
            <div style="margin-bottom:0.85rem;">
                <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Service</label>
                <select name="service_id" id="add_svc_service_id"
                        style="width:100%;padding:0.55rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;"
                        onchange="loadAddSvcSlots()">
                    <option value="">— Select service —</option>
                    <?php
                    $all_svcs = $conn->query("SELECT id, name, price, session_time FROM services ORDER BY name ASC");
                    while ($sv = $all_svcs->fetch_assoc()):
                    ?>
                    <option value="<?php echo $sv['id']; ?>" data-price="<?php echo $sv['price']; ?>">
                        <?php echo htmlspecialchars($sv['name']); ?> — ₱<?php echo number_format($sv['price'],2); ?>
                    </option>
                    <?php endwhile; ?>
                </select>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.85rem;margin-bottom:0.85rem;">
                <div>
                    <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Date</label>
                    <input type="date" id="add_svc_date_picker"
                           min="<?php echo date('Y-m-d'); ?>"
                           style="width:100%;padding:0.55rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;"
                           onchange="loadAddSvcSlots()">
                </div>
                <div>
                    <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">People</label>
                    <input type="number" name="people_count" id="add_svc_people" min="1" max="10" value="1"
                           style="width:100%;padding:0.55rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;"
                           onchange="loadAddSvcSlots()">
                </div>
            </div>
            <div style="margin-bottom:0.85rem;">
                <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Available Slots</label>
                <div id="add-svc-slot-grid" style="display:grid;grid-template-columns:repeat(4,1fr);gap:0.4rem;"></div>
            </div>
            <div style="margin-bottom:0.85rem;">
                <label style="font-size:0.78rem;font-weight:700;color:var(--brown);display:block;margin-bottom:4px;">Payment for Additional Service</label>
                <select name="add_svc_payment" style="width:100%;padding:0.55rem;border:1px solid var(--border2);border-radius:8px;background:var(--bg3);color:var(--brown);font-size:0.85rem;">
                    <option value="cash">Cash (pay at counter)</option>
                    <option value="gcash">GCash</option>
                    <option value="maya">Maya</option>
                </select>
                <div style="font-size:0.72rem;color:var(--gray);margin-top:4px;">Added to existing order record</div>
            </div>
            <div style="display:flex;gap:0.75rem;">
                <button type="submit" class="btn btn-primary" style="flex:1;">Add Service</button>
                <button type="button" onclick="closeAddServiceModal()" class="btn btn-secondary">Cancel</button>
            </div>
        </form>
    </div>
</div>

<!-- ── PayMongo OTP / Intent Modal (add-on payments) ──────────────────────── -->
<div id="pmModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.65);z-index:9000;align-items:center;justify-content:center;padding:1rem;">
  <div style="background:#fff;border-radius:16px;padding:1.5rem;max-width:420px;width:100%;box-shadow:0 8px 40px rgba(0,0,0,0.28);max-height:90vh;overflow-y:auto;">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1.25rem;">
      <span id="pmModalTitle" style="font-weight:800;font-size:1rem;color:#3B2A1A;">Online Payment</span>
      <button onclick="closePmModal()" id="pmModalCloseBtn" style="background:none;border:none;font-size:1.2rem;cursor:pointer;color:#6b7280;">✕</button>
    </div>
    <div id="pm-step-1">
      <div style="text-align:center;margin-bottom:1.1rem;">
        <div id="pm-method-icon" style="font-size:2.5rem;margin-bottom:0.4rem;"></div>
        <div style="font-weight:700;color:#3B2A1A;font-size:1.15rem;" id="pm-amount-display"></div>
        <div style="color:#6b7280;font-size:0.82rem;margin-top:3px;" id="pm-method-label"></div>
      </div>
      <div id="pm-step1-gcash-maya">
        <label style="font-size:0.78rem;font-weight:700;color:#3B2A1A;display:block;margin-bottom:4px;">Mobile Number</label>
        <input type="tel" id="pm-phone-input" placeholder="09XXXXXXXXX"
               style="width:100%;padding:0.6rem;border:1.5px solid #EAD8C0;border-radius:8px;font-size:0.92rem;color:#3B2A1A;box-sizing:border-box;margin-bottom:0.65rem;">
        <label style="font-size:0.78rem;font-weight:700;color:#3B2A1A;display:block;margin-bottom:4px;">Customer Email <span style="color:red;">*</span></label>
        <input type="email" id="pm-email-input" placeholder="customer@email.com"
               style="width:100%;padding:0.6rem;border:1.5px solid #EAD8C0;border-radius:8px;font-size:0.92rem;color:#3B2A1A;box-sizing:border-box;margin-bottom:0.35rem;">
        <p style="font-size:0.72rem;color:#6b7280;margin:0 0 0.85rem;">Required by PayMongo for digital payments.</p>
      </div>
      <div id="pm-step1-card" style="display:none;">
        <label style="font-size:0.78rem;font-weight:700;color:#3B2A1A;display:block;margin-bottom:4px;">Card Number</label>
        <input type="text" id="pm-card-number" placeholder="0000 0000 0000 0000" maxlength="19"
               oninput="formatCardNumber(this)"
               style="width:100%;padding:0.6rem;border:1.5px solid #EAD8C0;border-radius:8px;font-size:0.92rem;color:#3B2A1A;box-sizing:border-box;margin-bottom:0.65rem;">
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:0.5rem;margin-bottom:0.65rem;">
          <div>
            <label style="font-size:0.72rem;font-weight:700;color:#3B2A1A;display:block;margin-bottom:3px;">Exp Month</label>
            <input type="number" id="pm-card-exp-month" min="1" max="12" placeholder="MM"
                   style="width:100%;padding:0.55rem;border:1.5px solid #EAD8C0;border-radius:7px;font-size:0.85rem;color:#3B2A1A;box-sizing:border-box;">
          </div>
          <div>
            <label style="font-size:0.72rem;font-weight:700;color:#3B2A1A;display:block;margin-bottom:3px;">Exp Year</label>
            <input type="number" id="pm-card-exp-year" min="2024" max="2040" placeholder="YYYY"
                   style="width:100%;padding:0.55rem;border:1.5px solid #EAD8C0;border-radius:7px;font-size:0.85rem;color:#3B2A1A;box-sizing:border-box;">
          </div>
          <div>
            <label style="font-size:0.72rem;font-weight:700;color:#3B2A1A;display:block;margin-bottom:3px;">CVV</label>
            <input type="password" id="pm-card-cvv" maxlength="4" placeholder="•••"
                   style="width:100%;padding:0.55rem;border:1.5px solid #EAD8C0;border-radius:7px;font-size:0.85rem;color:#3B2A1A;box-sizing:border-box;">
          </div>
        </div>
        <label style="font-size:0.78rem;font-weight:700;color:#3B2A1A;display:block;margin-bottom:4px;">Customer Email <span style="color:red;">*</span></label>
        <input type="email" id="pm-email-card" placeholder="customer@email.com"
               style="width:100%;padding:0.6rem;border:1.5px solid #EAD8C0;border-radius:8px;font-size:0.92rem;color:#3B2A1A;box-sizing:border-box;margin-bottom:0.85rem;">
      </div>
      <button onclick="pmSendOtp()" id="pmSendBtn"
              style="width:100%;padding:0.75rem;background:#C96A2C;color:#fff;border:none;border-radius:10px;font-size:0.95rem;font-weight:700;cursor:pointer;">
        ▶ Proceed to Payment
      </button>
      <div style="text-align:center;margin-top:0.6rem;">
        <button onclick="closePmModal()" style="background:none;border:none;color:#6b7280;font-size:0.82rem;cursor:pointer;text-decoration:underline;">Cancel</button>
      </div>
    </div>
    <div id="pm-step-2" style="display:none;text-align:center;padding:0.5rem 0;">
      <div style="font-size:2.5rem;margin-bottom:0.65rem;"></div>
      <div style="font-weight:700;color:#3B2A1A;margin-bottom:0.5rem;">Awaiting Authorization</div>
      <div id="pm-step2-msg" style="color:#6b7280;font-size:0.85rem;line-height:1.5;margin-bottom:1rem;"></div>
      <a id="pm-redirect-link" href="#" target="_blank"
         style="display:inline-block;padding:0.65rem 1.25rem;background:#C96A2C;color:#fff;border-radius:9px;font-size:0.88rem;font-weight:700;text-decoration:none;margin-bottom:1rem;">Open Payment</a>
      <div style="font-size:0.75rem;color:#6b7280;margin-bottom:1rem;">
        Waiting for confirmation… <span id="pm-poll-counter" style="font-weight:600;"></span>
      </div>
      <button onclick="pmBackToStep1()" style="width:100%;padding:0.6rem;background:transparent;border:1px solid #d1d5db;color:#6b7280;border-radius:9px;font-size:0.82rem;cursor:pointer;">
        ← Change Payment Details
      </button>
    </div>
    <div id="pm-step-3" style="display:none;text-align:center;padding:0.5rem 0;">
      <div style="font-size:2.5rem;margin-bottom:0.65rem;"></div>
      <div style="font-weight:700;color:#b91c1c;margin-bottom:0.5rem;" id="pm-err-title">Payment Failed</div>
      <div style="color:#6b7280;font-size:0.85rem;" id="pm-err-msg"></div>
      <button onclick="pmBackToStep1()" style="width:100%;padding:0.6rem;background:transparent;border:1px solid #d1d5db;color:#6b7280;border-radius:9px;font-size:0.82rem;cursor:pointer;margin-top:1rem;">← Try Again</button>
    </div>
    <div id="pm-step-4" style="display:none;text-align:center;padding:0.5rem 0;">
      <div style="font-size:3rem;margin-bottom:0.65rem;"></div>
      <div style="font-weight:800;color:#15803d;font-size:1.1rem;margin-bottom:0.5rem;">Payment Confirmed!</div>
      <div id="pm-done-msg" style="color:#6b7280;font-size:0.85rem;"></div>
    </div>
    <div id="pm-error-banner" style="display:none;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:0.65rem 0.85rem;margin-top:0.75rem;font-size:0.82rem;color:#b91c1c;"></div>
  </div>
</div>

<!-- ── QR Ph Payment Modal ──────────────────────────────────────────────────── -->
<div id="qrphModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,0.65);z-index:9000;align-items:center;justify-content:center;padding:1rem;">
  <div style="background:#fff;border-radius:16px;padding:1.5rem;max-width:320px;width:100%;box-shadow:0 8px 40px rgba(0,0,0,0.28);text-align:center;">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;">
      <span style="font-weight:800;font-size:1rem;color:#3B2A1A;">QR Ph Payment</span>
      <button onclick="closeQrphModal()" style="background:none;border:none;font-size:1.2rem;cursor:pointer;color:#6b7280;">✕</button>
    </div>
    <p style="font-size:0.82rem;color:#6b7280;margin-bottom:0.85rem;line-height:1.5;">
      Customer scans with any Philippine banking app<br>(GCash, Maya, BPI, BDO, UnionBank, etc.)
    </p>
    <div id="qrphImageContainer" style="margin:0 auto 0.85rem;width:280px;height:auto;min-height:180px;display:flex;align-items:center;justify-content:center;background:#f5f5f5;border-radius:10px;border:1px solid #EAD8C0;">
      <span style="color:#6b7280;font-size:0.82rem;">Generating…</span>
    </div>
    <div id="qrphAmount" style="font-size:1.3rem;font-weight:800;color:#3B2A1A;margin-bottom:0.4rem;"></div>
    <div id="qrphStatus" style="font-size:0.85rem;color:#C96A2C;margin-bottom:1rem;">Waiting for payment…</div>
    <button onclick="closeQrphModal()" style="padding:0.55rem 1.5rem;border:1.5px solid #d1d5db;border-radius:8px;background:#fff;color:#6b7280;font-size:0.85rem;cursor:pointer;font-family:inherit;">Cancel</button>
  </div>
</div>

<script>
// ── Add-on OTP payment flow ────────────────────────────────────────────────────
var pmState = {
    intentId:'', pmId:'', method:'', amount:0,
    pollTimer:null, pollCount:0, addonForm:null
};

// Intercept add-on form submissions for online payment methods
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('form[data-extra-svc]').forEach(function(form) {
        form.addEventListener('submit', function(e) {
            var pmRadio = form.querySelector('[name="extra_payment_method"]:checked');
            var method  = pmRadio ? pmRadio.value : 'cash';
            if (method === 'qrph') {
                e.preventDefault();
                var priceInput = form.querySelector('[name="extra_price"]');
                var amount = parseFloat(priceInput ? priceInput.value : 0) || 0;
                if (amount <= 0) { uiAlert('Please enter a valid price.'); return; }
                openAddonQrphModal(form, amount);
                return;
            }
            if (!['gcash','maya','card'].includes(method)) return; // cash/bank: normal submit
            e.preventDefault();
            var priceInput = form.querySelector('[name="extra_price"]');
            var amount = parseFloat(priceInput ? priceInput.value : 0) || 0;
            if (amount <= 0) { uiAlert('Please enter a valid price.'); return; }
            openAddonPaymentModal(form, method, amount);
        });
    });
});

function openAddonPaymentModal(form, method, amount) {
    if (pmState.pollTimer) clearInterval(pmState.pollTimer);
    pmState.intentId = ''; pmState.pmId = ''; pmState.pollCount = 0;
    pmState.method   = method;
    pmState.amount   = parseFloat(amount) || 0;
    pmState.addonForm = form;
    var labels = {gcash:'GCash', maya:'Maya', card:'Credit/Debit Card'};
    document.getElementById('pm-amount-display').textContent = '₱' + pmState.amount.toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    document.getElementById('pm-method-label').textContent   = labels[method] || method;
    var isCard = method === 'card';
    document.getElementById('pm-step1-gcash-maya').style.display = isCard ? 'none' : '';
    document.getElementById('pm-step1-card').style.display        = isCard ? ''     : 'none';
    var phoneEl = document.getElementById('pm-phone-input');
    if (phoneEl) phoneEl.value = '';
    document.getElementById('pmModalCloseBtn').style.display = '';
    pmShowStep(1);
    document.getElementById('pmModal').style.display = 'flex';
}

function closePmModal() {
    if (pmState.pollTimer) clearInterval(pmState.pollTimer);
    document.getElementById('pmModal').style.display = 'none';
}

function pmShowStep(n) {
    [1,2,3,4].forEach(function(i) {
        var el = document.getElementById('pm-step-' + i);
        if (el) el.style.display = (i === n) ? '' : 'none';
    });
    document.getElementById('pm-error-banner').style.display = 'none';
}

function pmError(msg) {
    var el = document.getElementById('pm-error-banner');
    el.textContent = '' + msg; el.style.display = '';
    var btn = document.getElementById('pmSendBtn');
    if (btn) { btn.disabled = false; btn.textContent = '▶ Proceed to Payment'; }
}

function pmGetCsrf() {
    var el = document.querySelector('input[name="csrf_token"]');
    return el ? el.value : '';
}

function pmSendOtp() {
    var btn = document.getElementById('pmSendBtn');
    btn.disabled = true; btn.textContent = 'Processing…';
    document.getElementById('pm-error-banner').style.display = 'none';
    var phone = (document.getElementById('pm-phone-input')?.value || '').trim();
    var email = '';
    if (pmState.method === 'gcash' || pmState.method === 'maya') {
        email = (document.getElementById('pm-email-input')?.value || '').trim();
        if (!phone) { pmError('Please enter a mobile number.'); return; }
        if (!email) { pmError('Customer email is required for GCash/Maya payment.'); return; }
    }
    if (pmState.method === 'card') {
        var num  = (document.getElementById('pm-card-number')?.value || '').replace(/\s/g,'');
        var expM = document.getElementById('pm-card-exp-month')?.value || '';
        var expY = document.getElementById('pm-card-exp-year')?.value  || '';
        var cvv  = document.getElementById('pm-card-cvv')?.value || '';
        email    = (document.getElementById('pm-email-card')?.value || '').trim();
        if (!num || !expM || !expY || !cvv) { pmError('Please fill in all card details.'); return; }
    }
    // Step 1: Create intent
    var amountCentavos = Math.round(pmState.amount * 100);
    var fd1 = new FormData();
    fd1.append('action', 'create_intent');
    fd1.append('csrf_token', pmGetCsrf());
    fd1.append('amount_centavos', amountCentavos);
    fd1.append('pm_method', pmState.method);
    fd1.append('description', 'Add-on service payment');
    fetch('paymongo_intent.php', {method:'POST', body:fd1, credentials:'same-origin'})
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.error) { pmError(data.error); return; }
            pmState.intentId = data.intent_id;
            // Step 2: Attach method
            var fd2 = new FormData();
            fd2.append('action', 'attach_method');
            fd2.append('csrf_token', pmGetCsrf());
            fd2.append('intent_id', pmState.intentId);
            fd2.append('pm_method', pmState.method);
            fd2.append('phone', phone);
            fd2.append('name', '');
            fd2.append('email', email);
            if (pmState.method === 'card') {
                fd2.append('card_number',    document.getElementById('pm-card-number')?.value || '');
                fd2.append('card_exp_month', document.getElementById('pm-card-exp-month')?.value || '');
                fd2.append('card_exp_year',  document.getElementById('pm-card-exp-year')?.value  || '');
                fd2.append('card_cvv',       document.getElementById('pm-card-cvv')?.value || '');
            }
            return fetch('paymongo_intent.php', {method:'POST', body:fd2, credentials:'same-origin'});
        })
        .then(function(r) { return r ? r.json() : null; })
        .then(function(data) {
            if (!data) return;
            if (data.error) { pmError(data.error); return; }
            pmState.pmId = data.pm_id || '';
            if (data.status === 'succeeded') {
                pmDoneAddon(data.reference || pmState.intentId);
                return;
            }
            var na = data.next_action;
            var redirectUrl = (na && na.redirect && na.redirect.url) ? na.redirect.url : '';
            pmShowStep(2);
            var mname = {gcash:'GCash',maya:'Maya',card:'3D Secure'}[pmState.method] || '';
            document.getElementById('pm-step2-msg').textContent =
                'Please authorize the payment in your ' + mname + ' app, then return here.';
            var linkEl = document.getElementById('pm-redirect-link');
            if (redirectUrl) {
                linkEl.href = redirectUrl;
                linkEl.textContent = 'Open ' + mname;
                linkEl.style.display = 'inline-block';
                window.open(redirectUrl, '_blank');
            } else {
                linkEl.style.display = 'none';
            }
            pmState.pollCount = 0;
            pmState.pollTimer = setInterval(pmPollStatus, 3000);
        })
        .catch(function(e) { pmError(e.message); });
}

function pmBackToStep1() {
    if (pmState.pollTimer) clearInterval(pmState.pollTimer);
    pmShowStep(1);
    var btn = document.getElementById('pmSendBtn');
    if (btn) { btn.disabled = false; btn.textContent = '▶ Proceed to Payment'; }
}

function pmPollStatus() {
    pmState.pollCount++;
    var counter = document.getElementById('pm-poll-counter');
    if (counter) counter.textContent = '(check ' + pmState.pollCount + ' of 40)';
    if (pmState.pollCount > 40) {
        clearInterval(pmState.pollTimer);
        pmShowStep(3);
        document.getElementById('pm-err-title').textContent = 'Payment Timed Out';
        document.getElementById('pm-err-msg').textContent   = 'We couldn\'t confirm your payment. Please try again or use cash.';
        return;
    }
    var fd = new FormData();
    fd.append('action', 'check_intent');
    fd.append('csrf_token', pmGetCsrf());
    fd.append('intent_id', pmState.intentId);
    fetch('paymongo_intent.php', {method:'POST', body:fd, credentials:'same-origin'})
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.error) return;
            if (data.status === 'succeeded') {
                clearInterval(pmState.pollTimer);
                pmDoneAddon(data.reference || pmState.intentId);
            } else if (data.status === 'payment_error' || data.status === 'failed') {
                clearInterval(pmState.pollTimer);
                pmShowStep(3);
                document.getElementById('pm-err-title').textContent = 'Payment Failed';
                document.getElementById('pm-err-msg').textContent   = 'Payment was not completed. Please try again.';
            }
        })
        .catch(function() {});
}

function pmDoneAddon(reference) {
    var form = pmState.addonForm;
    if (!form) { location.reload(); return; }
    function injectHidden(name, val) {
        var inp = form.querySelector('[name="' + name + '"]');
        if (!inp) { inp = document.createElement('input'); inp.type='hidden'; inp.name=name; form.appendChild(inp); }
        inp.value = val;
    }
    injectHidden('paymongo_reference', reference || pmState.intentId);
    injectHidden('paymongo_method',    pmState.method);
    document.getElementById('pmModalCloseBtn').style.display = 'none';
    pmShowStep(4);
    var mnames = {gcash:'GCash', maya:'Maya', card:'Card'};
    document.getElementById('pm-done-msg').textContent =
        'Payment confirmed via ' + (mnames[pmState.method]||pmState.method) + '. Submitting…';
    setTimeout(function() { form.submit(); }, 1200);
}

function formatCardNumber(input) {
    var v = input.value.replace(/\s+/g,'').replace(/\D/g,'');
    var m = v.match(/\d{1,4}/g);
    input.value = m ? m.join(' ') : '';
}

// ── QR Ph add-on flow ─────────────────────────────────────────────────────────
var qrphAddonState = { sessionId: '', checkoutUrl: '', pollTimer: null, addonForm: null, amount: 0 };

function openAddonQrphModal(form, amount) {
    qrphAddonState.addonForm = form;
    qrphAddonState.amount    = parseFloat(amount) || 0;
    qrphAddonState.sessionId = '';
    if (qrphAddonState.pollTimer) clearInterval(qrphAddonState.pollTimer);

    var modal = document.getElementById('qrphModal');
    modal.style.display = 'flex';
    document.getElementById('qrphAmount').textContent =
        '₱' + qrphAddonState.amount.toLocaleString('en-PH', {minimumFractionDigits:2, maximumFractionDigits:2});
    document.getElementById('qrphImageContainer').innerHTML =
        '<span style="color:#6b7280;font-size:0.82rem;">Generating QR code…</span>';
    document.getElementById('qrphStatus').textContent = 'Waiting for payment…';
    document.getElementById('qrphStatus').style.color = '#C96A2C';

    var _qrOid = '0';
    if (form) {
        var _oidInp = form.querySelector('[name="order_id"]');
        if (_oidInp && _oidInp.value) _qrOid = _oidInp.value;
    }
    var fd = new FormData();
    fd.append('action',      'create_qrph');
    fd.append('csrf_token',  pmGetCsrf());
    fd.append('order_id',    _qrOid);
    fd.append('amount',      qrphAddonState.amount.toFixed(2));
    fd.append('description', 'Recovery Spa Service');
    fetch('paymongo_intent.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (!data.success) {
                document.getElementById('qrphImageContainer').innerHTML =
                    '<span style="color:#b91c1c;font-size:0.82rem;">' + (data.error || 'Failed to generate QR code') + '</span>';
                return;
            }
            qrphAddonState.sessionId   = data.session_id;
            qrphAddonState.checkoutUrl = data.checkout_url;
            var cont = document.getElementById('qrphImageContainer');
            cont.style.width     = '280px';
            cont.style.height    = 'auto';
            cont.style.minHeight = '180px';
            cont.innerHTML =
                '<div style="text-align:center;padding:1.5rem;">'
              + '<div style="font-size:2.5rem;margin-bottom:0.75rem;"></div>'
              + '<p style="font-size:0.85rem;color:#3B2A1A;margin-bottom:1rem;line-height:1.5;">'
              + 'Click below to open the QR Ph payment page in a new window.</p>'
              + '<button type="button" onclick="window.open(qrphAddonState.checkoutUrl,\'paymongo_qrph\',\'width=420,height=700\')" '
              + 'style="padding:0.7rem 1.5rem;background:#C96A2C;color:#fff;'
              + 'border:none;border-radius:8px;font-weight:700;font-size:0.9rem;cursor:pointer;">Open QR Code</button>'
              + '</div>';
            var popup = window.open(data.checkout_url, 'paymongo_qrph', 'width=420,height=700');
            if (!popup || popup.closed || typeof popup.closed === 'undefined') {
                cont.innerHTML =
                    '<div style="text-align:center;padding:1.5rem;">'
                  + '<p style="font-size:0.85rem;color:#b91c1c;margin-bottom:1rem;">'
                  + 'Popup blocked by browser. Click below to open manually:</p>'
                  + '<button type="button" onclick="window.open(qrphAddonState.checkoutUrl,\'_blank\')" '
                  + 'style="padding:0.7rem 1.5rem;background:#C96A2C;color:#fff;'
                  + 'border:none;border-radius:8px;font-weight:700;cursor:pointer;">Open Payment Page</button>'
                  + '</div>';
            }
            startAddonQrphPolling();
        })
        .catch(function(err) {
            document.getElementById('qrphImageContainer').innerHTML =
                '<span style="color:#b91c1c;font-size:0.82rem;">' + err.message + '</span>';
        });
}

function startAddonQrphPolling() {
    var pollCount = 0;
    qrphAddonState.pollTimer = setInterval(function() {
        pollCount++;
        if (pollCount > 60) {
            clearInterval(qrphAddonState.pollTimer);
            document.getElementById('qrphStatus').textContent = 'Timed out. Please cancel and try again.';
            document.getElementById('qrphStatus').style.color = '#b91c1c';
            return;
        }
        var fd = new FormData();
        fd.append('action',     'check_qrph');
        fd.append('csrf_token', pmGetCsrf());
        fd.append('session_id', qrphAddonState.sessionId);
        fd.append('order_id',   '0');
        fetch('paymongo_intent.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.success && data.paid) {
                    clearInterval(qrphAddonState.pollTimer);
                    document.getElementById('qrphStatus').textContent = 'Payment received!';
                    document.getElementById('qrphStatus').style.color = '#15803d';
                    qrphDoneAddon(data.reference || qrphAddonState.sessionId);
                }
            })
            .catch(function() {});
    }, 3000);
}

function qrphDoneAddon(reference) {
    var form = qrphAddonState.addonForm;
    if (!form) { location.reload(); return; }
    function injectHidden(name, val) {
        var inp = form.querySelector('[name="' + name + '"]');
        if (!inp) { inp = document.createElement('input'); inp.type = 'hidden'; inp.name = name; form.appendChild(inp); }
        inp.value = val;
    }
    injectHidden('paymongo_reference', reference);
    injectHidden('paymongo_method',    'qrph');
    document.getElementById('qrphStatus').textContent = 'Confirmed! Submitting…';
    setTimeout(function() {
        document.getElementById('qrphModal').style.display = 'none';
        form.submit();
    }, 1000);
}

function closeQrphModal() {
    if (qrphAddonState.pollTimer) clearInterval(qrphAddonState.pollTimer);
    document.getElementById('qrphModal').style.display = 'none';
}
</script>

<?php require_once 'admin_footer.php'; ?>