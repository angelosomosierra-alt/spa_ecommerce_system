<?php
/**
 * daily_report.php — Daily Sales Report
 * Mirrors the client's Google Sheets format.
 * Access: all admins (owner, marketing, IT, cashier/receptionist)
 */
require_once '../config.php';
ensure_upgrade_voucher_columns($conn);
redirect_if_not_admin();

$msg      = '';
$msg_type = 'success';

// ── FEATURE FLAG ──────────────────────────────────────────────────────────────
// Set to true to restore full locking behaviour; false disables all lock checks.
$LOCK_FEATURE_ENABLED = true;

// Receptionist PIN gate — session-based so only prompted once per session
if (is_cashier() && empty($_SESSION['report_pin_ok'])) {
    $pin_error = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['report_pin'])) {
        $entered = trim($_POST['report_pin']);
        $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
        $ps->bind_param("s", $entered); $ps->execute();
        $pr_row = $ps->get_result()->fetch_assoc(); $ps->close();
        if ($pr_row) {
            $_SESSION['report_pin_ok'] = true;
            $_SESSION['report_receptionist_name'] = $pr_row['full_name'];
            header("Location: daily_report.php?date=" . urlencode($_GET['date'] ?? date('Y-m-d'))); exit();
        } else {
            $pin_error = 'Incorrect PIN. Please try again.';
        }
    }
    // Render PIN gate page
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Daily Report — PIN Required</title>
    <?php include __DIR__ . '/../_favicon.php'; ?>
<style>
body{font-family:'Segoe UI',sans-serif;background:#f5f0eb;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;}
.gate-box{background:#fff;border-radius:16px;padding:2.5rem 2rem;max-width:380px;width:100%;box-shadow:0 8px 40px rgba(0,0,0,0.12);text-align:center;}
.gate-box h2{margin:0 0 0.5rem;font-size:1.25rem;color:#5c3a1e;}
.gate-box p{color:#888;font-size:0.9rem;margin:0 0 1.5rem;}
.gate-box input{width:100%;padding:0.65rem;border:1px solid #ddd;border-radius:10px;font-size:1.4rem;letter-spacing:0.5em;text-align:center;box-sizing:border-box;color:#5c3a1e;margin-bottom:1rem;}
.gate-box button{width:100%;padding:0.75rem;background:#c96a2c;color:#fff;border:none;border-radius:10px;font-size:1rem;font-weight:700;cursor:pointer;}
.gate-box button:hover{background:#a85520;}
.err{color:#dc2626;font-size:0.85rem;margin-bottom:0.75rem;}
</style>
</head>
<body>
<div class="gate-box">
    <h2>Daily Report</h2>
    <p>Enter your 4-digit PIN to access the report.</p>
    <form method="POST">
        <?php echo csrf_field(); ?>
        <input type="password" name="report_pin" maxlength="4" placeholder="••••" autofocus>
        <?php if ($pin_error): ?><div class="err"><?php echo htmlspecialchars($pin_error); ?></div><?php endif; ?>
        <button type="submit">Unlock Report</button>
    </form>
</div>
</body>
</html><?php
    exit();
}

// Validate and sanitize the date parameter — prevents SQL injection via $report_date
$report_date = $_GET['date'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $report_date) || !strtotime($report_date)) {
    $report_date = date('Y-m-d');
}

// Receptionist can only view today's report — show notice instead of silently redirecting
if (is_cashier() && $report_date !== date('Y-m-d')) {
    $report_date = date('Y-m-d');
    $msg      = 'Receptionists can only view today\'s report. Showing today\'s data.';
    $msg_type = 'warning';
}

$active_tab = $_GET['tab'] ?? 'log';

// ── Fetch daily report header ─────────────────────────────────────────────────
$_rpt_s = $conn->prepare("SELECT * FROM daily_reports WHERE report_date = ? LIMIT 1");
$_rpt_s->bind_param("s", $report_date);
$_rpt_s->execute();
$rpt = $_rpt_s->get_result()->fetch_assoc();
$_rpt_s->close();

// ── LOCK / UNLOCK ─────────────────────────────────────────────────────────────
if (isset($_GET['lock']) && is_full_access()) {
    if ($rpt) {
        $lock = intval($_GET['lock']);
        $by   = $lock ? (int)$_SESSION['user_id'] : null;
        $at   = $lock ? date('Y-m-d H:i:s') : null;
        $stmt = $conn->prepare("UPDATE daily_reports SET is_locked=?, locked_at=?, locked_by=? WHERE id=?");
        $stmt->bind_param("isii", $lock, $at, $by, $rpt['id']); $stmt->execute(); $stmt->close();
        header("Location: daily_report.php?date=$report_date&tab=$active_tab"); exit();
    }
}

// ── SUBMIT REPORT ─────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_report') {
    verify_csrf_token();
    require_once __DIR__ . '/../notify.php';

    $fails = [];

    if (!$rpt) {
        $fails[] = 'Save the report header first.';
    } else {
        if ((float)($rpt['cash_on_hand'] ?? 0) <= 0)
            $fails[] = 'Cash on Hand must be entered and greater than zero.';
        if (empty(trim($rpt['opening_cashier'] ?? '')))
            $fails[] = 'Opening cashier name is missing.';
        if (empty(trim($rpt['closing_cashier'] ?? '')))
            $fails[] = 'Closing cashier name is missing.';
        $dq = $conn->prepare("SELECT COUNT(*) AS c FROM daily_report_denominations WHERE report_id=? AND quantity>0");
        $dq->bind_param("i", $rpt['id']); $dq->execute();
        if ((int)$dq->get_result()->fetch_assoc()['c'] === 0) $fails[] = 'Cash denominations are empty — enter at least one.';
        $dq->close();
    }

    $sq = $conn->prepare("SELECT COUNT(*) AS c FROM daily_report_spreadsheet_rows WHERE report_date=?");
    $sq->bind_param("s", $report_date); $sq->execute();
    if ((int)$sq->get_result()->fetch_assoc()['c'] === 0) $fails[] = 'No service entries in the Spreadsheet tab — add at least one row.';
    $sq->close();

    if ($fails) {
        $msg_type = 'warning';
        $msg = '<strong>Cannot submit — please fix the following:</strong><ul style="margin:0.4rem 0 0 1.2rem;">'
             . implode('', array_map(fn($f) => '<li>' . htmlspecialchars($f) . '</li>', $fails)) . '</ul>';
    } else {
        $uid = (int)$_SESSION['user_id'];
        $now = date('Y-m-d H:i:s');
        $st  = $conn->prepare("UPDATE daily_reports SET is_locked=1, locked_at=?, locked_by=? WHERE id=?");
        $st->bind_param("sii", $now, $uid, $rpt['id']); $st->execute(); $st->close();

        $submitter = $_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Unknown';
        $nice_date = date('F j, Y', strtotime($report_date));
        $notif_link = "daily_report.php?date=$report_date";
        $notif_msg  = "Daily report for $nice_date submitted by $submitter.";
        add_notification($conn, null, 'report_submitted', 'Daily Report Submitted', $notif_msg, $notif_link);

        // Best-effort email to owners — failure does not block submission
        try {
            require_once __DIR__ . '/../_mailer.php';
            $mail = make_mailer();
            $mail->isHTML(false);
            $mail->Subject = "Daily Report Submitted – $nice_date";
            $mail->Body    = "The daily report for $nice_date has been submitted by $submitter.\n\n"
                           . "Log in to the admin panel to view or unlock it.";
            $sent_to = 0;
            $ownerQ = $conn->query("SELECT email, full_name FROM users WHERE admin_role='owner' AND role='admin' AND deleted_at IS NULL AND email IS NOT NULL AND email != ''");
            if ($ownerQ) {
                foreach ($ownerQ->fetch_all(MYSQLI_ASSOC) as $ow) {
                    $mail->addAddress($ow['email'], $ow['full_name']);
                    $sent_to++;
                }
            }
            if ($sent_to > 0) $mail->send();
        } catch (\Throwable $e) {
            // intentionally silent — email is best-effort
        }

        log_activity($conn, 'submit_report', "Submitted daily report for $report_date", 'daily_report', $rpt['id'], null);

        // Re-fetch so the page renders as locked
        $r2 = $conn->prepare("SELECT * FROM daily_reports WHERE report_date=?");
        $r2->bind_param("s", $report_date); $r2->execute();
        $rpt = $r2->get_result()->fetch_assoc(); $r2->close();

        $msg_type = 'success';
        $msg = "Daily report for <strong>$nice_date</strong> submitted and locked successfully.";
    }
}

// ── SAVE REPORT HEADER ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_header'])) {
    verify_csrf_token();
    $oc    = sanitize_input($_POST['opening_cashier'] ?? '');
    $cc    = sanitize_input($_POST['closing_cashier'] ?? '');
    $coh   = floatval($_POST['cash_on_hand'] ?? 0);
    $pos   = floatval($_POST['pos_reading']  ?? 0);
    $notes = sanitize_input($_POST['notes'] ?? '');
    if ($rpt) {
        if (!$LOCK_FEATURE_ENABLED || !$rpt['is_locked']) {
            $stmt = $conn->prepare("UPDATE daily_reports SET opening_cashier=?,closing_cashier=?,cash_on_hand=?,pos_reading=?,notes=? WHERE id=?");
            $stmt->bind_param("ssddsi", $oc, $cc, $coh, $pos, $notes, $rpt['id']); $stmt->execute(); $stmt->close();
            $msg = "Report header saved.";
        } else { $msg = "Report is locked."; $msg_type = 'warning'; }
    } else {
        $uid = (int)$_SESSION['user_id'];
        $stmt = $conn->prepare("INSERT INTO daily_reports (report_date,opening_cashier,closing_cashier,cash_on_hand,pos_reading,notes,created_by) VALUES (?,?,?,?,?,?,?)");
        $stmt->bind_param("sssddsi", $report_date, $oc, $cc, $coh, $pos, $notes, $uid); $stmt->execute(); $stmt->close();
        $msg = "Daily report created.";
    }
    // Re-fetch after save using prepared statement
    $_rs2 = $conn->prepare("SELECT * FROM daily_reports WHERE report_date = ? LIMIT 1");
    $_rs2->bind_param("s", $report_date); $_rs2->execute();
    $rpt = $_rs2->get_result()->fetch_assoc(); $_rs2->close();
}

// ── SAVE DENOMINATIONS ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_denoms'])) {
    verify_csrf_token();
    if ($rpt && (!$LOCK_FEATURE_ENABLED || !$rpt['is_locked'])) {
        // Save closing denominations only. PHP turns the "." in a coin's
        // field name (closing_denom_0.25) into "_", so look coins up that way.
        $denoms = [1000,500,200,100,50,20,10,5,1,0.5,0.25,0.1,0.05];
        $stmt = $conn->prepare("
            INSERT INTO daily_report_denominations (report_id, denomination, quantity, `type`)
            VALUES (?, ?, ?, 'closing')
            ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)
        ");
        foreach ($denoms as $d) {
            $qty = max(0, intval($_POST['closing_denom_' . str_replace('.', '_', (string)$d)] ?? 0));
            $stmt->bind_param("idi", $rpt['id'], $d, $qty);
            $stmt->execute();
        }
        $stmt->close();
        $msg = "Cash denominations saved.";
    } elseif ($rpt && $LOCK_FEATURE_ENABLED && $rpt['is_locked']) { $msg = "Report is locked."; $msg_type = 'warning'; }
    else { $msg = "Save the report header first."; $msg_type = 'warning'; }
}

// ── SAVE GC ───────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_gc'])) {
    verify_csrf_token();
    if (!$rpt || ($LOCK_FEATURE_ENABLED && $rpt['is_locked'])) { $msg = $rpt ? "Report is locked." : "Save header first."; $msg_type='warning'; }
    else {
        $gc_type   = in_array($_POST['gc_type']??'', ['sold','redeemed']) ? $_POST['gc_type'] : 'sold';
        $gc_client = sanitize_input($_POST['gc_client'] ?? '');
        $gc_series = sanitize_input($_POST['gc_series'] ?? '');
        $gc_voucher= sanitize_input($_POST['gc_voucher'] ?? '');
        $gc_qty    = max(1, intval($_POST['gc_qty'] ?? 1));
        $gc_amount = floatval($_POST['gc_amount'] ?? 0);
        $gc_remark = sanitize_input($_POST['gc_remarks'] ?? '');
        $uid = (int)$_SESSION['user_id'];
        if (!empty($gc_client) && $gc_amount > 0) {
            $stmt = $conn->prepare("INSERT INTO gift_certificates (report_date,type,series,client_name,voucher_code,qty,amount,remarks,created_by) VALUES (?,?,?,?,?,?,?,?,?)");
            $stmt->bind_param("sssssidsi", $report_date, $gc_type, $gc_series, $gc_client, $gc_voucher, $gc_qty, $gc_amount, $gc_remark, $uid);
            $stmt->execute(); $stmt->close();
            $msg = "Gift certificate entry saved.";
        } else { $msg = "Client name and amount are required."; $msg_type='danger'; }
    }
}
if (isset($_GET['del_gc']) && is_full_access()) {
    $stmt = $conn->prepare("DELETE FROM gift_certificates WHERE id=? AND report_date=?");
    $stmt->bind_param("is", intval($_GET['del_gc']), $report_date); $stmt->execute(); $stmt->close();
    header("Location: daily_report.php?date=$report_date&tab=gc"); exit();
}

// ── SAVE UNPAID CORP ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_unpaid'])) {
    verify_csrf_token();
    if (!$rpt || ($LOCK_FEATURE_ENABLED && $rpt['is_locked'])) { $msg = $rpt ? "Report is locked." : "Save header first."; $msg_type='warning'; }
    else {
        $up_name   = sanitize_input($_POST['up_name']   ?? '');
        $up_amount = floatval($_POST['up_amount'] ?? 0);
        $up_series = sanitize_input($_POST['up_series'] ?? '');
        $uid = (int)$_SESSION['user_id'];
        if (!empty($up_name) && $up_amount > 0) {
            $stmt = $conn->prepare("INSERT INTO unpaids_corp (report_date,client_name,amount,series,created_by) VALUES (?,?,?,?,?)");
            $stmt->bind_param("ssdsi", $report_date, $up_name, $up_amount, $up_series, $uid);
            $stmt->execute(); $stmt->close();
            $msg = "Unpaid entry saved.";
        } else { $msg = "Name and amount required."; $msg_type='danger'; }
    }
}
if (isset($_GET['del_unpaid']) && is_full_access()) {
    $stmt = $conn->prepare("DELETE FROM unpaids_corp WHERE id=? AND report_date=?");
    $stmt->bind_param("is", intval($_GET['del_unpaid']), $report_date); $stmt->execute(); $stmt->close();
    header("Location: daily_report.php?date=$report_date&tab=gc"); exit();
}

// ── COLLECT AN EARLIER UNPAID ("Nagbayad na") ────────────────────────────────
$_dr_editable = !($LOCK_FEATURE_ENABLED && $rpt && $rpt['is_locked']);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['collect_unpaid'])) {
    verify_csrf_token();
    if (!$_dr_editable) { $msg = "Report is locked."; $msg_type = 'warning'; }
    else {
        $uc_id     = intval($_POST['uc_unpaid_id'] ?? 0);
        $uc_amount = round(floatval($_POST['uc_amount'] ?? 0), 2);
        $uc_method = in_array($_POST['uc_method'] ?? '', ['cash','card','gcash'], true) ? $_POST['uc_method'] : 'cash';
        $q = $conn->prepare("SELECT u.client_name, u.amount - IFNULL((SELECT SUM(c.amount) FROM unpaid_collections c WHERE c.unpaid_id = u.id), 0) AS balance
                             FROM unpaids_corp u WHERE u.id = ? AND u.report_date <= ?");
        $q->bind_param("is", $uc_id, $report_date); $q->execute();
        $uc_row = $q->get_result()->fetch_assoc(); $q->close();
        if (!$uc_row) { $msg = "Unpaid entry not found."; $msg_type = 'danger'; }
        elseif ($uc_amount <= 0 || $uc_amount > round((float)$uc_row['balance'], 2)) {
            $msg = "Amount must be more than ₱0 and not more than the balance of ₱" . number_format((float)$uc_row['balance'], 2) . ".";
            $msg_type = 'danger';
        } else {
            $uid = (int)$_SESSION['user_id'];
            $stmt = $conn->prepare("INSERT INTO unpaid_collections (unpaid_id, report_date, amount, payment_method, created_by) VALUES (?,?,?,?,?)");
            $stmt->bind_param("isdsi", $uc_id, $report_date, $uc_amount, $uc_method, $uid);
            $stmt->execute(); $stmt->close();
            $msg = "Payment recorded: " . htmlspecialchars($uc_row['client_name']) . " ₱" . number_format($uc_amount, 2) . " (" . ucfirst($uc_method) . ")."
                 . ($uc_method === 'cash' ? " Include it in the cash count." : "");
        }
    }
    $active_tab = 'gc';
}
if (isset($_GET['del_collection']) && is_full_access()) {
    if ($_dr_editable) {
        $stmt = $conn->prepare("DELETE FROM unpaid_collections WHERE id=? AND report_date=?");
        $_dc = intval($_GET['del_collection']);
        $stmt->bind_param("is", $_dc, $report_date); $stmt->execute(); $stmt->close();
    }
    header("Location: daily_report.php?date=$report_date&tab=gc"); exit();
}

// ── CARD TERMINAL CHECK: settlement slip total ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_card_slip'])) {
    verify_csrf_token();
    if (!$rpt) { $msg = "Save the report header first."; $msg_type = 'warning'; }
    elseif (!$_dr_editable) { $msg = "Report is locked."; $msg_type = 'warning'; }
    else {
        $slip_raw = trim($_POST['card_slip_total'] ?? '');
        $slip = $slip_raw === '' ? null : round(floatval($slip_raw), 2);
        $stmt = $conn->prepare("UPDATE daily_reports SET card_slip_total=? WHERE id=?");
        $stmt->bind_param("di", $slip, $rpt['id']); $stmt->execute(); $stmt->close();
        $rpt['card_slip_total'] = $slip;
        $msg = $slip === null ? "Settlement slip total cleared." : "Settlement slip total saved.";
    }
    $active_tab = 'summary';
}

// ── EXPENSE: paid from the drawer or not ─────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_exp_off_drawer']) && is_owner()) {
    verify_csrf_token();
    if ($_dr_editable) {
        $_eid = intval($_POST['exp_id'] ?? 0);
        $_off = !empty($_POST['off_drawer']) ? 1 : 0;
        $stmt = $conn->prepare("UPDATE business_expenses SET off_drawer=? WHERE id=? AND expense_date=?");
        $stmt->bind_param("iis", $_off, $_eid, $report_date); $stmt->execute(); $stmt->close();
    }
    header("Location: daily_report.php?date=$report_date&tab=expenses"); exit();
}

// ── SAVE PRODUCT SALE ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_prodsale'])) {
    verify_csrf_token();
    if (!$rpt || ($LOCK_FEATURE_ENABLED && $rpt['is_locked'])) { $msg = $rpt ? "Report is locked." : "Save header first."; $msg_type='warning'; }
    else {
        $ps_particular = sanitize_input($_POST['ps_particular'] ?? '');
        $ps_qty        = max(1, intval($_POST['ps_qty'] ?? 1));
        $ps_price      = floatval($_POST['ps_price'] ?? 0);
        $uid = (int)$_SESSION['user_id'];
        if (!empty($ps_particular) && $ps_price > 0) {
            $stmt = $conn->prepare("INSERT INTO daily_product_sales (report_date,particular,qty,price,created_by) VALUES (?,?,?,?,?)");
            $stmt->bind_param("ssidi", $report_date, $ps_particular, $ps_qty, $ps_price, $uid);
            $stmt->execute(); $stmt->close();
            $msg = "Product sale saved.";
        } else { $msg = "Particular and price are required."; $msg_type='danger'; }
    }
}
if (isset($_GET['del_prodsale']) && is_full_access()) {
    $stmt = $conn->prepare("DELETE FROM daily_product_sales WHERE id=? AND report_date=?");
    $stmt->bind_param("is", intval($_GET['del_prodsale']), $report_date); $stmt->execute(); $stmt->close();
    header("Location: daily_report.php?date=$report_date&tab=products"); exit();
}

// ── AJAX: Unlock spreadsheet editing ─────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'unlock_ss_edit') {
    header('Content-Type: application/json');
    if (!verify_csrf_token_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF error']); exit; }
    if ($LOCK_FEATURE_ENABLED && $rpt && $rpt['is_locked']) { echo json_encode(['ok'=>false,'msg'=>'Report is locked.']); exit; }
    $pin_input = trim($_POST['pin'] ?? '');
    if (empty($pin_input)) { echo json_encode(['ok'=>false,'msg'=>'PIN is required.']); exit; }
    $ps = $conn->prepare("SELECT full_name FROM receptionist_pins WHERE pin = ? LIMIT 1");
    $ps->bind_param("s", $pin_input); $ps->execute();
    $pr = $ps->get_result()->fetch_assoc(); $ps->close();
    if (!$pr) { echo json_encode(['ok'=>false,'msg'=>'Incorrect PIN.']); exit; }
    $editor_name = $pr['full_name'];
    $_SESSION['ss_edit_unlocked'] = true;
    $_SESSION['ss_edit_person']   = $editor_name;
    $_SESSION['ss_edit_date']     = $report_date;
    $_SESSION['ss_edit_expires']  = time() + 1800;
    log_activity($conn, 'ss_edit_unlock',
        "Spreadsheet edit unlocked for {$report_date} by {$editor_name}",
        'daily_report', $rpt['id'] ?? null,
        ['id' => null, 'name' => $editor_name, 'role' => 'cashier']);
    echo json_encode(['ok'=>true,'person'=>$editor_name]); exit;
}

// ── AJAX: Save spreadsheet row ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_ss_row') {
    header('Content-Type: application/json');
    if (!verify_csrf_token_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF error']); exit; }
    if ($LOCK_FEATURE_ENABLED && $rpt && $rpt['is_locked']) { echo json_encode(['ok'=>false,'msg'=>'Report is locked.']); exit; }
    $ss_unlocked_ajax = !empty($_SESSION['ss_edit_unlocked'])
        && ($_SESSION['ss_edit_date'] ?? '') === $report_date
        && ($_SESSION['ss_edit_expires'] ?? 0) > time();
    if (is_cashier() && !$ss_unlocked_ajax) { echo json_encode(['ok'=>false,'msg'=>'Edit not unlocked. Please enter PIN first.']); exit; }
    $ss_editor     = is_cashier()
        ? ($_SESSION['ss_edit_person'] ?? '')
        : ($_SESSION['full_name'] ?? ($_SESSION['username'] ?? 'Admin'));
    $row_id        = intval($_POST['row_id'] ?? 0);
    $row_order     = intval($_POST['row_order'] ?? 0);
    $time_in       = sanitize_input($_POST['time_in']        ?? '');
    $time_out      = sanitize_input($_POST['time_out']       ?? '');
    $slip_no       = sanitize_input($_POST['slip_no']        ?? '');
    $client_name   = sanitize_input($_POST['client_name']    ?? '');
    $service_name  = sanitize_input($_POST['service_name']   ?? '');
    $service_id    = intval($_POST['service_id']   ?? 0);
    $stylist       = sanitize_input($_POST['stylist']        ?? '');
    $therapist_id  = intval($_POST['therapist_id'] ?? 0);
    $regular_price = floatval($_POST['regular_price'] ?? 0);
    $promo_price   = floatval($_POST['promo_price']   ?? 0);
    $celeb_10      = floatval($_POST['celeb_10']      ?? 0);
    $disc_20_pwd   = floatval($_POST['disc_20_pwd']   ?? 0);
    $comm_30       = floatval($_POST['comm_30']       ?? 0);
    $comm_20       = floatval($_POST['comm_20']       ?? 0);
    $comm_15       = floatval($_POST['comm_15']       ?? 0);
    $comm_25       = floatval($_POST['comm_25']       ?? 0);
    $disc_50_staff = floatval($_POST['disc_50_staff'] ?? 0);
    $net_sales     = floatval($_POST['net_sales']     ?? 0);
    $mode_of_pay   = sanitize_input($_POST['mode_of_payment'] ?? '');
    $remarks       = sanitize_input($_POST['remarks']         ?? '');
    $is_refund     = intval($_POST['is_refund'] ?? 0) ? 1 : 0;
    if ($row_id > 0) {
        // Reject editing an imported appointment row unless the user is full-access
        $src_chk = $conn->prepare("SELECT source_appointment_id FROM daily_report_spreadsheet_rows WHERE id=? AND report_date=? LIMIT 1");
        $src_chk->bind_param("is", $row_id, $report_date); $src_chk->execute();
        $src_row = $src_chk->get_result()->fetch_assoc(); $src_chk->close();
        if ($src_row && !is_null($src_row['source_appointment_id']) && !is_full_access()) {
            echo json_encode(['ok'=>false,'msg'=>'Imported appointment rows can only be edited by full-access users.']); exit;
        }
        $stmt = $conn->prepare("
            UPDATE daily_report_spreadsheet_rows SET
                row_order=?,time_in=?,time_out=?,slip_no=?,client_name=?,
                service_name=?,service_id=?,stylist=?,therapist_id=?,
                regular_price=?,promo_price=?,celeb_10=?,
                disc_20_pwd=?,comm_30=?,comm_20=?,comm_15=?,comm_25=?,disc_50_staff=?,
                net_sales=?,mode_of_payment=?,remarks=?,is_refund=?,updated_by_name=?
            WHERE id=? AND report_date=?
        ");
        $stmt->bind_param("isssssisiddddddddddssisis",
            $row_order,$time_in,$time_out,$slip_no,$client_name,
            $service_name,$service_id,$stylist,$therapist_id,
            $regular_price,$promo_price,$celeb_10,
            $disc_20_pwd,$comm_30,$comm_20,$comm_15,$comm_25,$disc_50_staff,
            $net_sales,$mode_of_pay,$remarks,$is_refund,$ss_editor,
            $row_id,$report_date);
        $stmt->execute(); $stmt->close();
        echo json_encode(['ok'=>true,'row_id'=>$row_id]); exit;
    } else {
        $stmt = $conn->prepare("
            INSERT INTO daily_report_spreadsheet_rows
                (report_date,row_order,time_in,time_out,slip_no,client_name,
                 service_name,service_id,stylist,therapist_id,
                 regular_price,promo_price,celeb_10,
                 disc_20_pwd,comm_30,comm_20,comm_15,comm_25,disc_50_staff,
                 net_sales,mode_of_payment,remarks,is_refund,created_by_name)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
        ");
        $stmt->bind_param("sisssssisiddddddddddssis",
            $report_date,$row_order,$time_in,$time_out,$slip_no,$client_name,
            $service_name,$service_id,$stylist,$therapist_id,
            $regular_price,$promo_price,$celeb_10,
            $disc_20_pwd,$comm_30,$comm_20,$comm_15,$comm_25,$disc_50_staff,
            $net_sales,$mode_of_pay,$remarks,$is_refund,$ss_editor);
        $stmt->execute();
        $new_id = $conn->insert_id;
        $stmt->close();
        echo json_encode(['ok'=>true,'row_id'=>$new_id]); exit;
    }
}

// ── AJAX: Delete spreadsheet row ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_ss_row') {
    header('Content-Type: application/json');
    if (!verify_csrf_token_ajax()) { echo json_encode(['ok'=>false,'msg'=>'CSRF error']); exit; }
    if ($LOCK_FEATURE_ENABLED && $rpt && $rpt['is_locked']) { echo json_encode(['ok'=>false,'msg'=>'Report is locked.']); exit; }
    $ss_unlocked_ajax = !empty($_SESSION['ss_edit_unlocked'])
        && ($_SESSION['ss_edit_date'] ?? '') === $report_date
        && ($_SESSION['ss_edit_expires'] ?? 0) > time();
    if (is_cashier() && !$ss_unlocked_ajax) { echo json_encode(['ok'=>false,'msg'=>'Edit not unlocked.']); exit; }
    $row_id = intval($_POST['row_id'] ?? 0);
    if ($row_id <= 0) { echo json_encode(['ok'=>false,'msg'=>'Invalid row.']); exit; }
    // Reject deleting an imported appointment row unless the user is full-access
    $src_chk2 = $conn->prepare("SELECT source_appointment_id FROM daily_report_spreadsheet_rows WHERE id=? AND report_date=? LIMIT 1");
    $src_chk2->bind_param("is", $row_id, $report_date); $src_chk2->execute();
    $src_row2 = $src_chk2->get_result()->fetch_assoc(); $src_chk2->close();
    if ($src_row2 && !is_null($src_row2['source_appointment_id']) && !is_full_access()) {
        echo json_encode(['ok'=>false,'msg'=>'Imported appointment rows can only be deleted by full-access users.']); exit;
    }
    $stmt = $conn->prepare("DELETE FROM daily_report_spreadsheet_rows WHERE id=? AND report_date=?");
    $stmt->bind_param("is", $row_id, $report_date); $stmt->execute(); $stmt->close();
    echo json_encode(['ok'=>true]); exit;
}

// ── Grouping key: order_id first, slip number as a fallback ───────────────────
// The Service Log tab (ORDER BY o.id, oi.id, a few hundred lines below) already
// proves order_id ties together multiple order_items under one real order —
// that's the primary signal. But staff can ALSO type the same slip number
// across several separately-submitted walk-in orders for one visit (e.g.
// Chrome Design + Gel Manicure + Nail Cleaning each its own order, same slip
// written on all three) — those have different order_ids, so slip_no is a
// second, weaker grouping signal for exactly that case.
$conn->query("ALTER TABLE daily_report_spreadsheet_rows ADD COLUMN IF NOT EXISTS order_id INT NULL DEFAULT NULL");

/**
 * Resolve the row_order for a new import row belonging to $order_id / $slip_no,
 * or — one guest, several services booked together in one visit (Scenario 1:
 * each its own order, no shared order_id/slip_no) — $booking_group +
 * $customer_name. Checks order_id first (same real order), then slip_no
 * (separate orders, same hand-typed slip), then booking_group+customer_name
 * (separate orders from the same Book Now visit) — whichever already has a
 * row today wins. Returns null when this starts a brand-new cluster; the
 * caller then anchors row_order to this new row's own id, so a cluster's
 * position in the list reflects when it was FIRST detected as completed (the
 * only time imports ever run), not booking time or time-in/time-out.
 */
$ss_resolve_cluster_row_order = function($order_id, $slip_no, $booking_group = '', $customer_name = '') use ($conn, $report_date) {
    $slip_no = trim((string)$slip_no);
    if ($order_id > 0) {
        $q = $conn->prepare("SELECT row_order FROM daily_report_spreadsheet_rows WHERE report_date=? AND order_id=? ORDER BY id ASC LIMIT 1");
        $q->bind_param("si", $report_date, $order_id);
        $q->execute();
        $row = $q->get_result()->fetch_assoc();
        $q->close();
        if ($row) return (int)$row['row_order'];
    }
    if ($slip_no !== '') {
        $q = $conn->prepare("SELECT row_order FROM daily_report_spreadsheet_rows WHERE report_date=? AND slip_no=? ORDER BY id ASC LIMIT 1");
        $q->bind_param("ss", $report_date, $slip_no);
        $q->execute();
        $row = $q->get_result()->fetch_assoc();
        $q->close();
        if ($row) return (int)$row['row_order'];
    }
    $booking_group = trim((string)$booking_group);
    $customer_name = trim((string)$customer_name);
    if ($booking_group !== '' && $customer_name !== '') {
        $q = $conn->prepare("
            SELECT d.row_order
            FROM daily_report_spreadsheet_rows d
            JOIN orders o2 ON o2.id = d.order_id
            WHERE d.report_date = ? AND o2.booking_group = ? AND d.client_name = ?
            ORDER BY d.id ASC LIMIT 1
        ");
        $q->bind_param("sss", $report_date, $booking_group, $customer_name);
        $q->execute();
        $row = $q->get_result()->fetch_assoc();
        $q->close();
        if ($row) return (int)$row['row_order'];
    }
    return null;
};

// ── BACKFILL: give already-imported rows a real order_id + re-cluster them ────
// One-time fix for rows inserted before this scheme existed -- harmless to
// run on every page load since each step only ever touches rows that still
// need it (nothing left to do once a row has order_id set and shares its
// cluster's row_order).
$conn->query("
    UPDATE daily_report_spreadsheet_rows d
    JOIN appointments a ON a.id = d.source_appointment_id
    JOIN order_items oi ON oi.id = a.order_item_id
    SET d.order_id = oi.order_id
    WHERE d.order_id IS NULL AND d.source_appointment_id IS NOT NULL
");
$conn->query("
    UPDATE daily_report_spreadsheet_rows d
    JOIN appointment_extra_services es ON es.id = d.source_extra_service_id
    JOIN appointments a ON a.id = es.appointment_id
    JOIN order_items oi ON oi.id = a.order_item_id
    SET d.order_id = oi.order_id
    WHERE d.order_id IS NULL AND d.source_extra_service_id IS NOT NULL
");
// Pass 1: cluster by order_id (the strong signal).
$ss_recluster1 = $conn->prepare("
    UPDATE daily_report_spreadsheet_rows d
    JOIN (
        SELECT order_id, MIN(row_order) AS anchor
        FROM daily_report_spreadsheet_rows
        WHERE report_date = ? AND order_id IS NOT NULL
        GROUP BY order_id
    ) anc ON anc.order_id = d.order_id
    SET d.row_order = anc.anchor
    WHERE d.report_date = ? AND d.order_id IS NOT NULL
");
$ss_recluster1->bind_param("ss", $report_date, $report_date);
$ss_recluster1->execute();
$ss_recluster1->close();
// Pass 2: merge further by slip_no (separate orders sharing a typed slip) —
// runs after pass 1 so an entire order_id-cluster moves together as one unit.
$ss_recluster2 = $conn->prepare("
    UPDATE daily_report_spreadsheet_rows d
    JOIN (
        SELECT slip_no, MIN(row_order) AS anchor
        FROM daily_report_spreadsheet_rows
        WHERE report_date = ? AND slip_no IS NOT NULL AND slip_no != ''
        GROUP BY slip_no
    ) anc ON anc.slip_no = d.slip_no
    SET d.row_order = anc.anchor
    WHERE d.report_date = ? AND d.slip_no IS NOT NULL AND d.slip_no != ''
");
$ss_recluster2->bind_param("ss", $report_date, $report_date);
$ss_recluster2->execute();
$ss_recluster2->close();
// Pass 3: merge further by (booking_group, client_name) -- one guest, several
// services booked together in one visit (Scenario 1), each its own order with
// no shared order_id or slip_no, so passes 1-2 never catch these. Runs after
// pass 2 so a whole order_id/slip_no cluster moves together as one unit.
$ss_recluster3 = $conn->prepare("
    UPDATE daily_report_spreadsheet_rows d
    JOIN orders o3 ON o3.id = d.order_id
    JOIN (
        SELECT o4.booking_group AS bg, d2.client_name AS cn, MIN(d2.row_order) AS anchor
        FROM daily_report_spreadsheet_rows d2
        JOIN orders o4 ON o4.id = d2.order_id
        WHERE d2.report_date = ? AND o4.booking_group IS NOT NULL AND o4.booking_group != ''
        GROUP BY o4.booking_group, d2.client_name
    ) anc ON anc.bg = o3.booking_group AND anc.cn = d.client_name
    SET d.row_order = anc.anchor
    WHERE d.report_date = ? AND o3.booking_group IS NOT NULL AND o3.booking_group != ''
");
$ss_recluster3->bind_param("ss", $report_date, $report_date);
$ss_recluster3->execute();
$ss_recluster3->close();

// ── BACKFILL: correct Net Sales on rows imported before commit adbcae0 ────────
// Before that fix, a main service row's net_sales was computed as
// (service's promo_price − commission) instead of (amount actually charged −
// commission) -- harmless whenever the customer happened to pay the promo
// price, but wrong whenever a promo is merely DEFINED on the service while
// the customer actually paid regular (commission is always promo-based per
// policy regardless, so that part was never the problem). Recomputes using
// the same formula the import uses today, straight from the appointment's
// own charged_price, and only for rows nobody has since hand-edited in the
// Spreadsheet grid (created_by_name='import' AND never updated) — a
// deliberate manual correction is never overwritten.
$conn->query("
    UPDATE daily_report_spreadsheet_rows d
    JOIN appointments a ON a.id = d.source_appointment_id
    SET d.net_sales = a.charged_price - (d.comm_30 + d.comm_20 + d.comm_15 + d.comm_25)
    WHERE d.source_appointment_id IS NOT NULL
      AND d.created_by_name = 'import'
      AND (d.updated_by_name IS NULL OR d.updated_by_name = '')
      AND d.net_sales <> ROUND(a.charged_price - (d.comm_30 + d.comm_20 + d.comm_15 + d.comm_25), 2)
");

// ── FILL-IN: commissions saved as ₱0 because the therapist had no rate yet ──
// Commission is stored when an appointment (or added service) is completed.
// If the therapist's rate for that service was only set afterwards, ₱0 was
// stored. While the day is unlocked, fill those in with the same formula
// completion uses (promo-price base, booking discount, people handled,
// hotel / influencer rates). Only ₱0 commissions are touched, never Doctor /
// Nurse services or bundles (synced separately below), and a Spreadsheet
// row is refreshed only if nobody hand-edited it.
if (!($LOCK_FEATURE_ENABLED && !empty($rpt['is_locked']))) {
    $_rate = function (int $tid, int $sid) use ($conn) {
        $q = $conn->prepare("SELECT commission_percent, influencer_flat_rate FROM therapist_commission WHERE therapist_id = ? AND service_id = ? LIMIT 1");
        $q->bind_param("ii", $tid, $sid); $q->execute();
        $r = $q->get_result()->fetch_assoc(); $q->close();
        return $r ?: null;
    };
    $_refresh_row = function (string $where_col, int $src_id, int $sid, int $tid, float $comm, float $charged) use ($conn, $report_date) {
        $b = route_commission_to_buckets($conn, $sid, $tid, $comm);
        $net = $charged - $comm;
        $u = $conn->prepare("UPDATE daily_report_spreadsheet_rows SET comm_30=?, comm_20=?, comm_15=?, comm_25=?, net_sales=?
                              WHERE report_date=? AND $where_col=? AND created_by_name='import' AND (updated_by_name IS NULL OR updated_by_name='')");
        $u->bind_param("dddddsi", $b['comm_30'], $b['comm_20'], $b['comm_15'], $b['comm_25'], $net, $report_date, $src_id);
        $u->execute(); $u->close();
    };
    $_pkg_from_f = PKG_SPLIT_FROM;

    // Main services
    $_fq = $conn->prepare("
        SELECT a.id AS appt_id, a.service_id, a.service_duration_id, a.rate_type, a.charged_price,
               GREATEST(1, IFNULL(a.people_count, 1)) AS people,
               s.price AS svc_price, IFNULL(o.total_amount, 0) AS order_total, IFNULL(o.discount_amount, 0) AS order_disc
        FROM appointments a
        JOIN services s ON s.id = a.service_id
        LEFT JOIN service_durations sd ON sd.id = a.service_duration_id
        LEFT JOIN order_items oi ON oi.id = a.order_item_id
        LEFT JOIN orders o ON o.id = oi.order_id
        WHERE a.status = 'completed' AND DATE(a.appointment_date) = ?
          AND NOT (IFNULL(sd.session_count, 1) > 1)
          AND EXISTS (SELECT 1 FROM appointment_therapists t WHERE t.appointment_id = a.id AND t.therapist_id IS NOT NULL AND IFNULL(t.commission, 0) <= 0)");
    $_fq->bind_param("s", $report_date); $_fq->execute();
    foreach ($_fq->get_result()->fetch_all(MYSQLI_ASSOC) as $_a) {
        $sid = (int)$_a['service_id'];
        if (service_is_medical($conn, $sid) || get_package_components($conn, $sid)) continue;
        $infl = ($_a['rate_type'] ?? '') === 'influencer';
        if (!$infl && (float)$_a['charged_price'] <= 0) continue;
        $changed = false;
        $ths = $conn->query("SELECT id, therapist_id, IFNULL(people_handled,1) AS ph, IFNULL(commission,0) AS commission FROM appointment_therapists WHERE appointment_id = " . (int)$_a['appt_id'] . " AND therapist_id IS NOT NULL")->fetch_all(MYSQLI_ASSOC);
        foreach ($ths as $t) {
            if ((float)$t['commission'] > 0) continue;
            $r = $_rate((int)$t['therapist_id'], $sid); if (!$r) continue;
            $ph = max(1, (int)$t['ph']); $pct = (float)$r['commission_percent'];
            if ($infl) {
                $c = (float)$r['influencer_flat_rate'] * $ph;
            } elseif (($_a['rate_type'] ?? '') === 'hotel') {
                $c = round((float)$_a['svc_price'] * $ph * $pct / 100, 2);
            } else {
                $frac = (float)$_a['order_total'] > 0 ? (float)$_a['order_disc'] / (float)$_a['order_total'] : 0.0;
                $base = get_commission_base_price($sid, $_a['service_duration_id'] ? (int)$_a['service_duration_id'] : null, (float)$_a['svc_price']);
                $c = round($base * (1 - $frac) * $ph * $pct / 100, 2);
            }
            if ($c <= 0) continue;
            $u = $conn->prepare("UPDATE appointment_therapists SET commission = ? WHERE id = ?");
            $u->bind_param("di", $c, $t['id']); $u->execute(); $u->close();
            $changed = true;
        }
        if ($changed && !$infl) {
            $tot = (float)$conn->query("SELECT IFNULL(SUM(commission),0) FROM appointment_therapists WHERE appointment_id = " . (int)$_a['appt_id'])->fetch_row()[0];
            $first = (int)$conn->query("SELECT IFNULL(MIN(therapist_id),0) FROM appointment_therapists WHERE appointment_id = " . (int)$_a['appt_id'])->fetch_row()[0];
            $_refresh_row('source_appointment_id', (int)$_a['appt_id'], $sid, $first, $tot, (float)$_a['charged_price']);
        }
    }
    $_fq->close();

    // Added services
    $_fq = $conn->prepare("
        SELECT es.id, es.service_id, es.therapist_id, es.charged_price, es.rate_type, es.service_duration_id,
               GREATEST(1, IFNULL(es.total_sessions, 1)) AS sessions, s.price AS svc_price, sd.regular_price AS dur_regular
        FROM appointment_extra_services es
        JOIN appointments a ON a.id = es.appointment_id
        JOIN services s ON s.id = es.service_id
        LEFT JOIN service_durations sd ON sd.id = es.service_duration_id
        WHERE a.status = 'completed' AND DATE(a.appointment_date) = ?
          AND es.therapist_id IS NOT NULL AND IFNULL(es.commission, 0) <= 0");
    $_fq->bind_param("s", $report_date); $_fq->execute();
    foreach ($_fq->get_result()->fetch_all(MYSQLI_ASSOC) as $_e) {
        $sid = (int)$_e['service_id'];
        if (service_is_medical($conn, $sid) || get_package_components($conn, $sid)) continue;
        $infl = ($_e['rate_type'] ?? '') === 'influencer';
        if (!$infl && (float)$_e['charged_price'] <= 0) continue;
        $r = $_rate((int)$_e['therapist_id'], $sid); if (!$r) continue;
        $pct = (float)$r['commission_percent']; $n = (int)$_e['sessions'];
        $reg = (float)($_e['dur_regular'] ?: $_e['svc_price']);
        if ($infl)                                   $c = (float)$r['influencer_flat_rate'];
        elseif (($_e['rate_type'] ?? '') === 'hotel') $c = round($reg * $pct / 100, 2);
        else $c = round(get_commission_base_price($sid, $_e['service_duration_id'] ? (int)$_e['service_duration_id'] : null, $reg) * $pct / 100, 2);
        $c = round($c / $n, 2); // a multi-session add-on is one row per session
        if ($c <= 0) continue;
        $u = $conn->prepare("UPDATE appointment_extra_services SET commission = ? WHERE id = ?");
        $u->bind_param("di", $c, $_e['id']); $u->execute(); $u->close();
        if (!$infl) $_refresh_row('source_extra_service_id', (int)$_e['id'], $sid, (int)$_e['therapist_id'], $c, (float)$_e['charged_price']);
    }
    $_fq->close();
}

// Re-link bookings whose duration option was deleted by an older Services
// save, so Promo Price / commission base read the right option again.
relink_orphan_service_durations($conn);

// ── SYNC: Package service commission ─────────────────────────────────────────
// A Package (service_package_components) pays the therapist each component's
// own rate on that component's own promo price (compute_package_commission()).
// A package completed before its components -- or the therapist's rates for
// them -- were set up saved too little (₱0, or only the services that had a
// rate), and its imported row kept that forever (imports never re-run on an
// existing row). While the day is unlocked, package commission is kept equal
// to the current component calculation; locking the report freezes it.
// Spreadsheet rows somebody hand-edited are never touched.
if (!($LOCK_FEATURE_ENABLED && !empty($rpt['is_locked']))) {
    ensure_service_package_components_table($conn);
    // Main services
    $_pk = $conn->prepare("
        SELECT d.id AS row_id, d.created_by_name, d.updated_by_name, a.id AS appt_id, a.service_id, a.charged_price,
               (d.comm_30 + d.comm_20 + d.comm_15 + d.comm_25) AS row_comm
        FROM daily_report_spreadsheet_rows d
        JOIN appointments a ON a.id = d.source_appointment_id
        WHERE d.report_date = ? AND a.rate_type != 'influencer'
          AND a.service_id IN (SELECT package_service_id FROM service_package_components)");
    $_pk->bind_param("s", $report_date); $_pk->execute();
    foreach ($_pk->get_result()->fetch_all(MYSQLI_ASSOC) as $_r) {
        if (service_is_medical($conn, (int)$_r['service_id'])) continue; // doctor: no commission
        $_ths = $conn->query("SELECT id, therapist_id, IFNULL(people_handled,1) AS ph, IFNULL(person_slot,1) AS person_slot, notes, commission FROM appointment_therapists WHERE appointment_id = " . (int)$_r['appt_id'] . " AND therapist_id IS NOT NULL")->fetch_all(MYSQLI_ASSOC);
        // Per person_slot, the "default" therapist is whoever's row isn't a
        // package-component override (see assign_package_component_therapist)
        // -- an unoverridden component is credited to them.
        $_slot_default = [];
        foreach ($_ths as $_t) {
            $_slot = (int)$_t['person_slot'];
            if (($_t['notes'] ?? '') !== 'pkg_override') $_slot_default[$_slot] = (int)$_t['therapist_id'];
            elseif (!isset($_slot_default[$_slot])) $_slot_default[$_slot] = (int)$_t['therapist_id'];
        }
        $_changed = false; $_total = 0.0; $_first_tid = 0;
        foreach ($_ths as $_t) {
            $_c = (float)$_t['commission'];
            $_default_tid = $_slot_default[(int)$_t['person_slot']] ?? (int)$_t['therapist_id'];
            $_want = round(compute_package_commission($conn, (int)$_r['service_id'], $_default_tid, (int)$_r['appt_id'], (int)$_t['person_slot'], (int)$_t['therapist_id'])['total'] * max(1, (int)$_t['ph']), 2);
            if ($_want > 0 && round($_want - $_c, 2) != 0.0) {
                $_c = $_want;
                $_u = $conn->prepare("UPDATE appointment_therapists SET commission = ? WHERE id = ?");
                $_u->bind_param("di", $_c, $_t['id']); $_u->execute(); $_u->close();
                $_changed = true;
            }
            $_total += $_c;
            if (!$_first_tid || (int)$_t['therapist_id'] < $_first_tid) $_first_tid = (int)$_t['therapist_id'];
        }
        // Refresh the row when a commission was just filled in, or when the
        // row was imported with less than the appointment now carries.
        if (($_changed || round($_total - (float)$_r['row_comm'], 2) != 0.0) && $_total > 0
            && $_r['created_by_name'] === 'import' && empty($_r['updated_by_name'])) {
            $_b = route_commission_to_buckets($conn, (int)$_r['service_id'], $_first_tid, $_total);
            $_net = (float)$_r['charged_price'] - $_total;
            $_u = $conn->prepare("UPDATE daily_report_spreadsheet_rows SET comm_30=?, comm_20=?, comm_15=?, comm_25=?, net_sales=? WHERE id=?");
            $_u->bind_param("dddddi", $_b['comm_30'], $_b['comm_20'], $_b['comm_15'], $_b['comm_25'], $_net, $_r['row_id']);
            $_u->execute(); $_u->close();
        }
    }
    $_pk->close();
    // Add-on services that are packages
    $_pk = $conn->prepare("
        SELECT d.id AS row_id, d.created_by_name, d.updated_by_name, es.id AS es_id, es.service_id, es.therapist_id, es.charged_price,
               IFNULL(es.commission, 0) AS es_comm, (d.comm_30 + d.comm_20 + d.comm_15 + d.comm_25) AS row_comm
        FROM daily_report_spreadsheet_rows d
        JOIN appointment_extra_services es ON es.id = d.source_extra_service_id
        WHERE d.report_date = ? AND es.therapist_id IS NOT NULL
          AND IFNULL(es.rate_type, 'regular') != 'influencer'
          AND es.service_id IN (SELECT package_service_id FROM service_package_components)");
    $_pk->bind_param("s", $report_date); $_pk->execute();
    foreach ($_pk->get_result()->fetch_all(MYSQLI_ASSOC) as $_r) {
        if (service_is_medical($conn, (int)$_r['service_id'])) continue; // doctor: no commission
        $_c = compute_package_commission($conn, (int)$_r['service_id'], (int)$_r['therapist_id'])['total'];
        if ($_c <= 0) continue;
        if (round($_c - (float)$_r['es_comm'], 2) == 0.0 && round($_c - (float)$_r['row_comm'], 2) == 0.0) continue;
        $_u = $conn->prepare("UPDATE appointment_extra_services SET commission = ? WHERE id = ?");
        $_u->bind_param("di", $_c, $_r['es_id']); $_u->execute(); $_u->close();
        if ($_r['created_by_name'] === 'import' && empty($_r['updated_by_name'])) {
            $_b = route_commission_to_buckets($conn, (int)$_r['service_id'], (int)$_r['therapist_id'], $_c);
            $_net = (float)$_r['charged_price'] - $_c;
            $_u = $conn->prepare("UPDATE daily_report_spreadsheet_rows SET comm_30=?, comm_20=?, comm_15=?, comm_25=?, net_sales=? WHERE id=?");
            $_u->bind_param("dddddi", $_b['comm_30'], $_b['comm_20'], $_b['comm_15'], $_b['comm_25'], $_net, $_r['row_id']);
            $_u->execute(); $_u->close();
        }
    }
    $_pk->close();
}

// Why an imported row shows no commission -- shown under the service name so
// staff can fix the cause themselves (a missing rate, a hand edit, a lock).
function ss_zero_commission_reason(mysqli $conn, array $r, bool $locked): string {
    if (empty($r['source_appointment_id']) || !empty($r['is_refund'])) return '';
    $has_comm = (float)$r['comm_30'] + (float)$r['comm_20'] + (float)$r['comm_15'] + (float)$r['comm_25'] > 0;
    $a = $conn->query("SELECT a.service_id, a.rate_type, a.charged_price, s.name FROM appointments a JOIN services s ON s.id = a.service_id WHERE a.id = " . (int)$r['source_appointment_id'])->fetch_assoc();
    if (!$a || ($a['rate_type'] ?? '') === 'influencer') return '';
    if (service_is_medical($conn, (int)$a['service_id'])) return ''; // doctor: blank on purpose
    $ths = $conn->query("SELECT t.id, t.full_name, t.pay_type FROM appointment_therapists at JOIN therapists t ON t.id = at.therapist_id WHERE at.appointment_id = " . (int)$r['source_appointment_id'])->fetch_all(MYSQLI_ASSOC);
    if (!$ths) return 'No therapist is recorded on this appointment, so no commission.';
    $comps = get_package_components($conn, (int)$a['service_id']);
    // A package with commission can still be short a service's rate, so
    // packages are always checked; anything else only when it shows ₱0.
    if ($has_comm && !$comps) return '';
    // Looks like a package by name but has no components saved: commission
    // falls back to one rate on the service itself, which usually isn't set.
    if (!$comps && stripos($a['name'], 'package') !== false) {
        $twin = $conn->prepare("SELECT s.id FROM services s WHERE s.name = ? AND s.id != ?
                                  AND EXISTS (SELECT 1 FROM service_package_components p WHERE p.package_service_id = s.id) LIMIT 1");
        $twin->bind_param("si", $a['name'], $a['service_id']); $twin->execute();
        $twin_id = (int)($twin->get_result()->fetch_assoc()['id'] ?? 0); $twin->close();
        if ($twin_id) return "This booking used service #{$a['service_id']}, but the package services are saved on another service with the same name (#{$twin_id}). Open Services → edit #{$a['service_id']} → Package Components, tick its services and Save (or archive the duplicate), then reopen this report.";
        return "\"{$a['name']}\" (service #{$a['service_id']}) has no Package Components saved, so it isn't treated as a package. Open Services → edit it → Package Components, tick the services inside it and Save, then reopen this report.";
    }
    $check = $comps ? array_map(fn($c) => ['id' => (int)$c['component_service_id'], 'name' => $c['name']], $comps)
                    : [['id' => (int)$a['service_id'], 'name' => $a['name']]];
    $missing = [];
    foreach ($ths as $t) {
        if (($t['pay_type'] ?? '') === 'fixed') { $missing[] = "{$t['full_name']} is on fixed pay (no commission)"; continue; }
        foreach ($check as $c) {
            $q = $conn->prepare("SELECT commission_percent FROM therapist_commission WHERE therapist_id = ? AND service_id = ? LIMIT 1");
            $q->bind_param("ii", $t['id'], $c['id']); $q->execute();
            $pct = (float)($q->get_result()->fetch_assoc()['commission_percent'] ?? 0); $q->close();
            if ($pct <= 0) $missing[] = "{$t['full_name']} has no rate for {$c['name']}" . ($comps ? " (service #{$c['id']})" : '');
        }
    }
    if ($missing) return implode('; ', $missing) . ' — set it in Staff → Commission Matrix, then reopen this report.';
    if (!$comps || $has_comm) return '';
    if ($locked) return 'Package commission is missing. Unlock this report and reopen it to recalculate.';
    if (!empty($r['updated_by_name'])) return 'Package commission is missing on a hand-edited row. Delete this row and reopen the report to re-import it.';
    return '';
}

// ── AUTO-IMPORT: Completed appointments → spreadsheet rows ────────────────────
// Idempotent — safe on every page load. Skips any appointment already present
// via source_appointment_id. Never modifies live appointment records.
(function() use ($conn, $report_date, $ss_resolve_cluster_row_order) {
    // Duration Variants — this function JOINs to service_durations below, so
    // make sure it exists regardless of page load order (this IIFE runs
    // before _daily_report_data.php's own self-heal, further down the file).
    $conn->query("CREATE TABLE IF NOT EXISTS service_durations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        service_id INT NOT NULL,
        duration_minutes INT NOT NULL,
        regular_price DECIMAL(10,2) NOT NULL,
        promo_price DECIMAL(10,2) NOT NULL,
        UNIQUE KEY uq_service_duration (service_id, duration_minutes),
        CONSTRAINT fk_service_durations_service FOREIGN KEY (service_id) REFERENCES services(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    // Session-Count Packages — this import query reads session_count below and
    // runs before _daily_report_data.php's own self-heal further down the file.
    $conn->query("ALTER TABLE service_durations ADD COLUMN IF NOT EXISTS session_count INT NOT NULL DEFAULT 1 AFTER duration_minutes");

    // Pre-load which services have 2+ duration options (Duration Variants) —
    // built once per import run, not queried per row.
    $imp_multi_duration_svc = [];
    $dcq = $conn->query("SELECT service_id, COUNT(*) AS cnt FROM service_durations GROUP BY service_id HAVING COUNT(*) >= 2");
    if ($dcq) foreach ($dcq->fetch_all(MYSQLI_ASSOC) as $_dc)
        $imp_multi_duration_svc[(int)$_dc['service_id']] = true;

    // Fetch appointments eligible for import on this date. Ordinary (and
    // is_two_session) appointments: unchanged rule — must be 'completed' AND
    // dated on this day. Session-Count Packages (session_count > 1): revenue
    // is recognized in full at BOOKING time regardless of how many of the N
    // sessions have completed so far, so they import based on their booking
    // date (created_at) instead, independent of the appointment's current
    // status (which may still be 'assigned'/'approved' with sessions left).
    // Book Now "Continue a package" links the session's appointment to its
    // package_followups row (see admin/_book_now.php).
    $conn->query("ALTER TABLE appointments ADD COLUMN IF NOT EXISTS package_followup_id INT NULL DEFAULT NULL");
    $aq = $conn->prepare("
        SELECT
            a.id                      AS appt_id,
            a.appointment_date,
            a.advance_payment, a.advance_payment_date, a.package_followup_id,
            a.duration_minutes,
            a.charged_price,
            -- appointments.therapist_id is a dead legacy column no other part of
            -- the system writes to anymore (real assignment lives in
            -- appointment_therapists, the junction table joined below via at2).
            -- Reading the old column here caused the commission-percent lookup
            -- to miss for every appointment and silently fall back to the 30%
            -- bucket, even though the peso amount itself (summed from at2 below)
            -- was already correct.
            MIN(at2.therapist_id)     AS appt_therapist_id,
            o.id                      AS order_id,
            o.customer_name,
            o.booking_group,
            o.slip_number,
            o.payment_method,
            o.discount_type,
            o.discount_amount,
            o.completion_discount_type, o.voucher_label,
            IFNULL(o.completion_discount_amount, 0) AS completion_discount_amount,
            o.payment_status,
            GREATEST(1, IFNULL(a.people_count, 1)) AS people,
            oi.service_id,
            COALESCE(s.name, '[Deleted Service]') AS service_name,
            COALESCE(sd.regular_price, s.price) AS regular_price,
            sd.promo_price AS sd_promo_price,
            IFNULL(sd.session_count, 1) AS session_count,
            GROUP_CONCAT(DISTINCT t.full_name ORDER BY t.full_name SEPARATOR ', ') AS therapists,
            IFNULL(SUM(at2.commission), 0)        AS total_commission
        FROM orders o
        JOIN order_items oi  ON oi.order_id      = o.id
        JOIN services    s   ON s.id             = oi.service_id
        JOIN appointments a  ON a.order_item_id  = oi.id
        LEFT JOIN appointment_therapists at2 ON at2.appointment_id = a.id
        LEFT JOIN therapists t ON t.id = at2.therapist_id
        LEFT JOIN service_durations sd ON sd.id = a.service_duration_id
        WHERE a.rate_type != 'influencer'
          AND (
                (IFNULL(sd.session_count, 1) <= 1 AND DATE(a.appointment_date) = ? AND a.status = 'completed')
                OR
                -- Finding B fix: a package's revenue is recognized at booking
                -- REGARDLESS of session-completion status, but only once it's
                -- actually PAID — otherwise it's still sitting in walkin_unpaids
                -- (admin/_daily_report_data.php) and importing it here too would
                -- double-touch the same order (once as recognized revenue, once
                -- as unpaid). An unpaid package simply doesn't import yet; the
                -- next time this booking date's report is opened after the order
                -- clears payment, this same WHERE now matches and it's picked up
                -- automatically, dated on its original booking date.
                (sd.session_count > 1 AND DATE(a.created_at) = ? AND o.payment_status = 'paid' AND a.created_at < ?)
              )
        GROUP BY a.id
        ORDER BY a.appointment_date ASC
    ");
    $_pkg_from_i = PKG_SPLIT_FROM;
    $aq->bind_param("sss", $report_date, $report_date, $_pkg_from_i); $aq->execute();
    $imp_appts = $aq->get_result()->fetch_all(MYSQLI_ASSOC); $aq->close();
    if (empty($imp_appts)) return;

    // Collect already-imported appointment IDs for this date (O(1) lookup)
    $eq = $conn->prepare("SELECT source_appointment_id FROM daily_report_spreadsheet_rows WHERE report_date=? AND source_appointment_id IS NOT NULL");
    $eq->bind_param("s", $report_date); $eq->execute();
    $already = array_flip(array_column($eq->get_result()->fetch_all(MYSQLI_ASSOC), 'source_appointment_id'));
    $eq->close();

    $mop_map = [
        'cash'   => 'Cash',   'gcash'  => 'GCash', 'maya'   => 'Maya',
        'card'   => 'Card',   'swiper' => 'Swiper', 'qr_ph'  => 'QR PH',
        'qrph'   => 'QR PH',  'online' => 'GCash',
    ];

    $ins = $conn->prepare("
        INSERT INTO daily_report_spreadsheet_rows
            (report_date, row_order, time_in, time_out, slip_no, client_name,
             service_name, service_id, stylist, therapist_id,
             regular_price, promo_price, celeb_10,
             disc_20_pwd, comm_30, comm_20, comm_15, comm_25, disc_50_staff,
             net_sales, mode_of_payment, remarks, is_refund, created_by_name,
             source_appointment_id, order_id, advance_payment)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ");

    foreach ($imp_appts as $ap) {
        $appt_id = (int)$ap['appt_id'];
        if (isset($already[$appt_id])) continue; // already imported — skip

        $time_in  = date('h:i A', strtotime($ap['appointment_date']));
        $time_out = (int)$ap['duration_minutes'] > 0
            ? date('h:i A', strtotime($ap['appointment_date']) + (int)$ap['duration_minutes'] * 60)
            : '';

        $service_id    = (int)$ap['service_id'];
        $therapist_id  = (int)($ap['appt_therapist_id'] ?? 0);
        $regular_price = (float)($ap['regular_price'] ?? 0);
        $charged_amount = (float)($ap['charged_price'] ?? 0);
        // "Promo Price" column shows the SERVICE's actual defined promo price
        // (what commission is now based on), not what the customer happened
        // to be charged -- those can differ when a promo exists but the
        // customer paid regular. Falls back to regular_price when no promo
        // is defined, same as before for services without one.
        $sd_promo    = (float)($ap['sd_promo_price'] ?? 0);
        $promo_price = $sd_promo > 0 ? $sd_promo : $regular_price;
        // A booking for several people is one row: its prices are for all of them.
        $regular_price *= (int)$ap['people']; $promo_price *= (int)$ap['people'];
        // Sold at its promo price (price mode Promo): the sale is the promo
        // price, so Regular Price (summed into POS READING) is too.
        if ($charged_amount > 0 && $charged_amount < $regular_price && abs($charged_amount - $promo_price) < 0.01) $regular_price = $charged_amount;
        // One session of a package started before the system tracked it:
        // its price is that session's share, as in the sales report.
        if (!empty($ap['package_followup_id'])) $regular_price = $promo_price = $charged_amount;
        // A down payment received on an earlier day is deducted today as
        // ADVANCE PAYMENT (the advance column); one received today is in
        // the day's down payments instead.
        $adv_col = (($ap['advance_payment_date'] ?? '') !== '' && $ap['advance_payment_date'] !== $report_date)
            ? (float)$ap['advance_payment'] : 0.0;
        // Celebration discount can come from booking-time OR completion-time
        // discount fields -- appointments.celebration_discount is never populated.
        $celeb_10 = 0.0;
        if (($ap['discount_type'] ?? '') === 'celebration') $celeb_10 += (float)$ap['discount_amount'];
        if (($ap['completion_discount_type'] ?? '') === 'celebration') $celeb_10 += (float)$ap['completion_discount_amount'];
        // Senior / PWD and Staff, given at booking or at Check in / Complete
        // (shown on the row; DISCOUNTS in the summary already counts them).
        $disc_20_pwd   = 0.0; $disc_50_staff = 0.0;
        foreach ([['discount_type', 'discount_amount'], ['completion_discount_type', 'completion_discount_amount']] as [$_dt, $_da]) {
            if (in_array($ap[$_dt] ?? '', ['senior', 'pwd'], true)) $disc_20_pwd   += (float)$ap[$_da];
            if (($ap[$_dt] ?? '') === 'employee')                   $disc_50_staff += (float)$ap[$_da];
        }
        $total_comm    = (float)($ap['total_commission'] ?? 0);

        // Route commission to the column(s) matching the therapist's actual
        // rate(s) -- a Package service splits across each component's own
        // rate instead of one lookup against the package's own id (see
        // route_commission_to_buckets()).
        $_buckets = route_commission_to_buckets($conn, $service_id, $therapist_id, $total_comm);
        $comm_30 = $_buckets['comm_30']; $comm_20 = $_buckets['comm_20'];
        $comm_15 = $_buckets['comm_15']; $comm_25 = $_buckets['comm_25'];

        $net_sales   = $charged_amount - $total_comm;
        $raw_mop     = strtolower(trim($ap['payment_method'] ?? ''));
        $mode_of_pay = $mop_map[$raw_mop] ?? 'Cash';
        if (($ap['payment_status'] ?? '') === 'unpaid') $mode_of_pay = 'Unpaid'; // charged to account
        $order_id    = (int)($ap['order_id'] ?? 0);
        $slip_no     = $ap['slip_number']   ?? '';
        $client_name = $ap['customer_name'] ?? '';
        // Join this order's/slip's existing cluster if one was already started
        // today (e.g. a sibling service on the same order or slip, or this
        // row's own extra services imported on an earlier page load), or —
        // one guest, several services booked together in one visit, each its
        // own order (Scenario 1) — this guest's booking_group cluster; null
        // means this is the first row for it, anchored to its own id below.
        $row_order   = $ss_resolve_cluster_row_order($order_id, $slip_no, $ap['booking_group'] ?? '', $client_name);
        $svc_name    = $ap['service_name']  ?? '';
        // Duration Variants — freeze the booked duration (and, for a
        // session-count package, the session count) into the spreadsheet
        // row's name. Shown whenever the service offers more than one
        // duration option, OR this booking used a session-count > 1 variant
        // (worth labeling even if it's the service's only duration option).
        // Every other appointment's name is untouched.
        $_sess_ct = (int)($ap['session_count'] ?? 1);
        if (isset($imp_multi_duration_svc[$service_id]) || $_sess_ct > 1) {
            $svc_name = $svc_name . ' (' . (int)$ap['duration_minutes'] . ' mins'
                      . ($_sess_ct > 1 ? ' × ' . $_sess_ct . ' sessions' : '') . ')';
        }
        $stylist     = $ap['therapists']    ?? '';
        $remarks     = !empty($ap['voucher_label']) ? 'Voucher: ' . $ap['voucher_label'] : '';
        $is_refund   = 0;
        $created_by  = 'import';
        $row_order_insert = $row_order ?? 0; // placeholder; anchored to own id below if this starts a new cluster

        $ins->bind_param("sisssssisiddddddddddssisiid",
            $report_date, $row_order_insert, $time_in, $time_out, $slip_no, $client_name,
            $svc_name, $service_id, $stylist, $therapist_id,
            $regular_price, $promo_price, $celeb_10,
            $disc_20_pwd, $comm_30, $comm_20, $comm_15, $comm_25, $disc_50_staff,
            $net_sales, $mode_of_pay, $remarks, $is_refund, $created_by,
            $appt_id, $order_id, $adv_col);
        $ins->execute();
        if ($row_order === null) {
            $new_id = $conn->insert_id;
            $conn->query("UPDATE daily_report_spreadsheet_rows SET row_order = $new_id WHERE id = $new_id");
        }
    }
    $ins->close();
})();

// ── AUTO-IMPORT: Multi-session package sessions → one row per session ───────
// Packages booked from PKG_SPLIT_FROM on (config.php): each completed session
// is a sale of its share of the package on the day it's done, with that
// session's commission. Keyed by source_session_id (not source_appointment_id,
// which the backfills above treat as "one row = the whole appointment").
(function() use ($conn, $report_date, $ss_resolve_cluster_row_order) {
    $conn->query("ALTER TABLE daily_report_spreadsheet_rows ADD COLUMN IF NOT EXISTS source_session_id INT NULL DEFAULT NULL");
    $pkg_from = PKG_SPLIT_FROM;

    // A package of this kind imported earlier today under the old rule (one
    // full-price row) is replaced by its per-session rows, unless edited.
    $cl = $conn->prepare("
        DELETE d FROM daily_report_spreadsheet_rows d
        JOIN appointments a ON a.id = d.source_appointment_id
        JOIN service_durations sd ON sd.id = a.service_duration_id AND sd.session_count > 1
        WHERE d.report_date = ? AND a.created_at >= ?
          AND d.created_by_name = 'import' AND (d.updated_by_name IS NULL OR d.updated_by_name = '')");
    $cl->bind_param("ss", $report_date, $pkg_from); $cl->execute(); $cl->close();

    $q = $conn->prepare("
        SELECT aps.id AS sess_id, aps.session_number, aps.session_date, aps.completed_at,
               IFNULL(aps.commission, 0) AS commission, aps.therapist_id, t.full_name AS therapist_name,
               a.charged_price, a.duration_minutes, sd.session_count, sd.regular_price, sd.promo_price,
               o.id AS order_id, o.customer_name, o.slip_number, o.payment_method, o.paymongo_method,
               o.discount_type, o.discount_amount, o.completion_discount_type, o.voucher_label,
               IFNULL(o.completion_discount_amount, 0) AS completion_discount_amount,
               oi.service_id, COALESCE(s.name, '[Deleted Service]') AS service_name, s.price AS svc_price
        FROM appointment_sessions aps
        JOIN appointments a ON a.id = aps.appointment_id
        JOIN service_durations sd ON sd.id = a.service_duration_id AND sd.session_count > 1
        JOIN order_items oi ON oi.id = a.order_item_id
        JOIN orders o ON o.id = oi.order_id
        JOIN services s ON s.id = oi.service_id
        LEFT JOIN therapists t ON t.id = aps.therapist_id
        WHERE aps.status = 'completed' AND DATE(aps.completed_at) = ?
          AND a.created_at >= ? AND a.rate_type != 'influencer'
          AND NOT EXISTS (SELECT 1 FROM daily_report_spreadsheet_rows d WHERE d.source_session_id = aps.id)
        ORDER BY aps.completed_at, aps.id");
    $q->bind_param("ss", $report_date, $pkg_from); $q->execute();
    $rows = $q->get_result()->fetch_all(MYSQLI_ASSOC); $q->close();
    if (!$rows) return;

    $mop_map = ['cash' => 'Cash', 'gcash' => 'GCash', 'maya' => 'Maya', 'card' => 'Card', 'swiper' => 'Swiper',
                'qr_ph' => 'QR PH', 'qrph' => 'QR PH', 'online' => 'GCash'];
    $ins = $conn->prepare("
        INSERT INTO daily_report_spreadsheet_rows
            (report_date, row_order, time_in, time_out, slip_no, client_name,
             service_name, service_id, stylist, therapist_id,
             regular_price, promo_price, celeb_10,
             disc_20_pwd, comm_30, comm_20, comm_15, comm_25, disc_50_staff,
             net_sales, mode_of_payment, remarks, is_refund, created_by_name,
             order_id, source_session_id)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,'import',?,?)");
    foreach ($rows as $r) {
        $N = (int)$r['session_count']; $n = (int)$r['session_number']; $C = (float)$r['charged_price'];
        $share = pkg_session_share($C, $N, $n);
        $frac  = $C > 0 ? $share / $C : 0;
        $celeb = 0.0;
        if (($r['discount_type'] ?? '') === 'celebration') $celeb += round((float)$r['discount_amount'] * $frac, 2);
        if (($r['completion_discount_type'] ?? '') === 'celebration') $celeb += round((float)$r['completion_discount_amount'] * $frac, 2);
        $reg   = round((float)($r['regular_price'] ?: $r['svc_price']) / $N, 2);
        $promo = (float)$r['promo_price'] > 0 ? round((float)$r['promo_price'] / $N, 2) : $reg;
        $comm  = (float)$r['commission'];
        $tid   = (int)($r['therapist_id'] ?? 0);
        $b     = route_commission_to_buckets($conn, (int)$r['service_id'], $tid, $comm);
        $net   = $share - $comm;
        $start = $r['session_date'] ?: $r['completed_at'];
        $time_in  = date('h:i A', strtotime($start));
        $time_out = (int)$r['duration_minutes'] > 0 ? date('h:i A', strtotime($start) + (int)$r['duration_minutes'] * 60) : '';
        $svc   = $r['service_name'] . ' (' . (int)$r['duration_minutes'] . ' mins × ' . $N . ' sessions) — Session ' . $n . ' of ' . $N;
        $remarks = $n > 1 ? 'Paid in advance (package)' : ($N > 2 ? 'Sessions 2–' . $N . ' paid in advance' : 'Session 2 paid in advance');
        if (!empty($r['voucher_label'])) $remarks .= ($remarks ? ' · ' : '') . 'Voucher: ' . $r['voucher_label'];
        $mop   = $mop_map[strtolower(trim($r['paymongo_method'] ?: ($r['payment_method'] ?? '')))] ?? 'Cash';
        $order_id = (int)$r['order_id']; $slip = $r['slip_number'] ?? '';
        $row_order = $ss_resolve_cluster_row_order($order_id, $slip);
        $ro = $row_order ?? 0; $zero = 0.0; $sid = (int)$r['service_id']; $sess = (int)$r['sess_id'];
        $client = $r['customer_name'] ?? ''; $stylist = $r['therapist_name'] ?? '';
        $ins->bind_param("sisssssisiddddddddddssii",
            $report_date, $ro, $time_in, $time_out, $slip, $client,
            $svc, $sid, $stylist, $tid,
            $reg, $promo, $celeb,
            $zero, $b['comm_30'], $b['comm_20'], $b['comm_15'], $b['comm_25'], $zero,
            $net, $mop, $remarks, $order_id, $sess);
        $ins->execute();
        if ($row_order === null) {
            $new_id = (int)$conn->insert_id;
            $conn->query("UPDATE daily_report_spreadsheet_rows SET row_order = $new_id WHERE id = $new_id");
        }
    }
    $ins->close();
})();

// ── AUTO-IMPORT: Extra services → spreadsheet rows (one row per extra service) ─
(function() use ($conn, $report_date, $ss_resolve_cluster_row_order) {
    // Fetch paid extra services for completed appointments on this date
    $esq = $conn->prepare("
        SELECT
            es.id                AS extra_id,
            es.appointment_id,
            es.service_id,
            es.therapist_id,
            es.charged_price,
            es.commission,
            es.payment_method,
            es.person_label,
            COALESCE(s.name, '[Deleted Service]') AS service_name,
            s.price              AS regular_price,
            t.full_name          AS therapist_name,
            o.id                 AS order_id,
            o.customer_name,
            o.slip_number,
            a.appointment_date
        FROM appointment_extra_services es
        JOIN appointments a ON a.id = es.appointment_id
        LEFT JOIN services  s ON s.id = es.service_id
        LEFT JOIN therapists t ON t.id = es.therapist_id
        LEFT JOIN order_items oi ON oi.id = a.order_item_id
        LEFT JOIN orders o ON o.id = oi.order_id
        WHERE DATE(a.appointment_date) = ?
          AND a.status = 'completed'
          AND es.payment_status = 'paid'
          AND es.is_upgrade_topup = 0
        ORDER BY a.appointment_date ASC, es.id ASC
    ");
    $esq->bind_param("s", $report_date); $esq->execute();
    $imp_extras = $esq->get_result()->fetch_all(MYSQLI_ASSOC); $esq->close();
    if (empty($imp_extras)) goto skip_extra_import;

    // Collect already-imported extra service IDs
    $eeq = $conn->prepare("SELECT source_extra_service_id FROM daily_report_spreadsheet_rows WHERE report_date=? AND source_extra_service_id IS NOT NULL");
    $eeq->bind_param("s", $report_date); $eeq->execute();
    $already_extra = array_flip(array_column($eeq->get_result()->fetch_all(MYSQLI_ASSOC), 'source_extra_service_id'));
    $eeq->close();

    $mop_map2 = [
        'cash'   => 'Cash',   'gcash'  => 'GCash', 'maya'   => 'Maya',
        'card'   => 'Card',   'swiper' => 'Swiper', 'qr_ph'  => 'QR PH',
        'qrph'   => 'QR PH',  'online' => 'GCash',
    ];

    $eins = $conn->prepare("
        INSERT INTO daily_report_spreadsheet_rows
            (report_date, row_order, time_in, time_out, slip_no, client_name,
             service_name, service_id, stylist, therapist_id,
             regular_price, promo_price, celeb_10,
             disc_20_pwd, comm_30, comm_20, comm_15, comm_25, disc_50_staff,
             net_sales, mode_of_payment, remarks, is_refund, created_by_name,
             source_extra_service_id, order_id)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
    ");

    foreach ($imp_extras as $ex) {
        $extra_id = (int)$ex['extra_id'];
        if (isset($already_extra[$extra_id])) continue;

        $time_in       = date('h:i A', strtotime($ex['appointment_date']));
        $service_id    = (int)$ex['service_id'];
        $therapist_id  = (int)($ex['therapist_id'] ?? 0);
        $regular_price = (float)($ex['regular_price'] ?? 0);
        $promo_price   = (float)($ex['charged_price'] ?? 0);
        // Added at a lower price (promo, or free/complimentary): Regular Price,
        // summed into POS READING, is what it was sold for.
        if ($promo_price < $regular_price) $regular_price = $promo_price;
        $total_comm    = (float)($ex['commission'] ?? 0);
        // Route commission to the column(s) matching the therapist's actual
        // rate(s) -- package-aware, see route_commission_to_buckets().
        $_ebuckets = route_commission_to_buckets($conn, $service_id, $therapist_id, $total_comm);
        $comm_30 = $_ebuckets['comm_30']; $comm_20 = $_ebuckets['comm_20'];
        $comm_15 = $_ebuckets['comm_15']; $comm_25 = $_ebuckets['comm_25'];
        $net_sales     = $promo_price - $total_comm;
        $raw_mop       = strtolower(trim($ex['payment_method'] ?? ''));
        $mode_of_pay   = $mop_map2[$raw_mop] ?? 'Cash';
        $slip_no       = $ex['slip_number']   ?? '';
        $client_name   = $ex['customer_name'] ?? '';
        $svc_name      = $ex['service_name']  ?? '';
        $stylist       = $ex['therapist_name'] ?? '';
        $remarks       = $ex['person_label']  ?? '';
        $order_id      = (int)($ex['order_id'] ?? 0);
        // Joins the same order/slip cluster its parent appointment's main row
        // (or an earlier sibling) already established, so this always sorts
        // within that group — see $ss_resolve_cluster_row_order above.
        $row_order = $ss_resolve_cluster_row_order($order_id, $slip_no);
        $celeb_10 = 0.0; $disc_20_pwd = 0.0; $disc_50_staff = 0.0;
        $is_refund = 0; $created_by = 'import'; $time_out = '';
        $row_order_insert = $row_order ?? 0;

        $eins->bind_param("sisssssisiddddddddddssisii",
            $report_date, $row_order_insert, $time_in, $time_out, $slip_no, $client_name,
            $svc_name, $service_id, $stylist, $therapist_id,
            $regular_price, $promo_price, $celeb_10,
            $disc_20_pwd, $comm_30, $comm_20, $comm_15, $comm_25, $disc_50_staff,
            $net_sales, $mode_of_pay, $remarks, $is_refund, $created_by,
            $extra_id, $order_id);
        $eins->execute();
        if ($row_order === null) {
            $new_id = $conn->insert_id;
            $conn->query("UPDATE daily_report_spreadsheet_rows SET row_order = $new_id WHERE id = $new_id");
        }
    }
    $eins->close();
    skip_extra_import:;
})();

require_once __DIR__ . '/_daily_report_data.php';

// ─────────────────────────────────────────────────────────────────────────────
// PAGE
// ─────────────────────────────────────────────────────────────────────────────
$page_title  = 'Daily Report';
$page_icon   = '';
$active_page = 'daily_report';
require_once 'admin_header.php';

$locked = !empty($rpt['is_locked']);
if (!$LOCK_FEATURE_ENABLED) $locked = false;
?>
<?php if (!empty($msg)): ?>
<div class="alert alert-<?php echo $msg_type; ?>" style="margin-bottom:1rem;"><?php echo $msg; ?></div>
<?php endif; ?>

<!-- ── DATE PICKER + LOCK STATUS ──────────────────────────────────────────── -->
<div style="display:flex;align-items:center;gap:1rem;margin-bottom:1.25rem;flex-wrap:wrap;">
    <form method="GET" style="display:flex;align-items:center;gap:0.5rem;">
        <input type="hidden" name="tab" value="<?php echo htmlspecialchars($active_tab); ?>">
        <label style="font-size:0.82rem;font-weight:600;color:var(--brown);">Report Date:</label>
        <input type="date" name="date" value="<?php echo $report_date; ?>"
               style="padding:0.4rem 0.65rem;border:1px solid var(--border2);border-radius:7px;
                      background:var(--bg3);color:var(--brown);font-size:0.85rem;">
        <button type="submit" class="btn btn-secondary btn-sm">Go</button>
    </form>

    <?php if ($locked): ?>
    <span style="background:#d4edda;color:#155724;padding:0.3rem 0.85rem;border-radius:20px;
                 font-size:0.78rem;font-weight:700;">Locked — <?php echo date('M d, Y h:i A', strtotime($rpt['locked_at'])); ?></span>
    <?php if (is_full_access()): ?>
    <a href="daily_report.php?date=<?php echo $report_date; ?>&tab=<?php echo $active_tab; ?>&lock=0"
       class="btn btn-secondary btn-sm"
       onclick="var _h=this.href;event.preventDefault();uiConfirm('Unlock this report?').then(ok=>{if(ok)window.location.href=_h;})">Unlock</a>
    <?php endif; ?>
    <?php elseif ($rpt): ?>
    <form method="POST" id="submit-report-form" style="display:inline;">
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="submit_report">
        <button type="button" class="btn btn-primary btn-sm"
                onclick="var _sb=this;uiConfirm('Submit and lock this report? It will become read-only.').then(ok=>{if(ok){_sb.disabled=true;_sb.textContent='Submitting…';document.getElementById('submit-report-form').submit();}})">Submit Daily Report</button>
    </form>
    <?php endif; ?>

    <div style="display:flex;gap:0.5rem;margin-left:auto;">
        <a href="export_daily_report.php?date=<?php echo $report_date; ?>"
           class="btn btn-secondary btn-sm">Export Excel</a>
    </div>
</div>

<!-- ── TAB NAV ────────────────────────────────────────────────────────────── -->
<div style="display:flex;gap:0.4rem;margin-bottom:1.5rem;border-bottom:2px solid var(--border2);
            padding-bottom:0;flex-wrap:wrap;">
    <?php
    $tabs = [
        'log'         => 'Service Log',
        'influencer'  => 'Influencer',
        'summary'     => 'Cash & Summary',
        'expenses'    => 'Expenses',
        'gc'          => 'GC & Unpaids',
        'products'    => 'Products Sold',
        'spreadsheet' => 'Spreadsheet',
        'analysis'    => 'Analysis (Internal)',
    ];
    foreach ($tabs as $tk => $tl):
        $is_a = $active_tab === $tk;
    ?>
    <a href="daily_report.php?date=<?php echo $report_date; ?>&tab=<?php echo $tk; ?>"
       style="padding:0.55rem 1rem;font-size:0.82rem;font-weight:700;text-decoration:none;
              border-radius:8px 8px 0 0;border:2px solid var(--border2);border-bottom:none;
              background:<?php echo $is_a ? 'var(--brown)' : 'var(--bg3)'; ?>;
              color:<?php echo $is_a ? '#fff' : 'var(--brown)'; ?>;
              margin-bottom:-2px;">
        <?php echo $tl; ?>
    </a>
    <?php endforeach; ?>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     TAB: SERVICE LOG
══════════════════════════════════════════════════════════════════════════ -->
<?php if ($active_tab === 'log'): ?>

<div style="display:grid;grid-template-columns:1fr 260px;gap:1.25rem;align-items:start;">

    <!-- Service transactions table -->
    <div class="panel">
        <div class="panel-header">
            <span class="panel-title">Sales Services — <?php echo date('F d, Y', strtotime($report_date)); ?></span>
            <span style="font-size:0.75rem;color:var(--gray);"><?php echo count($service_rows); ?> transactions</span>
        </div>
        <div class="table-wrap" style="border:none;border-radius:0;overflow-x:auto;">
        <?php
        // ── Per-row commission-tier & totals accumulators ─────────────────────
        $t_reg=$t_promo=$t_celeb=$t_dpwd=$t_c30=$t_c20=$t_c15=$t_c25=$t_d50=$t_net=0;
        ?>
            <table style="min-width:1900px;font-size:0.78rem;">
                <thead>
                    <tr>
                        <th style="width:68px;">Time In</th>
                        <th style="width:68px;">Time Out</th>
                        <th style="width:85px;">Service Slip No.</th>
                        <th>Client Name</th>
                        <th>Services</th>
                        <th>Stylist</th>
                        <th style="text-align:right;">Regular<br>Price</th>
                        <th style="text-align:right;">Promo<br>Price</th>
                        <th style="text-align:right;">Celeb</th>
                        <th style="text-align:right;">Disc 20%<br>(PWD/SNR)</th>
                        <th style="text-align:right;">30%<br>Commission Fee</th>
                        <th style="text-align:right;">20%<br>Commission Fee</th>
                        <th style="text-align:right;">15%<br>Commission Fee</th>
                        <th style="text-align:right;">25%<br>Commission Fee</th>
                        <th style="text-align:right;"><?php echo STAFF_DISCOUNT_PCT; ?>% Disc.<br>for Staff</th>
                        <th style="text-align:right;">Net Sales</th>
                        <th style="text-align:center;">Mode of<br>Payment</th>
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($service_rows)): ?>
                <tr><td colspan="18" style="text-align:center;color:var(--gray);padding:2rem;">
                    No service transactions for <?php echo date('M d, Y', strtotime($report_date)); ?>.
                </td></tr>
                <?php else:
                $prev_order = null;
                foreach ($service_rows as $row):
                    $is_same_order = $prev_order === $row['order_id'];
                    // Time In / Time Out
                    $ts_in    = strtotime($row['appointment_date']);
                    $time_in  = date('h:i A', $ts_in);
                    $time_out = date('h:i A', $ts_in + ((int)($row['duration_minutes'] ?? 0)) * 60);
                    // Commission tier from the therapist's actual configured rate
                    // for this service (therapist_commission) -- NOT rate_type,
                    // which is the customer's pricing tier and unrelated to what
                    // percent the therapist is paid. Package-aware: splits across
                    // each component's own rate (see route_commission_to_buckets()).
                    $_row_tid = (int)($row['sr_therapist_id'] ?? 0);
                    $_total_comm = (float)$row['total_commission'];
                    $_row_buckets = route_commission_to_buckets($conn, (int)$row['service_id'], $_row_tid, $_total_comm);
                    $c30 = $_row_buckets['comm_30']; $c20 = $_row_buckets['comm_20'];
                    $c15 = $_row_buckets['comm_15']; $c25 = $_row_buckets['comm_25'];
                    // Discount columns
                    // Booking-time or completion-time (given at Check in / Complete).
                    $disc_pwd  = (in_array($row['discount_type'], ['senior','pwd']) ? (float)$row['discount_amount'] : 0)
                               + (in_array($row['completion_discount_type'] ?? '', ['senior','pwd']) ? (float)$row['completion_discount_amount'] : 0);
                    $disc_50   = (($row['discount_type'] === 'employee') ? (float)$row['discount_amount'] : 0)
                               + ((($row['completion_discount_type'] ?? '') === 'employee') ? (float)$row['completion_discount_amount'] : 0);
                    // Celebration discount can come from booking-time OR completion-time
                    // discount fields -- appointments.celebration_discount is never populated.
                    $disc_celeb = 0.0;
                    if (($row['discount_type'] ?? '') === 'celebration') $disc_celeb += (float)$row['discount_amount'];
                    if (($row['completion_discount_type'] ?? '') === 'celebration') $disc_celeb += (float)$row['completion_discount_amount'];
                    $net       = (float)$row['charged_price'] - (float)$row['total_commission'];
                    // "Promo Price" shows the service's actual defined promo price
                    // (falls back to regular price when none is set), not what the
                    // customer was actually charged -- see $net above for that.
                    $_sd_promo   = (float)($row['sd_promo_price'] ?? 0);
                    $_true_promo = $_sd_promo > 0 ? $_sd_promo : (float)$row['regular_price'];
                    // Accumulate totals
                    $t_reg   += (float)$row['regular_price'];
                    $t_promo += $_true_promo;
                    $t_celeb += $disc_celeb;
                    $t_dpwd  += $disc_pwd; $t_c30 += $c30; $t_c20 += $c20; $t_c15 += $c15; $t_c25 += $c25;
                    $t_d50   += $disc_50;  $t_net += $net;
                    // Payment display
                    $display_pm = !empty($row['paymongo_method']) ? $row['paymongo_method'] : ($row['payment_method'] ?? 'cash');
                    if (($row['payment_status'] ?? '') === 'unpaid') $display_pm = 'unpaid'; // charged to account
                    $status_color = match($row['appt_status']) {
                        'completed' => '#198754', 'approved', 'assigned' => '#0070f3',
                        'cancelled', 'declined'  => '#dc3545', default   => '#f59e0b'
                    };
                    $prev_order = $row['order_id'];
                ?>
                <tr style="<?php echo $is_same_order ? 'background:rgba(200,164,107,0.06);' : ''; ?>">
                    <td style="white-space:nowrap;"><?php echo $time_in; ?></td>
                    <td style="white-space:nowrap;"><?php echo $time_out; ?></td>
                    <td style="font-family:monospace;font-weight:600;color:var(--gold);">
                        <?php echo $is_same_order ? '' : htmlspecialchars($row['slip_number'] ?? '—'); ?>
                    </td>
                    <td style="font-weight:<?php echo $is_same_order ? '400' : '600'; ?>;white-space:nowrap;">
                        <?php echo $is_same_order ? '<span style="color:var(--gray);">↳ same</span>' : htmlspecialchars($row['customer_name']); ?>
                    </td>
                    <td><?php echo htmlspecialchars($row['service_name']); ?>
                        <?php if (!empty($row['voucher_label'])): ?><br><span style="font-size:0.66rem;font-weight:700;background:var(--gold-dim,#FDF3E0);color:var(--brown-md,#6B4C30);padding:1px 6px;border-radius:8px;">Voucher: <?php echo htmlspecialchars($row['voucher_label']); ?></span><?php endif; ?>
                        <?php if (service_is_medical($conn, (int)$row['service_id'])): ?><br><span style="display:inline-block;font-size:0.62rem;font-weight:700;background:rgba(13,110,253,0.1);color:#0d6efd;padding:1px 6px;border-radius:8px;margin-top:2px;white-space:nowrap;" title="Done by a doctor. Commission is handled by accounting, so it is left blank here and Net Sales is the full price.">Doctor · commission by accounting</span><?php endif; ?>
                    </td>
                    <td style="color:var(--gray);white-space:nowrap;"><?php echo htmlspecialchars($row['therapists'] ?? '—'); ?></td>
                    <td style="text-align:right;color:var(--gray);">₱<?php echo number_format($row['regular_price'], 2); ?></td>
                    <td style="text-align:right;font-weight:700;color:var(--brown);">₱<?php echo number_format($_true_promo, 2); ?></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $disc_celeb > 0 ? '₱'.number_format($disc_celeb, 2) : '—'; ?></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $disc_pwd > 0 ? '₱'.number_format($disc_pwd, 2) : '—'; ?></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $c30 > 0 ? '₱'.number_format($c30, 2) : '—'; ?></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $c20 > 0 ? '₱'.number_format($c20, 2) : '—'; ?></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $c15 > 0 ? '₱'.number_format($c15, 2) : '—'; ?></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $c25 > 0 ? '₱'.number_format($c25, 2) : '—'; ?></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $disc_50 > 0 ? '₱'.number_format($disc_50, 2) : '—'; ?></td>
                    <td style="text-align:right;font-weight:700;color:#198754;">₱<?php echo number_format($net, 2); ?></td>
                    <td style="text-align:center;"><?php echo strtoupper($display_pm); ?></td>
                    <td style="color:var(--gray);">
                        <span style="color:<?php echo $status_color; ?>;font-weight:600;"><?php echo ucfirst($row['appt_status']); ?></span>
                        · <?php echo strtoupper($row['rate_type']); ?>
                    </td>
                </tr>
                <?php if (!empty($addons_by_appt[$row['appt_id']])): ?>
                <?php foreach ($addons_by_appt[$row['appt_id']] as $addon):
                    // Same fix as the main row above: route by the therapist's actual
                    // configured rate, not rate_type (the customer's pricing tier).
                    // Package-aware, see route_commission_to_buckets().
                    $a_buckets = route_commission_to_buckets($conn, (int)$addon['service_id'], (int)($addon['therapist_id'] ?? 0), (float)$addon['commission']);
                    $a_c30 = $a_buckets['comm_30']; $a_c20 = $a_buckets['comm_20'];
                    $a_c15 = $a_buckets['comm_15']; $a_c25 = $a_buckets['comm_25'];
                    $a_net  = (float)$addon['charged_price'] - (float)$addon['commission'];
                    $t_promo += (float)$addon['charged_price'];
                    $t_c30 += $a_c30; $t_c20 += $a_c20; $t_c15 += $a_c15; $t_c25 += $a_c25; $t_net += $a_net;
                    $a_pm = $addon['payment_method'] ?? 'cash';
                ?>
                <tr style="background:rgba(200,164,107,0.04);border-left:3px solid var(--gold);">
                    <td colspan="2" style="text-align:center;color:var(--gray);font-size:0.72rem;">add-on</td>
                    <td></td>
                    <td style="color:var(--gray);">↳ add-on</td>
                    <td style="color:var(--brown);">
                        <?php echo htmlspecialchars($addon['service_name']); ?>
                        <span style="font-size:0.7rem;color:var(--gray);"> · <?php echo htmlspecialchars($addon['person_label']); ?></span>
                    </td>
                    <td style="color:var(--gray);"><?php echo htmlspecialchars($addon['therapist_name'] ?? '—'); ?></td>
                    <td></td>
                    <td style="text-align:right;font-weight:700;color:var(--brown);">₱<?php echo number_format($addon['charged_price'], 2); ?></td>
                    <td></td>
                    <td></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $a_c30>0?'₱'.number_format($a_c30,2):'—'; ?></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $a_c20>0?'₱'.number_format($a_c20,2):'—'; ?></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $a_c15>0?'₱'.number_format($a_c15,2):'—'; ?></td>
                    <td style="text-align:right;color:var(--rust);"><?php echo $a_c25>0?'₱'.number_format($a_c25,2):'—'; ?></td>
                    <td></td>
                    <td style="text-align:right;font-weight:700;color:#198754;">₱<?php echo number_format($a_net, 2); ?></td>
                    <td style="text-align:center;"><?php echo strtoupper($a_pm); ?></td>
                    <td style="color:var(--gray);font-size:0.72rem;">ADD-ON</td>
                </tr>
                <?php endforeach; endif; ?>
                <?php endforeach; endif; ?>
                </tbody>
                <tfoot>
                    <tr style="background:var(--bg3);font-weight:700;border-top:2px solid var(--border2);">
                        <td colspan="6" style="text-align:right;font-size:0.8rem;padding-right:0.5rem;">TOTALS →</td>
                        <td style="text-align:right;">₱<?php echo number_format($t_reg, 2); ?></td>
                        <td style="text-align:right;color:var(--brown);">₱<?php echo number_format($t_promo, 2); ?></td>
                        <td style="text-align:right;color:var(--rust);"><?php echo $t_celeb>0?'₱'.number_format($t_celeb,2):'—'; ?></td>
                        <td style="text-align:right;color:var(--rust);"><?php echo $t_dpwd>0?'₱'.number_format($t_dpwd,2):'—'; ?></td>
                        <td style="text-align:right;color:var(--rust);"><?php echo $t_c30>0?'₱'.number_format($t_c30,2):'—'; ?></td>
                        <td style="text-align:right;color:var(--rust);"><?php echo $t_c20>0?'₱'.number_format($t_c20,2):'—'; ?></td>
                        <td style="text-align:right;color:var(--rust);"><?php echo $t_c15>0?'₱'.number_format($t_c15,2):'—'; ?></td>
                        <td style="text-align:right;color:var(--rust);"><?php echo $t_c25>0?'₱'.number_format($t_c25,2):'—'; ?></td>
                        <td style="text-align:right;color:var(--rust);"><?php echo $t_d50>0?'₱'.number_format($t_d50,2):'—'; ?></td>
                        <td style="text-align:right;color:#198754;">₱<?php echo number_format($t_net, 2); ?></td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <!-- Report header sidebar -->
    <div>
        <div class="panel">
            <div class="panel-header"><span class="panel-title">Report Header</span></div>
            <div class="panel-body" style="padding:1rem;">
                <form method="POST">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="save_header" value="1">
                    <div style="margin-bottom:0.65rem;">
                        <label style="font-size:0.75rem;font-weight:600;color:var(--brown);display:block;margin-bottom:3px;">Opening Cashier</label>
                        <input type="text" name="opening_cashier"
                               value="<?php echo htmlspecialchars($rpt['opening_cashier'] ?? ''); ?>"
                               placeholder="Name" <?php echo $locked ? 'disabled' : ''; ?>
                               style="width:100%;padding:0.45rem 0.65rem;border:1px solid var(--border2);
                                      border-radius:7px;background:var(--bg3);color:var(--brown);
                                      font-size:0.85rem;box-sizing:border-box;">
                    </div>
                    <div style="margin-bottom:0.65rem;">
                        <label style="font-size:0.75rem;font-weight:600;color:var(--brown);display:block;margin-bottom:3px;">Closing Cashier</label>
                        <input type="text" name="closing_cashier"
                               value="<?php echo htmlspecialchars($rpt['closing_cashier'] ?? ''); ?>"
                               placeholder="Name" <?php echo $locked ? 'disabled' : ''; ?>
                               style="width:100%;padding:0.45rem 0.65rem;border:1px solid var(--border2);
                                      border-radius:7px;background:var(--bg3);color:var(--brown);
                                      font-size:0.85rem;box-sizing:border-box;">
                    </div>
                    <div style="margin-bottom:0.65rem;">
                        <label style="font-size:0.75rem;font-weight:600;color:var(--brown);display:block;margin-bottom:3px;">POS Machine Reading (₱)</label>
                        <input type="number" name="pos_reading" step="0.01" min="0"
                               value="<?php echo floatval($rpt['pos_reading'] ?? 0); ?>"
                               <?php echo $locked ? 'disabled' : ''; ?>
                               style="width:100%;padding:0.45rem 0.65rem;border:1px solid var(--border2);
                                      border-radius:7px;background:var(--bg3);color:var(--brown);
                                      font-size:0.85rem;box-sizing:border-box;">
                        <?php if (isset($pos_reading_computed)): ?>
                        <div style="font-size:0.7rem;color:<?php echo abs($pos_variance ?? 0) > 0.01 ? '#dc3545' : 'var(--gray)'; ?>;margin-top:2px;">
                            Computed: ₱<?php echo number_format($pos_reading_computed, 2); ?>
                            <?php if (abs($pos_variance ?? 0) > 0.01): ?>
                            — Variance: <?php echo ($pos_variance > 0 ? '+' : ''); ?>₱<?php echo number_format($pos_variance, 2); ?>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div style="margin-bottom:0.65rem;">
                        <label style="font-size:0.75rem;font-weight:600;color:var(--brown);display:block;margin-bottom:3px;">Non-Cash Advance (DP)</label>
                        <div style="background:var(--bg2);border:1px solid var(--border2);border-radius:7px;padding:0.45rem 0.65rem;font-size:0.82rem;">
                            <?php
                            $dp_display = [
                                'GCash'  => $gcash_dp_total,
                                'Maya'   => $maya_dp_total,
                                'Card'   => $card_dp_total,
                                'QR Ph'  => $qrph_dp_total,
                            ];
                            $any_noncash_dp = false;
                            foreach ($dp_display as $_lbl => $_val):
                                if ($_val <= 0) continue;
                                $any_noncash_dp = true;
                            ?>
                            <div style="display:flex;justify-content:space-between;margin-bottom:0.15rem;">
                                <span style="color:var(--gray);"><?php echo $_lbl; ?> (DP)</span>
                                <span style="color:var(--rust);font-weight:600;">−₱<?php echo number_format($_val, 2); ?></span>
                            </div>
                            <?php endforeach; ?>
                            <?php if (!$any_noncash_dp): ?>
                            <span style="color:var(--gray);font-style:italic;font-size:0.78rem;">None today</span>
                            <?php endif; ?>
                            <?php if ($noncash_dp_total > 0): ?>
                            <div style="border-top:1px solid var(--border2);margin-top:0.3rem;padding-top:0.3rem;display:flex;justify-content:space-between;">
                                <span style="font-weight:700;color:var(--brown);">Total DP deducted</span>
                                <span style="color:var(--rust);font-weight:700;">−₱<?php echo number_format($noncash_dp_total, 2); ?></span>
                            </div>
                            <?php endif; ?>
                        </div>
                        <div style="font-size:0.7rem;color:var(--gray);margin-top:2px;">
                            Auto-calculated from today's advance payments — GCash, Maya, Card, and QRPH are deducted from Net Cash; Cash advances are not.
                        </div>
                    </div>
                    <div style="margin-bottom:0.65rem;">
                        <label style="font-size:0.75rem;font-weight:600;color:var(--brown);display:block;margin-bottom:3px;">Cash on Hand / COH (₱)</label>
                        <input type="number" name="cash_on_hand" id="coh-input" step="0.01" min="0"
                               value="<?php echo $denom_total; ?>"
                               readonly
                               style="width:100%;padding:0.45rem 0.65rem;border:1px solid var(--border2);
                                      border-radius:7px;background:var(--bg2);color:var(--brown);
                                      font-size:0.85rem;box-sizing:border-box;cursor:not-allowed;opacity:0.75;">
                        <div style="font-size:0.7rem;color:var(--gray);margin-top:2px;">
                            Auto-calculated from denomination count — update the Denomination Breakdown to change this.
                        </div>
                    </div>
                    <div style="margin-bottom:0.75rem;">
                        <label style="font-size:0.75rem;font-weight:600;color:var(--brown);display:block;margin-bottom:3px;">Notes</label>
                        <textarea name="notes" rows="2" <?php echo $locked ? 'disabled' : ''; ?>
                                  style="width:100%;padding:0.45rem 0.65rem;border:1px solid var(--border2);
                                         border-radius:7px;background:var(--bg3);color:var(--brown);
                                         font-size:0.82rem;box-sizing:border-box;resize:vertical;"
                                  placeholder="Optional notes..."><?php echo htmlspecialchars($rpt['notes'] ?? ''); ?></textarea>
                    </div>
                    <?php if (!$locked): ?>
                    <button type="submit" class="btn btn-primary" style="width:100%;font-size:0.82rem;">Save Header</button>
                    <?php endif; ?>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     TAB: INFLUENCER / MARKETING
══════════════════════════════════════════════════════════════════════════ -->
<?php elseif ($active_tab === 'influencer'): ?>

<div class="panel">
    <div class="panel-header">
        <span class="panel-title">Sales Services — Influencer / Marketing</span>
        <span style="font-size:0.75rem;color:var(--gray);"><?php echo count($influencer_rows); ?> transactions</span>
    </div>
    <div class="table-wrap" style="border:none;border-radius:0;overflow-x:auto;">
        <table style="min-width:700px;">
            <thead>
                <tr>
                    <th>Slip No.</th>
                    <th>Client Name</th>
                    <th>Service</th>
                    <th>Therapist</th>
                    <th style="text-align:right;">Regular Price</th>
                    <th style="text-align:right;">Comp. (At Cost)</th>
                    <th style="text-align:right;">Commission Fee</th>
                    <th style="text-align:right;">Total Mktg Exp.</th>
                    <th>Remarks</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($influencer_rows)): ?>
            <tr><td colspan="9" style="text-align:center;color:var(--gray);padding:2rem;">
                No influencer/marketing transactions for <?php echo date('M d, Y', strtotime($report_date)); ?>.
            </td></tr>
            <?php else: foreach ($influencer_rows as $row): ?>
            <tr>
                <td style="font-family:monospace;font-size:0.82rem;font-weight:600;color:var(--gold);">
                    <?php echo htmlspecialchars($row['slip_number'] ?? '—'); ?>
                </td>
                <td style="font-weight:600;"><?php echo htmlspecialchars($row['customer_name']); ?></td>
                <td style="font-size:0.85rem;"><?php echo htmlspecialchars($row['service_name']); ?></td>
                <td style="font-size:0.82rem;color:var(--gray);"><?php echo htmlspecialchars($row['therapists'] ?? '—'); ?></td>
                <td style="text-align:right;font-size:0.82rem;color:var(--gray);">₱<?php echo number_format(floatval($row['regular_price'] ?? 0),2); ?></td>
                <td style="text-align:right;font-size:0.82rem;">₱<?php echo number_format(floatval($row['at_cost']??0),2); ?></td>
                <td style="text-align:right;color:var(--rust);">₱<?php echo number_format(floatval($row['commission']??0),2); ?></td>
                <td style="text-align:right;font-weight:700;color:var(--rust);">₱<?php echo number_format(floatval($row['at_cost']??0)+floatval($row['commission']??0),2); ?></td>
                <td style="font-size:0.78rem;background:rgba(201,106,44,0.08);color:var(--rust);font-weight:600;">INFLUENCER</td>
            </tr>
            <?php endforeach; endif; ?>
            </tbody>
            <tfoot>
                <tr style="background:var(--bg3);font-weight:700;border-top:2px solid var(--border2);">
                    <td colspan="4" style="text-align:right;font-size:0.82rem;padding-right:0.5rem;">Totals →</td>
                    <td style="text-align:right;color:var(--gray);">₱<?php echo number_format(array_sum(array_column($influencer_rows,'regular_price')),2); ?></td>
                    <td style="text-align:right;">₱<?php echo number_format($influencer_at_cost_total,2); ?></td>
                    <td style="text-align:right;color:var(--rust);">₱<?php echo number_format(array_sum(array_column($influencer_rows,'commission')),2); ?></td>
                    <td style="text-align:right;color:var(--rust);">₱<?php echo number_format($mktg_expense,2); ?></td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     TAB: CASH & SUMMARY
══════════════════════════════════════════════════════════════════════════ -->
<?php elseif ($active_tab === 'summary'): ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5rem;align-items:start;grid-auto-flow:row dense;">

    <!-- Cash Denomination Breakdown (Opening + Closing) -->
    <div class="panel" style="grid-column:1/-1;">
        <div class="panel-header"><span class="panel-title">Cash Denomination Breakdown</span></div>
        <div class="panel-body" style="padding:1rem;">
            <form method="POST">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="save_denoms" value="1">
                <div style="display:grid;grid-template-columns:1fr;gap:1.5rem;">

                    <!-- Closing Count -->
                    <div>
                        <div style="font-size:0.78rem;font-weight:700;color:var(--brown);margin-bottom:0.5rem;padding-bottom:0.3rem;border-bottom:2px solid var(--border2);">Closing Count</div>
                        <table style="width:100%;border-collapse:collapse;">
                            <thead>
                                <tr>
                                    <th style="text-align:left;padding:0.4rem 0.5rem;font-size:0.78rem;color:var(--gray);border-bottom:1px solid var(--border2);">Denomination</th>
                                    <th style="text-align:center;padding:0.4rem 0.5rem;font-size:0.78rem;color:var(--gray);border-bottom:1px solid var(--border2);">Qty</th>
                                    <th style="text-align:right;padding:0.4rem 0.5rem;font-size:0.78rem;color:var(--gray);border-bottom:1px solid var(--border2);">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($denom_list as $d):
                                $c_qty = intval($denoms_closing[denom_key($d)]['quantity'] ?? 0);
                                $c_tot = floatval($denoms_closing[denom_key($d)]['total']   ?? 0);
                            ?>
                            <tr style="border-bottom:1px solid var(--border2);">
                                <td style="padding:0.35rem 0.5rem;font-weight:600;color:var(--brown);">₱<?php echo number_format($d, $d < 1 ? 2 : 0); ?></td>
                                <td style="padding:0.35rem 0.5rem;text-align:center;">
                                    <input type="number" name="closing_denom_<?php echo $d; ?>"
                                           value="<?php echo $c_qty; ?>" min="0"
                                           <?php echo $locked ? 'disabled' : ''; ?>
                                           oninput="updateDenomTotal(this, <?php echo $d; ?>, 'closing')"
                                           style="width:70px;padding:0.3rem;border:1px solid var(--border2);
                                                  border-radius:6px;background:var(--bg3);color:var(--brown);
                                                  font-size:0.85rem;text-align:center;">
                                </td>
                                <td id="closing-denom-total-<?php echo $d; ?>" style="padding:0.35rem 0.5rem;text-align:right;font-family:monospace;font-size:0.85rem;color:var(--brown);">
                                    ₱<?php echo number_format($c_tot,2); ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr style="background:var(--bg3);border-top:2px solid var(--border2);">
                                    <td colspan="2" style="padding:0.5rem;font-weight:700;font-size:0.9rem;color:var(--brown);">TOTAL</td>
                                    <td id="closing-grand-total" style="padding:0.5rem;text-align:right;font-weight:700;font-size:0.9rem;color:var(--gold);">
                                        ₱<?php echo number_format($closing_denom_total,2); ?>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                </div>
                <?php if (!$locked): ?>
                <button type="submit" class="btn btn-primary" style="width:100%;margin-top:0.75rem;font-size:0.82rem;">Save Denominations</button>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <!-- Card Terminal Check -->
    <div class="panel">
        <div class="panel-header"><span class="panel-title">Card Terminal Check</span></div>
        <div class="panel-body" style="padding:1rem;display:flex;flex-direction:column;gap:0.6rem;">
            <div style="font-size:0.75rem;color:var(--gray);">Type the total on the card machine's settlement slip. It is compared with everything recorded as Card / Swiper / QR today (sales, down payments and collected unpaids).</div>
            <div style="display:flex;justify-content:space-between;font-size:0.85rem;">
                <span style="font-weight:600;color:var(--brown);">Card machine in the system</span>
                <span style="font-family:monospace;font-weight:700;color:var(--brown);">₱<?php echo number_format($card_machine_system,2); ?></span>
            </div>
            <form method="POST" style="display:flex;gap:0.5rem;align-items:flex-end;flex-wrap:wrap;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="save_card_slip" value="1">
                <div style="flex:1;min-width:140px;">
                    <label style="font-size:0.72rem;color:var(--gray);display:block;margin-bottom:2px;">Settlement slip total (₱)</label>
                    <input type="number" name="card_slip_total" step="0.01" min="0" inputmode="decimal"
                           value="<?php echo $card_slip_total === null ? '' : number_format($card_slip_total,2,'.',''); ?>"
                           <?php echo $locked ? 'disabled' : ''; ?>
                           style="width:100%;padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:var(--bg3);font-size:0.85rem;color:var(--brown);box-sizing:border-box;">
                </div>
                <?php if (!$locked): ?><button type="submit" class="btn btn-primary btn-sm">Check</button><?php endif; ?>
            </form>
            <?php if ($card_slip_total === null): ?>
            <div style="padding:0.55rem 0.75rem;border-radius:8px;background:var(--bg3);color:var(--gray);font-size:0.8rem;">No slip total entered yet.</div>
            <?php elseif (abs($card_slip_diff) < 0.005): ?>
            <div style="padding:0.55rem 0.75rem;border-radius:8px;background:#DDF1E6;color:#198754;font-weight:700;font-size:0.82rem;">✓ The card machine and the system match.</div>
            <?php else: ?>
            <div style="padding:0.55rem 0.75rem;border-radius:8px;background:#FBE3E0;color:#A3261B;font-weight:700;font-size:0.82rem;">
                The slip is <?php echo $card_slip_diff > 0 ? 'higher' : 'lower'; ?> by ₱<?php echo number_format(abs($card_slip_diff),2); ?>.
                Look for a card payment recorded as Cash, or a cash payment recorded as Card.
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Upcoming Paid Appointments (paid today, future service date) -->
    <?php if (!empty($upcoming_paid)): ?>
    <div class="panel">
        <div class="panel-header">
            <span class="panel-title">Upcoming Paid (paid today, future service)</span>
            <span style="background:#0070f3;color:#fff;font-size:0.72rem;padding:0.2rem 0.65rem;border-radius:20px;font-weight:700;">
                ₱<?php echo number_format(array_sum(array_column($upcoming_paid, 'final_amount')), 2); ?>
            </span>
        </div>
        <div class="table-wrap" style="border:none;border-radius:0;">
            <table>
                <thead>
                    <tr>
                        <th>Customer</th>
                        <th>Service</th>
                        <th>Appt Date</th>
                        <th style="text-align:right;">Amount</th>
                        <th>Method</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($upcoming_paid as $up): ?>
                <tr>
                    <td><?php echo htmlspecialchars($up['customer_name']); ?></td>
                    <td><?php echo htmlspecialchars($up['service_name']); ?></td>
                    <td><?php echo date('M d, Y', strtotime($up['appointment_date'])); ?></td>
                    <td style="text-align:right;font-weight:600;">₱<?php echo number_format($up['final_amount'], 2); ?></td>
                    <td><?php echo htmlspecialchars(ucfirst($up['payment_method'])); ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div style="padding:0.5rem 1rem;font-size:0.72rem;color:var(--gray);border-top:1px solid var(--border2);">
            Cash from these bookings is already counted in CASH RECEIVED TODAY. Each service will appear in sales on its appointment date when marked complete.
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($advances_received)): ?>
    <!-- Advances Received -->
    <div class="panel" style="margin-bottom:1.2rem;">
        <div class="panel-header"><span class="panel-title">Advance Payments Received</span></div>
        <div class="panel-body" style="padding:0;">
            <table style="width:100%;font-size:0.82rem;border-collapse:collapse;">
                <thead>
                    <tr style="background:var(--bg2);color:var(--gray);text-align:left;">
                        <th style="padding:0.45rem 1rem;">Customer</th>
                        <th style="padding:0.45rem 0.75rem;">Service</th>
                        <th style="padding:0.45rem 0.75rem;">Appt Date</th>
                        <th style="padding:0.45rem 1rem;text-align:right;">Amount</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($advances_received as $adv): ?>
                    <tr style="border-bottom:1px solid var(--border2);">
                        <td style="padding:0.4rem 1rem;"><?php echo htmlspecialchars($adv['customer_name'] ?? ''); ?></td>
                        <td style="padding:0.4rem 0.75rem;"><?php echo htmlspecialchars($adv['service_name']); ?></td>
                        <td style="padding:0.4rem 0.75rem;"><?php echo date('M j', strtotime($adv['appointment_date'])); ?></td>
                        <td style="padding:0.4rem 1rem;text-align:right;font-weight:600;color:#C96A2C;">
                            ₱<?php echo number_format(floatval($adv['advance_payment']), 2); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr style="font-weight:700;border-top:2px solid var(--border2);">
                        <td colspan="3" style="padding:0.5rem 1rem;">Total Advances Received</td>
                        <td style="padding:0.5rem 1rem;text-align:right;color:#C96A2C;">
                            ₱<?php echo number_format($advances_received_total, 2); ?>
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- Summary Report — kept in the right column beside the panels on the left -->
    <div class="panel" style="grid-column:2;grid-row:2 / span 6;">
        <div class="panel-header"><span class="panel-title">Summary Report</span></div>
        <div class="panel-body" style="padding:0;">
            <?php
            // Exact Excel summary order
            $summary_rows = [
                ['label' => 'GROSS SALES',            'val' => $gross_sales,          'color' => '#198754', 'bold' => true,
                 'note' => 'POS Reading + Sold GC − Mktg Expense'],
                ['label' => 'STAFF CF',               'val' => $staff_cf,             'color' => 'var(--rust)'],
                ['label' => 'SOLD GC',                'val' => $gc_sold_total,        'color' => 'var(--brown)'],
                ['label' => 'POS READING',            'val' => $pos_reading,          'color' => 'var(--brown)',
                 'note' => 'Manual entry from POS machine'],
                ['label' => 'DISCOUNTS',              'val' => $total_discounts - $celeb_discount, 'color' => 'var(--rust)'],
                ['label' => 'CELEB. DISCOUNTS',  'val' => $celeb_discount,       'color' => 'var(--rust)'],
                ['label' => 'REDEEMED GC',            'val' => $gc_redeem_total,      'color' => 'var(--rust)'],
                ['label' => 'SWIPER',                 'val' => $card_total,           'color' => 'var(--brown)',
                 'note' => 'Card / Swiper'],
                ['label' => 'GCASH',                  'val' => $gcash_total,          'color' => 'var(--brown)'],
                ['label' => 'MAYA',                   'val' => $maya_total,           'color' => 'var(--brown)'],
                ['label' => 'QRPH',                   'val' => $qrph_total,           'color' => 'var(--brown)'],
                ['label' => 'UNPAIDS',                'val' => $unpaids_total,        'color' => 'var(--rust)'],
                ['label' => 'MARKETING EXPENSE',      'val' => $mktg_expense,         'color' => 'var(--rust)'],
                ['label' => 'ADVANCE PAYMENT',        'val' => $advance_payment_total,'color' => 'var(--rust)'],
                ['label' => 'GCASH (DP)',              'val' => $gcash_dp_total,       'color' => 'var(--rust)'],
                ['label' => 'MAYA (DP)',               'val' => $maya_dp_total,        'color' => 'var(--rust)'],
                ['label' => 'SWIPER (DP)',             'val' => $card_dp_total,        'color' => 'var(--rust)'],
                ['label' => 'QRPH (DP)',               'val' => $qrph_dp_total,        'color' => 'var(--rust)'],
                ['label' => 'PRODUCT SOLD',           'val' => $prod_sold_total,      'color' => '#198754'],
                ['label' => 'EXPENSES',               'val' => $expenses_total,       'color' => 'var(--rust)',
                 'note' => $expenses_off_drawer_total > 0
                     ? '₱' . number_format($expenses_off_drawer_total, 2) . ' paid by GCash / bank — only ₱' . number_format($expenses_drawer_total, 2) . ' comes out of the drawer'
                     : ''],
                ['label' => 'COLLECTED UNPAIDS',      'val' => $collected_unpaids_total, 'color' => '#198754',
                 'note' => 'Earlier unpaids paid today — Cash ₱' . number_format($collected_by_method['cash'], 2)
                         . ' · Card ₱' . number_format($collected_by_method['card'], 2)
                         . ' · GCash ₱' . number_format($collected_by_method['gcash'], 2) . '. Only the cash is added to Net Cash'],
                ['label' => 'ADVANCES RECEIVED',      'val' => $advances_received_total, 'color' => '#C96A2C',
                 'note' => 'Cash collected today for future/upcoming appointments'],
                ['label' => 'SPREADSHEET NET SALES',  'val' => $spreadsheet_net_total,    'color' => '#198754',
                 'note' => 'Non-refund rows from Spreadsheet tab. Only hand-typed rows are added to Gross & Net Cash; rows from appointments are already in the POS reading'],
                ['label' => 'SPREADSHEET REFUNDS',   'val' => $spreadsheet_refund_total, 'color' => 'var(--rust)',
                 'note' => 'Refund rows from Spreadsheet tab — deducted from Net Cash'],
                ['label' => 'NET CASH',               'val' => $net_cash,             'color' => '#198754', 'bold' => true,
                 'bg' => 'rgba(25,135,84,0.07)',
                 'note' => 'POS Reading − payments − discounts − unpaids − advance − drawer expenses − mktg ± spreadsheet + collected cash'],
                ['label' => 'CLOSING COH (Cash on Hand)', 'val' => $cash_on_hand,     'color' => '#0070f3', 'bold' => true,
                 'id' => 'live-coh',
                 'note' => 'Closing denomination count + advances received'],
                ['label' => '(SHORT) / OVER',         'val' => $short_over,
                 'color' => $short_over >= 0 ? '#198754' : '#dc3545', 'bold' => true,
                 'bg' => $short_over >= 0 ? 'rgba(25,135,84,0.1)' : 'rgba(220,53,69,0.1)',
                 'note' => 'Closing COH − Net Cash', 'id' => 'live-short-over'],
            ];
            ?>
            <?php foreach ($summary_rows as $sr): ?>
            <?php if (!empty($sr['is_separator'])): ?>
            <div style="padding:0.4rem 1.1rem;background:var(--bg3);border-bottom:1px solid var(--border2);">
                <span style="font-size:0.68rem;font-weight:700;color:var(--gray);text-transform:uppercase;letter-spacing:0.06em;"><?php echo $sr['label']; ?></span>
                <?php if (!empty($sr['note'])): ?><span style="font-size:0.65rem;color:var(--gray);margin-left:0.5rem;"><?php echo $sr['note']; ?></span><?php endif; ?>
            </div>
            <?php else: ?>
            <div <?php if (!empty($sr['id'])): ?>id="<?php echo $sr['id']; ?>"<?php endif; ?>
                 style="display:flex;justify-content:space-between;align-items:center;
                        padding:0.5rem 1.1rem;border-bottom:1px solid var(--border2);
                        background:<?php echo $sr['bg'] ?? 'transparent'; ?>;">
                <div>
                    <span style="font-size:0.82rem;font-weight:<?php echo !empty($sr['bold']) ? '700' : '500'; ?>;
                                 color:var(--brown);"><?php echo $sr['label']; ?></span>
                    <?php if (!empty($sr['note'])): ?>
                    <div style="font-size:0.68rem;color:var(--gray);"><?php echo $sr['note']; ?></div>
                    <?php endif; ?>
                </div>
                <span <?php if (!empty($sr['id'])): ?>id="<?php echo $sr['id']; ?>-val"<?php endif; ?>
                      style="font-family:monospace;font-size:0.88rem;font-weight:<?php echo !empty($sr['bold']) ? '700' : '500'; ?>;
                             color:<?php echo $sr['color']; ?>;">
                    <?php echo $sr['val'] < 0 ? '(' : ''; ?>₱<?php echo number_format(abs($sr['val']),2); ?><?php echo $sr['val'] < 0 ? ')' : ''; ?>
                </span>
            </div>
            <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     TAB: EXPENSES
══════════════════════════════════════════════════════════════════════════ -->
<?php elseif ($active_tab === 'expenses'): ?>

<div style="display:grid;grid-template-columns:360px 1fr;gap:1.5rem;align-items:start;">
    <div class="panel">
        <div class="panel-header"><span class="panel-title">Add Expense</span></div>
        <div class="panel-body" style="padding:1rem;">
            <?php if ($locked): ?>
            <div class="alert alert-warning">Report is locked. Cannot add expenses.</div>
            <?php else:
                $GLOBALS['daily_report_locked']       = false;
                $GLOBALS['expenses_widget_compact']   = true;
                require_once 'expenses_widget.php';
            endif; ?>
        </div>
    </div>

    <div class="panel">
        <div class="panel-header">
            <span class="panel-title">Expenses — <?php echo date('M d, Y', strtotime($report_date)); ?></span>
            <span style="background:var(--rust);color:#fff;font-size:0.72rem;padding:0.2rem 0.65rem;border-radius:20px;font-weight:700;">
                ₱<?php echo number_format($expenses_total,2); ?> total
            </span>
        </div>
        <div class="table-wrap" style="border:none;border-radius:0;">
            <table>
                <thead>
                    <tr><th>Category</th><th>Description</th><th style="text-align:right;">Amount</th><th>Paid from</th><th>Logged by</th><th>Time</th><?php if (is_owner()): ?><th style="text-align:center;">Actions</th><?php endif; ?></tr>
                </thead>
                <tbody>
                <?php if (empty($expenses)): ?>
                <tr><td colspan="7" style="text-align:center;color:var(--gray);padding:2rem;">No expenses logged for this date.</td></tr>
                <?php else: foreach ($expenses as $e): ?>
                <tr>
                    <td><?php echo ucfirst($e['category']); ?></td>
                    <td style="font-weight:600;"><?php echo htmlspecialchars($e['label']); ?></td>
                    <td style="text-align:right;font-weight:700;color:var(--rust);">₱<?php echo number_format($e['amount'],2); ?></td>
                    <td style="white-space:nowrap;">
                        <?php $_off = !empty($e['off_drawer']); ?>
                        <?php if (!$locked && is_owner()): ?>
                        <form method="POST" style="margin:0;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="toggle_exp_off_drawer" value="1">
                            <input type="hidden" name="exp_id" value="<?php echo (int)$e['id']; ?>">
                            <label style="display:inline-flex;align-items:center;gap:0.35rem;font-size:0.75rem;cursor:pointer;margin:0;"
                                   title="Tick when this was paid by GCash or bank transfer, not from the cash drawer">
                                <input type="checkbox" name="off_drawer" value="1" <?php echo $_off ? 'checked' : ''; ?> onchange="this.form.submit()" style="width:auto;margin:0;">
                                <?php echo $_off ? 'GCash / bank' : 'Drawer'; ?>
                            </label>
                        </form>
                        <?php else: ?>
                        <span style="font-size:0.75rem;font-weight:700;color:<?php echo $_off ? '#7A3FC4' : 'var(--gray)'; ?>;"><?php echo $_off ? 'GCash / bank' : 'Drawer'; ?></span>
                        <?php endif; ?>
                    </td>
                    <td style="font-size:0.78rem;color:var(--gray);">
                        <?php
                        $by = $conn->query("SELECT full_name FROM users WHERE id=" . (int)($e['added_by'] ?? 0))->fetch_assoc();
                        echo htmlspecialchars($by['full_name'] ?? 'System');
                        ?>
                    </td>
                    <td style="font-size:0.75rem;color:var(--gray);"><?php echo date('h:i A', strtotime($e['created_at'])); ?></td>
                    <?php if (is_owner()): ?>
                    <td style="text-align:center;white-space:nowrap;">
                        <button type="button" title="Edit this expense"
                                onclick='openEditExpenseModal(<?php echo (int)$e["id"]; ?>, <?php echo json_encode($e["category"], JSON_HEX_APOS|JSON_HEX_QUOT); ?>, <?php echo json_encode($e["label"], JSON_HEX_APOS|JSON_HEX_QUOT); ?>, <?php echo (float)$e["amount"]; ?>, <?php echo json_encode($e["notes"] ?? "", JSON_HEX_APOS|JSON_HEX_QUOT); ?>, <?php echo !empty($e["off_drawer"]) ? 1 : 0; ?>)'
                                style="color:var(--brown);background:transparent;font-size:0.78rem;padding:0.2rem 0.45rem;border-radius:4px;border:1px solid var(--border2);cursor:pointer;">Edit</button>
                        <a href="?tab=expenses&date=<?php echo urlencode($report_date); ?>&del_expense=<?php echo $e['id']; ?>" title="Delete this expense"
                           style="color:var(--red);font-size:0.78rem;text-decoration:none;padding:0.2rem 0.45rem;
                                  border-radius:4px;border:1px solid var(--red);"
                           onclick="var _h=this.href;event.preventDefault();uiConfirm('Delete this expense?').then(ok=>{if(ok)window.location.href=_h;})">Delete</a>
                    </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; endif; ?>
                </tbody>
                <tfoot>
                    <tr style="background:var(--bg3);font-weight:700;">
                        <td colspan="2" style="text-align:right;">Total Expenses</td>
                        <td style="text-align:right;color:var(--rust);">₱<?php echo number_format($expenses_total,2); ?></td>
                        <td colspan="<?php echo is_owner() ? 4 : 3; ?>"></td>
                    </tr>
                    <?php if ($expenses_off_drawer_total > 0): ?>
                    <tr style="background:var(--bg3);font-weight:700;">
                        <td colspan="2" style="text-align:right;">Taken from the drawer</td>
                        <td style="text-align:right;color:var(--rust);">₱<?php echo number_format($expenses_drawer_total,2); ?></td>
                        <td colspan="<?php echo is_owner() ? 4 : 3; ?>" style="font-size:0.75rem;font-weight:500;color:var(--gray);">₱<?php echo number_format($expenses_off_drawer_total,2); ?> paid by GCash / bank is not deducted from cash</td>
                    </tr>
                    <?php endif; ?>
                </tfoot>
            </table>
        </div>
    </div>
</div>

<?php require 'expense_category_summary.php'; ?>

<!-- ══════════════════════════════════════════════════════════════════════════
     TAB: GC & UNPAIDS
══════════════════════════════════════════════════════════════════════════ -->
<?php elseif ($active_tab === 'gc'): ?>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:1.5rem;">

    <!-- GC Sold -->
    <div class="panel">
        <div class="panel-header">
            <span class="panel-title">Service GC Sold</span>
            <span style="font-size:0.75rem;color:var(--gray);">Total: ₱<?php echo number_format($gc_sold_total,2); ?></span>
        </div>
        <?php if (!$locked): ?>
        <div style="padding:0.75rem 1rem;border-bottom:1px solid var(--border2);background:var(--bg3);">
            <form method="POST" style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="save_gc" value="1">
                <input type="hidden" name="gc_type" value="sold">
                <input type="text" name="gc_client" placeholder="Client name *" required
                       style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);">
                <input type="text" name="gc_series" placeholder="Series (e.g. GC-001)"
                       style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);">
                <input type="text" name="gc_voucher" placeholder="Voucher code"
                       style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);">
                <input type="number" name="gc_amount" placeholder="Amount (₱) *" required step="0.01" min="1"
                       style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);">
                <button type="submit" class="btn btn-primary btn-sm" style="grid-column:1/-1;">Add Sold GC</button>
            </form>
        </div>
        <?php endif; ?>
        <div class="table-wrap" style="border:none;border-radius:0;">
            <table>
                <thead><tr><th>Series</th><th>Client</th><th style="text-align:right;">Amount</th><?php if (!$locked): ?><th></th><?php endif; ?></tr></thead>
                <tbody>
                <?php if (empty($gc_sold)): ?>
                <tr><td colspan="4" style="text-align:center;color:var(--gray);padding:1.5rem;">No GC sold today.</td></tr>
                <?php else: foreach ($gc_sold as $gc): ?>
                <tr>
                    <td style="font-size:0.78rem;font-family:monospace;"><?php echo htmlspecialchars($gc['series'] ?: '—'); ?></td>
                    <td style="font-weight:600;font-size:0.85rem;"><?php echo htmlspecialchars($gc['client_name']); ?></td>
                    <td style="text-align:right;font-weight:700;color:#198754;">₱<?php echo number_format($gc['amount'],2); ?></td>
                    <?php if (!$locked): ?>
                    <td><a href="daily_report.php?date=<?php echo $report_date; ?>&tab=gc&del_gc=<?php echo $gc['id']; ?>"
                           class="btn btn-danger btn-sm" style="font-size:0.7rem;"
                           onclick="var _h=this.href;event.preventDefault();uiConfirm('Remove this GC entry?').then(ok=>{if(ok)window.location.href=_h;})">✕</a></td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; endif; ?>
                </tbody>
                <tfoot><tr style="background:var(--bg3);font-weight:700;"><td colspan="2">Total</td><td style="text-align:right;color:#198754;">₱<?php echo number_format($gc_sold_total,2); ?></td><?php if (!$locked): ?><td></td><?php endif; ?></tr></tfoot>
            </table>
        </div>
    </div>

    <!-- GC Redeemed -->
    <div class="panel">
        <div class="panel-header">
            <span class="panel-title">Paid / Redeemed GC</span>
            <span style="font-size:0.75rem;color:var(--gray);">Total: ₱<?php echo number_format($gc_redeem_total,2); ?></span>
        </div>
        <?php if (!$locked): ?>
        <div style="padding:0.75rem 1rem;border-bottom:1px solid var(--border2);background:var(--bg3);">
            <form method="POST" style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="save_gc" value="1">
                <input type="hidden" name="gc_type" value="redeemed">
                <input type="text" name="gc_client" placeholder="Client name *" required
                       style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);">
                <input type="text" name="gc_series" placeholder="Series"
                       style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);">
                <input type="text" name="gc_voucher" placeholder="Voucher code"
                       style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);">
                <input type="number" name="gc_amount" placeholder="Amount (₱) *" required step="0.01" min="1"
                       style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);">
                <button type="submit" class="btn btn-primary btn-sm" style="grid-column:1/-1;">Add Redeemed GC</button>
            </form>
        </div>
        <?php endif; ?>
        <div class="table-wrap" style="border:none;border-radius:0;">
            <table>
                <thead><tr><th>Series</th><th>Client</th><th style="text-align:right;">Amount</th><?php if (!$locked): ?><th></th><?php endif; ?></tr></thead>
                <tbody>
                <?php if (empty($gc_redeemed)): ?>
                <tr><td colspan="4" style="text-align:center;color:var(--gray);padding:1.5rem;">No GC redeemed today.</td></tr>
                <?php else: foreach ($gc_redeemed as $gc): ?>
                <tr>
                    <td style="font-size:0.78rem;font-family:monospace;"><?php echo htmlspecialchars($gc['series'] ?: '—'); ?></td>
                    <td style="font-weight:600;font-size:0.85rem;"><?php echo htmlspecialchars($gc['client_name']); ?></td>
                    <td style="text-align:right;font-weight:700;color:var(--rust);">₱<?php echo number_format($gc['amount'],2); ?></td>
                    <?php if (!$locked): ?>
                    <td><a href="daily_report.php?date=<?php echo $report_date; ?>&tab=gc&del_gc=<?php echo $gc['id']; ?>"
                           class="btn btn-danger btn-sm" style="font-size:0.7rem;"
                           onclick="var _h=this.href;event.preventDefault();uiConfirm('Remove this entry?').then(ok=>{if(ok)window.location.href=_h;})">✕</a></td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; endif; ?>
                </tbody>
                <tfoot><tr style="background:var(--bg3);font-weight:700;"><td colspan="2">Total</td><td style="text-align:right;color:var(--rust);">₱<?php echo number_format($gc_redeem_total,2); ?></td><?php if (!$locked): ?><td></td><?php endif; ?></tr></tfoot>
            </table>
        </div>
    </div>

    <!-- Unpaids Corp -->
    <div class="panel" style="grid-column:1/-1;">
        <div class="panel-header">
            <span class="panel-title">Unpaids Corp.</span>
            <span style="font-size:0.75rem;color:var(--gray);">Total: ₱<?php echo number_format($unpaids_total,2); ?></span>
        </div>
        <?php if (!$locked): ?>
        <div style="padding:0.75rem 1rem;border-bottom:1px solid var(--border2);background:var(--bg3);">
            <form method="POST" style="display:flex;gap:0.5rem;flex-wrap:wrap;align-items:flex-end;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="save_unpaid" value="1">
                <div>
                    <label style="font-size:0.72rem;color:var(--gray);display:block;margin-bottom:2px;">Client Name *</label>
                    <input type="text" name="up_name" placeholder="Company or person" required
                           style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);width:180px;">
                </div>
                <div>
                    <label style="font-size:0.72rem;color:var(--gray);display:block;margin-bottom:2px;">Amount (₱) *</label>
                    <input type="number" name="up_amount" placeholder="0.00" required step="0.01" min="1"
                           style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);width:120px;">
                </div>
                <div>
                    <label style="font-size:0.72rem;color:var(--gray);display:block;margin-bottom:2px;">Series / Invoice</label>
                    <input type="text" name="up_series" placeholder="e.g. INV-001"
                           style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);width:130px;">
                </div>
                <button type="submit" class="btn btn-primary btn-sm">Add</button>
            </form>
        </div>
        <?php endif; ?>
        <div class="table-wrap" style="border:none;border-radius:0;">
            <table>
                <thead><tr><th>Client Name</th><th>Series / Invoice</th><th style="text-align:right;">Amount</th><?php if (!$locked): ?><th></th><?php endif; ?></tr></thead>
                <tbody>
                <?php if (empty($unpaids)): ?>
                <tr><td colspan="4" style="text-align:center;color:var(--gray);padding:1.5rem;">No unpaid corporate accounts today.</td></tr>
                <?php else: foreach ($unpaids as $up): ?>
                <tr>
                    <td style="font-weight:600;"><?php echo htmlspecialchars($up['client_name']); ?></td>
                    <td style="font-family:monospace;font-size:0.82rem;"><?php echo htmlspecialchars($up['series'] ?: '—'); ?></td>
                    <td style="text-align:right;font-weight:700;color:var(--rust);">₱<?php echo number_format($up['amount'],2); ?></td>
                    <?php if (!$locked): ?>
                    <td><a href="daily_report.php?date=<?php echo $report_date; ?>&tab=gc&del_unpaid=<?php echo $up['id']; ?>"
                           class="btn btn-danger btn-sm" style="font-size:0.7rem;"
                           onclick="var _h=this.href;event.preventDefault();uiConfirm('Remove this unpaid entry?').then(ok=>{if(ok)window.location.href=_h;})">✕</a></td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; endif; ?>
                </tbody>
                <tfoot><tr style="background:var(--bg3);font-weight:700;"><td colspan="2">Total Unpaids</td><td style="text-align:right;color:var(--rust);">₱<?php echo number_format($unpaids_total,2); ?></td><?php if (!$locked): ?><td></td><?php endif; ?></tr></tfoot>
            </table>
        </div>
    </div>

    <!-- Still unpaid, from any day up to this date -->
    <div class="panel" style="grid-column:1/-1;">
        <div class="panel-header">
            <span class="panel-title">Still Unpaid (all days)</span>
            <span style="font-size:0.75rem;color:var(--gray);">Total: ₱<?php echo number_format(array_sum(array_column($unpaids_outstanding, 'balance')),2); ?></span>
        </div>
        <div style="padding:0.5rem 1rem;font-size:0.75rem;color:var(--gray);border-bottom:1px solid var(--border2);">
            When an account pays (e.g. IQOR, Vermillion), press <b>Paid</b> and pick how they paid. It is recorded on this date as a Collected Unpaid. A partial payment keeps the rest on this list.
        </div>
        <div class="table-wrap" style="border:none;border-radius:0;">
            <table>
                <thead><tr><th>Date</th><th>Client / Account</th><th>Series / Invoice</th><th style="text-align:right;">Balance</th><?php if (!$locked): ?><th></th><?php endif; ?></tr></thead>
                <tbody>
                <?php if (empty($unpaids_outstanding)): ?>
                <tr><td colspan="5" style="text-align:center;color:var(--gray);padding:1.5rem;">Nothing unpaid.</td></tr>
                <?php else: foreach ($unpaids_outstanding as $uo): ?>
                <tr>
                    <td style="white-space:nowrap;"><?php echo date('M j', strtotime($uo['report_date'])); ?></td>
                    <td style="font-weight:600;"><?php echo htmlspecialchars($uo['client_name']); ?>
                        <?php if (round((float)$uo['balance'], 2) < round((float)$uo['amount'], 2)): ?>
                        <div style="font-size:0.7rem;color:var(--gray);font-weight:400;">of ₱<?php echo number_format($uo['amount'],2); ?></div>
                        <?php endif; ?></td>
                    <td style="font-family:monospace;font-size:0.82rem;"><?php echo htmlspecialchars($uo['series'] ?: '—'); ?></td>
                    <td style="text-align:right;font-weight:700;color:var(--rust);">₱<?php echo number_format($uo['balance'],2); ?></td>
                    <?php if (!$locked): ?>
                    <td style="text-align:right;"><button type="button" class="btn btn-sm" style="background:#198754;color:#fff;font-size:0.75rem;"
                        onclick="var r=document.getElementById('uc-form-<?php echo (int)$uo['id']; ?>');r.hidden=!r.hidden;">Paid</button></td>
                    <?php endif; ?>
                </tr>
                <?php if (!$locked): ?>
                <tr id="uc-form-<?php echo (int)$uo['id']; ?>" hidden>
                    <td colspan="5" style="background:#FFFBF3;">
                        <form method="POST" style="display:flex;gap:0.75rem;flex-wrap:wrap;align-items:flex-end;">
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="collect_unpaid" value="1">
                            <input type="hidden" name="uc_unpaid_id" value="<?php echo (int)$uo['id']; ?>">
                            <div>
                                <label style="font-size:0.72rem;color:var(--gray);display:block;margin-bottom:2px;">Amount paid (₱)</label>
                                <input type="number" name="uc_amount" step="0.01" min="0.01" max="<?php echo number_format($uo['balance'],2,'.',''); ?>" required
                                       value="<?php echo number_format($uo['balance'],2,'.',''); ?>"
                                       style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);width:130px;">
                            </div>
                            <div>
                                <label style="font-size:0.72rem;color:var(--gray);display:block;margin-bottom:2px;">Paid by</label>
                                <select name="uc_method" style="padding:0.4rem 0.6rem;border:1px solid var(--border2);border-radius:6px;background:#fff;font-size:0.82rem;color:var(--brown);">
                                    <option value="cash">Cash</option><option value="card">Card</option><option value="gcash">GCash</option>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-primary btn-sm">Save payment</button>
                        </form>
                    </td>
                </tr>
                <?php endif; ?>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Collected unpaids on this date -->
    <div class="panel" style="grid-column:1/-1;">
        <div class="panel-header">
            <span class="panel-title">Collected Unpaids (today)</span>
            <span style="font-size:0.75rem;color:var(--gray);">Total: ₱<?php echo number_format($collected_unpaids_total,2); ?></span>
        </div>
        <div class="table-wrap" style="border:none;border-radius:0;">
            <table>
                <thead><tr><th>Client / Account</th><th>Unpaid from</th><th>Paid by</th><th style="text-align:right;">Amount</th><?php if (!$locked && is_full_access()): ?><th></th><?php endif; ?></tr></thead>
                <tbody>
                <?php if (empty($unpaid_collections)): ?>
                <tr><td colspan="5" style="text-align:center;color:var(--gray);padding:1.5rem;">No unpaid was paid today. Use <b>Paid</b> above.</td></tr>
                <?php else: foreach ($unpaid_collections as $uc): ?>
                <tr>
                    <td style="font-weight:600;"><?php echo htmlspecialchars($uc['client_name']); ?></td>
                    <td><?php echo date('M j', strtotime($uc['unpaid_date'])); ?></td>
                    <td><?php echo $uc['payment_method'] === 'gcash' ? 'GCash' : ucfirst($uc['payment_method']); ?></td>
                    <td style="text-align:right;font-weight:700;color:#198754;">₱<?php echo number_format($uc['amount'],2); ?></td>
                    <?php if (!$locked && is_full_access()): ?>
                    <td><a href="daily_report.php?date=<?php echo $report_date; ?>&tab=gc&del_collection=<?php echo (int)$uc['id']; ?>"
                           class="btn btn-danger btn-sm" style="font-size:0.7rem;"
                           onclick="var _h=this.href;event.preventDefault();uiConfirm('Undo this payment? The amount goes back to Still Unpaid.').then(ok=>{if(ok)window.location.href=_h;})">✕</a></td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; endif; ?>
                </tbody>
                <tfoot><tr style="background:var(--bg3);font-weight:700;"><td colspan="3">Cash ₱<?php echo number_format($collected_by_method['cash'],2); ?> · Card ₱<?php echo number_format($collected_by_method['card'],2); ?> · GCash ₱<?php echo number_format($collected_by_method['gcash'],2); ?></td><td style="text-align:right;color:#198754;">₱<?php echo number_format($collected_unpaids_total,2); ?></td><?php if (!$locked && is_full_access()): ?><td></td><?php endif; ?></tr></tfoot>
            </table>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     TAB: PRODUCTS SOLD
══════════════════════════════════════════════════════════════════════════ -->
<?php elseif ($active_tab === 'products'): ?>

<div style="display:grid;grid-template-columns:340px 1fr;gap:1.5rem;align-items:start;">

    <!-- Add form -->
    <?php if (!$locked): ?>
    <div class="panel">
        <div class="panel-header"><span class="panel-title">Add Product Sale</span></div>
        <div class="panel-body" style="padding:1rem;">
            <form method="POST" style="display:flex;flex-direction:column;gap:0.65rem;">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="save_prodsale" value="1">
                <div>
                    <label style="font-size:0.75rem;font-weight:600;color:var(--brown);display:block;margin-bottom:3px;">Product / Particular *</label>
                    <input type="text" name="ps_particular" required placeholder="e.g. Massage Oil 100ml"
                           style="width:100%;padding:0.45rem 0.65rem;border:1px solid var(--border2);
                                  border-radius:7px;background:var(--bg3);color:var(--brown);
                                  font-size:0.85rem;box-sizing:border-box;">
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.5rem;">
                    <div>
                        <label style="font-size:0.75rem;font-weight:600;color:var(--brown);display:block;margin-bottom:3px;">Qty</label>
                        <input type="number" name="ps_qty" value="1" min="1" required
                               style="width:100%;padding:0.45rem 0.65rem;border:1px solid var(--border2);
                                      border-radius:7px;background:var(--bg3);color:var(--brown);
                                      font-size:0.85rem;box-sizing:border-box;">
                    </div>
                    <div>
                        <label style="font-size:0.75rem;font-weight:600;color:var(--brown);display:block;margin-bottom:3px;">Unit Price (₱) *</label>
                        <input type="number" name="ps_price" step="0.01" min="0.01" required placeholder="0.00"
                               style="width:100%;padding:0.45rem 0.65rem;border:1px solid var(--border2);
                                      border-radius:7px;background:var(--bg3);color:var(--brown);
                                      font-size:0.85rem;box-sizing:border-box;">
                    </div>
                </div>
                <div style="background:rgba(25,135,84,0.07);border-left:3px solid #198754;
                            padding:0.5rem 0.75rem;border-radius:6px;font-size:0.78rem;color:var(--brown);">
                    For manual/over-the-counter sales not processed through the system.
                </div>
                <button type="submit" class="btn btn-primary">Add Product Sale</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <!-- Product sales list -->
    <div class="panel" style="<?php echo $locked ? 'grid-column:1/-1;' : ''; ?>">
        <div class="panel-header">
            <span class="panel-title">Product Sales — <?php echo date('M d, Y', strtotime($report_date)); ?></span>
            <span style="background:#198754;color:#fff;font-size:0.72rem;padding:0.2rem 0.65rem;border-radius:20px;font-weight:700;">
                ₱<?php echo number_format($prod_sold_total,2); ?> total
            </span>
        </div>
        <div style="padding:0.75rem 1rem;">
            <?php $has_any_products = !empty($product_sales) || !empty($system_product_sales); ?>
            <?php if (!$has_any_products): ?>
            <p style="color:var(--gray);font-size:0.85rem;padding:0.5rem 0;">No product sales today.</p>

            <?php else: ?>

            <?php if (!empty($system_product_sales)): ?>
            <p style="font-size:0.75rem;font-weight:600;color:var(--brown);margin-bottom:0.4rem;">System Orders</p>
            <table style="width:100%;border-collapse:collapse;font-size:0.82rem;margin-bottom:1rem;">
                <thead>
                    <tr style="background:var(--bg3);">
                        <th style="padding:5px 8px;text-align:left;">Customer</th>
                        <th style="padding:5px 8px;text-align:left;">Product</th>
                        <th style="padding:5px 8px;text-align:center;">Qty</th>
                        <th style="padding:5px 8px;text-align:right;">Unit Price</th>
                        <th style="padding:5px 8px;text-align:right;">Total</th>
                        <th style="padding:5px 8px;text-align:center;">Payment</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($system_product_sales as $_sp):
                    $_sp_pm = !empty($_sp['paymongo_method'])
                            ? $_sp['paymongo_method']
                            : ($_sp['payment_method'] ?? 'cash');
                ?>
                <tr style="border-bottom:0.5px solid var(--border2);">
                    <td style="padding:5px 8px;"><?php echo htmlspecialchars($_sp['customer_name']); ?></td>
                    <td style="padding:5px 8px;"><?php echo htmlspecialchars($_sp['particular']); ?></td>
                    <td style="padding:5px 8px;text-align:center;"><?php echo intval($_sp['qty']); ?></td>
                    <td style="padding:5px 8px;text-align:right;">₱<?php echo number_format($_sp['price'],2); ?></td>
                    <td style="padding:5px 8px;text-align:right;font-weight:600;color:#198754;">₱<?php echo number_format($_sp['amount'],2); ?></td>
                    <td style="padding:5px 8px;text-align:center;font-size:0.78rem;"><?php echo strtoupper($_sp_pm); ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>

            <?php if (!empty($product_sales)): ?>
            <p style="font-size:0.75rem;font-weight:600;color:var(--brown);margin-bottom:0.4rem;">Manual Entries</p>
            <table style="width:100%;border-collapse:collapse;font-size:0.82rem;">
                <thead>
                    <tr style="background:var(--bg3);">
                        <th style="padding:5px 8px;text-align:left;">Particular</th>
                        <th style="padding:5px 8px;text-align:center;">Qty</th>
                        <th style="padding:5px 8px;text-align:right;">Unit Price</th>
                        <th style="padding:5px 8px;text-align:right;">Total</th>
                        <th style="padding:5px 8px;text-align:right;"></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($product_sales as $ps): ?>
                <tr style="border-bottom:0.5px solid var(--border2);">
                    <td style="padding:5px 8px;"><?php echo htmlspecialchars($ps['particular']); ?></td>
                    <td style="padding:5px 8px;text-align:center;"><?php echo intval($ps['qty']); ?></td>
                    <td style="padding:5px 8px;text-align:right;">₱<?php echo number_format($ps['price'],2); ?></td>
                    <td style="padding:5px 8px;text-align:right;font-weight:600;color:#198754;">₱<?php echo number_format($ps['qty'] * $ps['price'],2); ?></td>
                    <td style="padding:5px 8px;text-align:right;">
                        <?php if (!$locked): ?>
                        <a href="daily_report.php?date=<?php echo $report_date; ?>&tab=products&del_prodsale=<?php echo $ps['id']; ?>"
                           class="btn btn-danger btn-sm" style="font-size:0.7rem;"
                           onclick="var _h=this.href;event.preventDefault();uiConfirm('Remove this entry?').then(ok=>{if(ok)window.location.href=_h;})">✕</a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>

            <div style="margin-top:0.75rem;padding:0.5rem 0.75rem;background:var(--bg3);
                        border-radius:6px;display:flex;justify-content:space-between;
                        font-weight:700;font-size:0.85rem;">
                <span>Total Product Sales</span>
                <span style="color:#198754;">₱<?php echo number_format($prod_sold_total,2); ?></span>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ══════════════════════════════════════════════════════════════════════════
     TAB: SPREADSHEET
══════════════════════════════════════════════════════════════════════════ -->
<?php elseif ($active_tab === 'spreadsheet'):
$ss_unlocked = !$locked
    && !empty($_SESSION['ss_edit_unlocked'])
    && ($_SESSION['ss_edit_date'] ?? '') === $report_date
    && ($_SESSION['ss_edit_expires'] ?? 0) > time();
$ss_editor = $ss_unlocked ? ($_SESSION['ss_edit_person'] ?? '') : '';
$can_edit  = !$locked && (!is_cashier() || $ss_unlocked);
$_ss_svc_q = $conn->query("SELECT id, name, price FROM services ORDER BY name ASC");
$ss_services_list = $_ss_svc_q ? $_ss_svc_q->fetch_all(MYSQLI_ASSOC) : [];
$_ss_th_q = $conn->query("SELECT id, full_name FROM therapists ORDER BY full_name ASC");
$ss_therapists_list = $_ss_th_q ? $_ss_th_q->fetch_all(MYSQLI_ASSOC) : [];
$ss_mop_list = ['Cash','GCash','Maya','Card','QR PH','Unpaid'];
$_ss_comm_q = $conn->query("SELECT therapist_id, service_id, commission_percent FROM therapist_commission");
$ss_commissions = [];
if ($_ss_comm_q) { foreach ($_ss_comm_q->fetch_all(MYSQLI_ASSOC) as $_c) {
    $ss_commissions[(int)$_c['therapist_id'].'_'.(int)$_c['service_id']] = (float)$_c['commission_percent'];
} }
// Package services: each component's commission base (promo price when set),
// so a hand-entered package row splits commission by component like the
// imported rows do (see compute_package_commission()).
ensure_service_package_components_table($conn);
$ss_packages = [];
foreach ($conn->query("SELECT spc.package_service_id, spc.component_service_id, s.price
                       FROM service_package_components spc JOIN services s ON s.id = spc.component_service_id")->fetch_all(MYSQLI_ASSOC) as $_p) {
    $ss_packages[(int)$_p['package_service_id']][] = [
        'id'   => (int)$_p['component_service_id'],
        'base' => get_commission_base_price((int)$_p['component_service_id'], null, (float)$_p['price']),
    ];
}
?>
<?php if (!empty($advances_received)): ?>
<!-- Down Payment (Advance Booking) — same data as the Cash & Summary tab's
     Advance Payments Received panel, shown here too since the paper ledger
     keeps this box right alongside Sales Services on the same sheet. -->
<div class="panel" style="margin-bottom:1rem;">
    <div class="panel-header"><span class="panel-title">Down Payment (Advance Booking)</span></div>
    <div class="panel-body" style="padding:0;">
        <table style="width:100%;font-size:0.82rem;border-collapse:collapse;">
            <thead>
                <tr style="background:var(--bg2);color:var(--gray);text-align:left;">
                    <th style="padding:0.45rem 1rem;">Customer</th>
                    <th style="padding:0.45rem 0.75rem;">Service</th>
                    <th style="padding:0.45rem 0.75rem;">MOP</th>
                    <th style="padding:0.45rem 1rem;text-align:right;">Amount</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($advances_received as $adv): ?>
                <tr style="border-bottom:1px solid var(--border2);">
                    <td style="padding:0.4rem 1rem;"><?php echo htmlspecialchars($adv['customer_name'] ?? ''); ?></td>
                    <td style="padding:0.4rem 0.75rem;"><?php echo htmlspecialchars($adv['service_name']); ?></td>
                    <td style="padding:0.4rem 0.75rem;text-transform:capitalize;"><?php echo htmlspecialchars($adv['advance_payment_method'] ?? ''); ?></td>
                    <td style="padding:0.4rem 1rem;text-align:right;font-weight:600;color:#C96A2C;">
                        ₱<?php echo number_format(floatval($adv['advance_payment']), 2); ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr style="font-weight:700;border-top:2px solid var(--border2);">
                    <td colspan="3" style="padding:0.5rem 1rem;">Total Down Payment</td>
                    <td style="padding:0.5rem 1rem;text-align:right;color:#C96A2C;">
                        ₱<?php echo number_format($advances_received_total, 2); ?>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</div>
<?php endif; ?>
<?php /* ── SPREADSHEET GRID ── */ ?>

<?php if (!$locked && !$can_edit): /* cashier — PIN required */ ?>
<div class="panel" style="margin-bottom:1rem;">
    <div class="panel-header" style="flex-wrap:wrap;gap:0.5rem;">
        <span class="panel-title">Edit Locked</span>
        <button id="ss-unlock-btn" class="btn btn-secondary btn-sm" style="font-size:0.78rem;">Unlock Edit</button>
        <span id="ss-edit-status" style="font-size:0.75rem;color:var(--gray);">PIN required to edit</span>
    </div>
    <div class="panel-body" style="padding:0.65rem 1rem;font-size:0.83rem;color:var(--gray);">
        Spreadsheet editing requires a PIN. Click <strong>Unlock Edit</strong> to continue.
    </div>
</div>
<?php elseif ($locked): ?>
<div style="margin-bottom:0.75rem;">
    <span style="font-size:0.78rem;color:#856404;background:#fff3cd;padding:0.3rem 0.75rem;border-radius:20px;">Report is locked — no entries can be added or deleted.</span>
</div>
<?php endif; ?>

<?php /* hidden inputs for disc amounts — outside table */ ?>
<div style="display:none;">
    <input type="hidden" id="er-disc_20_pwd"   value="0">
    <input type="hidden" id="er-disc_50_staff"  value="0">
</div>

<div class="panel">
    <div class="panel-header" style="gap:0.75rem;flex-wrap:wrap;">
        <span class="panel-title">Spreadsheet — <?php echo date('M d, Y', strtotime($report_date)); ?></span>
        <?php if ($can_edit && $ss_editor): ?>
        <span style="font-size:0.75rem;color:#198754;">Editing as <?php echo htmlspecialchars($ss_editor); ?><?php if (is_cashier() && $ss_unlocked): ?> (expires <?php echo date('g:i A', (int)$_SESSION['ss_edit_expires']); ?>)<?php endif; ?></span>
        <?php endif; ?>
        <span id="ss-row-count" style="font-size:0.75rem;color:var(--gray);"><?php echo count($spreadsheet_rows); ?> rows &nbsp;|&nbsp; Net Sales: ₱<span id="ss-net-total"><?php echo number_format($spreadsheet_net_total,2); ?></span></span>
        <?php
        // Which services go on the aesthetic slip series (see service_uses_aesthetic_slip).
        $ss_aes_ids = [];
        foreach ($conn->query("SELECT s.id, s.name, c.name AS category_name FROM services s LEFT JOIN categories c ON c.id = s.category_id")->fetch_all(MYSQLI_ASSOC) as $_sv) {
            if (service_uses_aesthetic_slip($_sv['category_name'], $_sv['name'])) $ss_aes_ids[(int)$_sv['id']] = true;
        }
        $ss_slip_kind = function (array $r) use ($ss_aes_ids): string {
            $sid = (int)($r['service_id'] ?? 0);
            if ($sid) return isset($ss_aes_ids[$sid]) ? 'aes' : 'spa';
            return preg_match('/diode|exilis|hifu|pico|carbon|drip|tightening|botox|filler|lemon bottle|tirzepatide|peptide|jawtox|gluta/i', (string)($r['service_name'] ?? '')) ? 'aes' : 'spa';
        };
        ?>
        <span class="ss-slipf" role="group" aria-label="Show slips" style="margin-left:auto;display:inline-flex;border:1px solid var(--border2);border-radius:8px;overflow:hidden;">
            <button type="button" data-slipf="all" class="on">All</button><button type="button" data-slipf="spa">Spa slips</button><button type="button" data-slipf="aes">Aesthetic slips</button>
        </span>
    </div>
    <style>
    .ss-slipf button { border:0; background:#fff; padding:0.3rem 0.7rem; font-size:0.75rem; font-weight:600; cursor:pointer; color:var(--brown); }
    .ss-slipf button.on { background:#3B2A1A; color:#fff; }
    .ss-slipk { font-size:0.6rem; font-weight:800; border-radius:8px; padding:1px 5px; margin-left:4px; font-family:sans-serif; }
    .ss-slipk.spa { background:#DDF0EA; color:#1F6F5C; } .ss-slipk.aes { background:#F7E3F0; color:#9B3D7A; }
    </style>
    <div style="overflow-x:auto;">
        <table style="font-size:0.75rem;border-collapse:collapse;min-width:1640px;" id="ss-table">
            <thead>
                <tr style="background:#5c3a1e;color:#fff;">
                    <?php if (!$locked): ?><th style="width:36px;padding:0.4rem 0.3rem;"></th><?php endif; ?>
                    <th style="padding:0.4rem 0.5rem;text-align:center;width:70px;">Time In</th>
                    <th style="padding:0.4rem 0.5rem;text-align:center;width:70px;">Time Out</th>
                    <th style="padding:0.4rem 0.5rem;width:80px;">Slip No.</th>
                    <th style="padding:0.4rem 0.5rem;min-width:110px;">Client Name</th>
                    <th style="padding:0.4rem 0.5rem;min-width:130px;">Service Name</th>
                    <th style="padding:0.4rem 0.5rem;min-width:90px;">Stylist</th>
                    <th style="padding:0.4rem 0.5rem;text-align:right;width:82px;">Reg. Price</th>
                    <th style="padding:0.4rem 0.5rem;text-align:right;width:82px;">Promo Price</th>
                    <th style="padding:0.4rem 0.5rem;text-align:right;width:72px;">Celeb</th>
                    <th style="padding:0.4rem 0.5rem;text-align:right;width:78px;">Disc 20% PWD</th>
                    <th style="padding:0.4rem 0.5rem;text-align:right;width:70px;">Comm 30%</th>
                    <th style="padding:0.4rem 0.5rem;text-align:right;width:70px;">Comm 20%</th>
                    <th style="padding:0.4rem 0.5rem;text-align:right;width:70px;">Comm 15%</th>
                    <th style="padding:0.4rem 0.5rem;text-align:right;width:70px;">Comm 25%</th>
                    <th style="padding:0.4rem 0.5rem;text-align:right;width:78px;">Disc <?php echo STAFF_DISCOUNT_PCT; ?>% Staff</th>
                    <th style="padding:0.4rem 0.5rem;text-align:right;width:82px;background:rgba(255,255,255,0.15);">Net Sales</th>
                    <th style="padding:0.4rem 0.5rem;width:95px;">Mode of Pay</th>
                    <th style="padding:0.4rem 0.5rem;min-width:130px;">Remarks</th>
                    <th style="padding:0.4rem 0.5rem;text-align:center;width:52px;">Refund?</th>
                </tr>
            </thead>
            <tbody id="ss-tbody">
            <?php if (empty($spreadsheet_rows)): ?>
            <tr id="ss-empty-row"><td colspan="<?php echo $locked ? 18 : 19; ?>" style="text-align:center;color:var(--gray);padding:2rem 1rem;font-size:0.85rem;">
                No rows yet.<?php echo $can_edit ? ' Use the entry row below and click <strong>Add Row</strong>.' : ''; ?>
            </td></tr>
            <?php else: foreach ($spreadsheet_rows as $_ssr): ?>
            <?php $_is_imported = !empty($_ssr['source_appointment_id']); ?>
            <tr class="ss-row" data-row-id="<?php echo (int)$_ssr['id']; ?>"
                data-net-sales="<?php echo (float)($_ssr['net_sales'] ?? 0); ?>"
                data-is-refund="<?php echo (int)$_ssr['is_refund']; ?>"
                data-imported="<?php echo $_is_imported ? '1' : '0'; ?>"
                data-time-in="<?php echo htmlspecialchars($_ssr['time_in'] ?? ''); ?>"
                data-time-out="<?php echo htmlspecialchars($_ssr['time_out'] ?? ''); ?>"
                data-slip-no="<?php echo htmlspecialchars($_ssr['slip_no'] ?? ''); ?>"
                data-slip-kind="<?php echo $ss_slip_kind($_ssr); ?>"
                data-client-name="<?php echo htmlspecialchars($_ssr['client_name'] ?? ''); ?>"
                data-service-id="<?php echo (int)($_ssr['service_id'] ?? 0); ?>"
                data-service-name="<?php echo htmlspecialchars($_ssr['service_name'] ?? ''); ?>"
                data-therapist-id="<?php echo (int)($_ssr['therapist_id'] ?? 0); ?>"
                data-stylist="<?php echo htmlspecialchars($_ssr['stylist'] ?? ''); ?>"
                data-regular-price="<?php echo (float)($_ssr['regular_price'] ?? 0); ?>"
                data-promo-price="<?php echo (float)($_ssr['promo_price'] ?? 0); ?>"
                data-celeb10="<?php echo (float)($_ssr['celeb_10'] ?? 0); ?>"
                data-disc20="<?php echo (float)($_ssr['disc_20_pwd'] ?? 0); ?>"
                data-comm30="<?php echo (float)($_ssr['comm_30'] ?? 0); ?>"
                data-comm20="<?php echo (float)($_ssr['comm_20'] ?? 0); ?>"
                data-comm15="<?php echo (float)($_ssr['comm_15'] ?? 0); ?>"
                data-comm25="<?php echo (float)($_ssr['comm_25'] ?? 0); ?>"
                data-disc50="<?php echo (float)($_ssr['disc_50_staff'] ?? 0); ?>"
                data-mop="<?php echo htmlspecialchars($_ssr['mode_of_payment'] ?? ''); ?>"
                data-remarks="<?php echo htmlspecialchars($_ssr['remarks'] ?? ''); ?>"
                data-advance="<?php echo (float)($_ssr['advance_payment'] ?? 0); ?>"
                style="<?php echo $_ssr['is_refund'] ? 'background:rgba(220,53,69,0.04);' : ''; ?>border-bottom:1px solid var(--border2);">
                <?php if (!$locked): ?>
                <td style="padding:2px 4px;vertical-align:middle;white-space:nowrap;">
                    <?php if ($can_edit): ?>
                    <button class="btn btn-secondary btn-sm ss-edit-btn"
                            style="font-size:0.65rem;padding:0.15rem 0.4rem;"
                            title="Edit this row">Edit</button>
                    <?php endif; ?>
                    <?php if (!$_is_imported || is_full_access()): ?>
                    <button class="btn btn-danger btn-sm ss-del-btn" style="font-size:0.65rem;padding:0.15rem 0.4rem;<?php echo $can_edit ? '' : 'display:none;'; ?>">✕</button>
                    <?php endif; ?>
                </td>
                <?php endif; ?>
                <td style="padding:0.3rem 0.5rem;white-space:nowrap;"><?php echo htmlspecialchars($_ssr['time_in'] ?? ''); ?></td>
                <td style="padding:0.3rem 0.5rem;white-space:nowrap;"><?php echo htmlspecialchars($_ssr['time_out'] ?? ''); ?></td>
                <td style="padding:0.3rem 0.5rem;font-family:monospace;white-space:nowrap;"><?php echo htmlspecialchars($_ssr['slip_no'] ?? ''); ?><?php $_sk = $ss_slip_kind($_ssr); ?><span class="ss-slipk <?php echo $_sk; ?>"><?php echo $_sk === 'aes' ? 'AES' : 'SPA'; ?></span></td>
                <td style="padding:0.3rem 0.5rem;"><?php echo htmlspecialchars($_ssr['client_name'] ?? ''); ?>
                    <?php if ($_is_imported): ?><span style="font-size:0.62rem;background:rgba(13,110,253,0.1);color:#0d6efd;padding:1px 5px;border-radius:8px;margin-left:4px;white-space:nowrap;" title="Auto-imported from appointment #<?php echo (int)$_ssr['source_appointment_id']; ?>">appt</span><?php endif; ?>
                </td>
                <td style="padding:0.3rem 0.5rem;"><?php echo htmlspecialchars($_ssr['service_name'] ?? ''); ?>
                    <?php if (service_is_medical($conn, (int)($_ssr['service_id'] ?? 0))): ?><br><span style="display:inline-block;font-size:0.62rem;font-weight:700;background:rgba(13,110,253,0.1);color:#0d6efd;padding:1px 6px;border-radius:8px;margin-top:2px;white-space:nowrap;" title="Done by a doctor. Commission is handled by accounting, so it is left blank here and Net Sales is the full price.">Doctor · commission by accounting</span><?php endif; ?>
                    <?php $_why = ss_zero_commission_reason($conn, $_ssr, $locked); if ($_why): ?>
                    <div style="font-size:0.68rem;color:#92400e;background:rgba(234,179,8,0.12);border-radius:6px;padding:2px 6px;margin-top:3px;">⚠ <?php echo htmlspecialchars($_why); ?></div>
                    <?php endif; ?>
                </td>
                <td style="padding:0.3rem 0.5rem;color:var(--gray);"><?php echo htmlspecialchars($_ssr['stylist'] ?? ''); ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--gray);"><?php echo $_ssr['regular_price'] ? '₱'.number_format((float)$_ssr['regular_price'],2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;font-weight:700;color:var(--brown);"><?php echo $_ssr['promo_price'] ? '₱'.number_format((float)$_ssr['promo_price'],2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_ssr['celeb_10'] ? '₱'.number_format((float)$_ssr['celeb_10'],2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_ssr['disc_20_pwd'] ? '₱'.number_format((float)$_ssr['disc_20_pwd'],2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_ssr['comm_30'] ? '₱'.number_format((float)$_ssr['comm_30'],2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_ssr['comm_20'] ? '₱'.number_format((float)$_ssr['comm_20'],2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_ssr['comm_15'] ? '₱'.number_format((float)$_ssr['comm_15'],2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_ssr['comm_25'] ? '₱'.number_format((float)$_ssr['comm_25'],2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_ssr['disc_50_staff'] ? '₱'.number_format((float)$_ssr['disc_50_staff'],2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;font-weight:700;background:rgba(25,135,84,0.05);color:<?php echo $_ssr['is_refund'] ? '#dc3545' : '#198754'; ?>;">
                    <?php echo $_ssr['net_sales'] ? '₱'.number_format((float)$_ssr['net_sales'],2) : ''; ?>
                </td>
                <td style="padding:0.3rem 0.5rem;"><?php echo htmlspecialchars($_ssr['mode_of_payment'] ?? ''); ?></td>
                <td style="padding:0.3rem 0.5rem;color:var(--gray);"><?php echo htmlspecialchars($_ssr['remarks'] ?? ''); ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:center;"><?php echo $_ssr['is_refund'] ? '✓' : ''; ?></td>
            </tr>
            <?php endforeach; endif; ?>
            <?php foreach ($session_commission_rows as $_scr):
                // Route into the same tier column the import step uses, purely for
                // visual consistency with normal rows — these are never summed into
                // any per-column total, only into $staff_cf (see _daily_report_data.php).
                $_scr_pct = $ss_commissions[(int)$_scr['therapist_id'] . '_' . (int)$_scr['service_id']] ?? 0;
                $_scr_c30 = $_scr_c20 = $_scr_c15 = $_scr_c25 = 0.0;
                $_scr_amt = (float)$_scr['commission'];
                if      ($_scr_pct >= 28 && $_scr_pct <= 32) $_scr_c30 = $_scr_amt;
                elseif  ($_scr_pct >= 23 && $_scr_pct <= 27) $_scr_c25 = $_scr_amt;
                elseif  ($_scr_pct >= 18 && $_scr_pct <= 22) $_scr_c20 = $_scr_amt;
                elseif  ($_scr_pct >= 13 && $_scr_pct <= 17) $_scr_c15 = $_scr_amt;
                else                                          $_scr_c30 = $_scr_amt;
            ?>
            <tr style="background:rgba(217,70,239,0.05);border-bottom:1px solid var(--border2);" title="Read-only — commission for a session of a package completed on this date; not part of the editable Spreadsheet grid.">
                <?php if (!$locked): ?><td style="padding:2px 4px;text-align:center;" title="Not editable"></td><?php endif; ?>
                <td style="padding:0.3rem 0.5rem;"></td>
                <td style="padding:0.3rem 0.5rem;"></td>
                <td style="padding:0.3rem 0.5rem;"></td>
                <td style="padding:0.3rem 0.5rem;"><?php echo htmlspecialchars($_scr['customer_name'] ?? ''); ?></td>
                <td style="padding:0.3rem 0.5rem;"><?php echo htmlspecialchars($_scr['service_label'] ?? ''); ?>
                    <span style="font-size:0.62rem;background:rgba(217,70,239,0.12);color:#a21caf;padding:1px 5px;border-radius:8px;margin-left:4px;white-space:nowrap;">session</span>
                </td>
                <td style="padding:0.3rem 0.5rem;color:var(--gray);"><?php echo htmlspecialchars($_scr['therapist_name'] ?? ''); ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--gray);">—</td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--gray);">—</td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--gray);"></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--gray);"></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_scr_c30 ? '₱'.number_format($_scr_c30,2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_scr_c20 ? '₱'.number_format($_scr_c20,2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_scr_c15 ? '₱'.number_format($_scr_c15,2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);"><?php echo $_scr_c25 ? '₱'.number_format($_scr_c25,2) : ''; ?></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--gray);"></td>
                <td style="padding:0.3rem 0.5rem;text-align:right;color:var(--gray);">—</td>
                <td style="padding:0.3rem 0.5rem;"></td>
                <td style="padding:0.3rem 0.5rem;color:var(--gray);font-style:italic;">Session commission (later date)</td>
                <td style="padding:0.3rem 0.5rem;text-align:center;"></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            <?php if ($can_edit): ?>
            <tbody id="ss-entry-body">
                <tr id="ss-entry-row" style="background:#fdf8f0;border-top:2px solid var(--gold);">
                    <td style="padding:2px 4px;"></td>
                    <td style="padding:2px 3px;"><input type="text"   id="er-time_in"        class="ss-ec"               placeholder="Time In"></td>
                    <td style="padding:2px 3px;"><input type="text"   id="er-time_out"       class="ss-ec"               placeholder="Time Out"></td>
                    <td style="padding:2px 3px;"><input type="text"   id="er-slip_no"        class="ss-ec"               placeholder="Slip" style="font-family:monospace;"></td>
                    <td style="padding:2px 3px;"><input type="text"   id="er-client_name"    class="ss-ec"               placeholder="Client"></td>
                    <td style="padding:2px 3px;">
                        <select id="er-service" class="ss-ec ss-ec-sel">
                            <option value="">— Service * —</option>
                            <?php foreach ($ss_services_list as $_sv): ?>
                            <option value="<?php echo (int)$_sv['id']; ?>"
                                    data-price="<?php echo (float)$_sv['price']; ?>"
                                    data-name="<?php echo htmlspecialchars($_sv['name']); ?>">
                                <?php echo htmlspecialchars($_sv['name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td style="padding:2px 3px;">
                        <select id="er-stylist" class="ss-ec ss-ec-sel">
                            <option value="">— Stylist —</option>
                            <?php foreach ($ss_therapists_list as $_th): ?>
                            <option value="<?php echo (int)$_th['id']; ?>"
                                    data-name="<?php echo htmlspecialchars($_th['full_name']); ?>">
                                <?php echo htmlspecialchars($_th['full_name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td style="padding:2px 3px;"><input type="number" id="er-regular_price"  class="ss-ec ss-ec-num"     step="0.01" min="0" placeholder="0.00"></td>
                    <td style="padding:2px 3px;"><input type="number" id="er-promo_price"    class="ss-ec ss-ec-num"     step="0.01" min="0" placeholder="0.00"></td>
                    <td style="padding:2px 3px;"><input type="number" id="er-celeb_10"       class="ss-ec ss-ec-num"     step="0.01" min="0" placeholder="0.00"></td>
                    <td style="padding:2px 3px;">
                        <select id="er-disc_20_pwd_sel" class="ss-ec ss-ec-sel">
                            <option value="none">None</option>
                            <option value="valid">Valid 20%</option>
                        </select>
                    </td>
                    <td style="padding:2px 3px;"><input type="number" id="er-comm_30"        class="ss-ec ss-ec-num ss-ec-ro" step="0.01" readonly placeholder="0.00"></td>
                    <td style="padding:2px 3px;"><input type="number" id="er-comm_20"        class="ss-ec ss-ec-num ss-ec-ro" step="0.01" readonly placeholder="0.00"></td>
                    <td style="padding:2px 3px;"><input type="number" id="er-comm_15"        class="ss-ec ss-ec-num ss-ec-ro" step="0.01" readonly placeholder="0.00"></td>
                    <td style="padding:2px 3px;"><input type="number" id="er-comm_25"        class="ss-ec ss-ec-num ss-ec-ro" step="0.01" readonly placeholder="0.00"></td>
                    <td style="padding:2px 3px;">
                        <select id="er-disc_50_staff_sel" class="ss-ec ss-ec-sel">
                            <option value="none">None</option>
                            <option value="valid">Valid 50%</option>
                        </select>
                    </td>
                    <td style="padding:2px 3px;background:rgba(25,135,84,0.05);"><input type="number" id="er-net_sales" class="ss-ec ss-ec-num ss-ec-ro" step="0.01" readonly placeholder="0.00"></td>
                    <td style="padding:2px 3px;">
                        <select id="er-mop" class="ss-ec ss-ec-sel">
                            <option value="">— MOP —</option>
                            <?php foreach ($ss_mop_list as $_mop): ?>
                            <option value="<?php echo htmlspecialchars($_mop); ?>"><?php echo htmlspecialchars($_mop); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                    <td style="padding:2px 3px;"><input type="text"   id="er-remarks"        class="ss-ec"               placeholder="Remarks"></td>
                    <td style="padding:2px 3px;text-align:center;vertical-align:middle;">
                        <input type="checkbox" id="er-is_refund" style="width:14px;height:14px;cursor:pointer;">
                    </td>
                </tr>
                <tr style="background:#fdf8f0;border-bottom:2px solid var(--gold);">
                    <td colspan="20" style="padding:0.35rem 0.5rem;">
                        <div style="display:flex;align-items:center;gap:0.75rem;">
                            <button type="button" id="ss-add-btn" class="btn btn-primary btn-sm" style="font-weight:700;padding:0.35rem 1.1rem;">Add Row</button>
                            <button type="button" id="ss-cancel-edit" class="btn btn-secondary btn-sm"
                                    style="display:none;font-size:0.72rem;padding:0.3rem 0.7rem;"
                                    onclick="cancelEdit()">✕ Cancel</button>
                            <span id="ss-comm-note" style="font-size:0.72rem;color:var(--gray);font-style:italic;"></span>
                            <span id="ss-form-err"  style="display:none;color:#dc3545;font-size:0.78rem;font-weight:600;"></span>
                        </div>
                    </td>
                </tr>
            </tbody>
            <?php endif; ?>
            <tfoot id="ss-tfoot">
                <tr style="background:#5c3a1e;color:#fff;font-weight:700;">
                    <?php if (!$locked): ?><td></td><?php endif; ?>
                    <td colspan="15" style="padding:0.5rem 0.75rem;font-size:0.8rem;">TOTALS</td>
                    <td id="ss-totals-net" style="padding:0.5rem 0.5rem;text-align:right;font-size:0.88rem;background:rgba(255,255,255,0.12);">
                        ₱<?php echo number_format($spreadsheet_net_total,2); ?>
                    </td>
                    <td colspan="3"></td>
                </tr>
                <?php if ($spreadsheet_refund_total > 0): ?>
                <tr id="ss-refund-row" style="background:rgba(220,53,69,0.08);border-top:1px solid var(--border2);">
                    <?php if (!$locked): ?><td></td><?php endif; ?>
                    <td colspan="15" style="padding:0.4rem 0.75rem;font-size:0.78rem;color:#dc3545;font-weight:600;">↩ Refund Rows (deducted from Net Cash)</td>
                    <td id="ss-refund-total" style="padding:0.4rem 0.5rem;text-align:right;font-size:0.82rem;font-weight:700;color:#dc3545;">
                        ₱<?php echo number_format($spreadsheet_refund_total,2); ?>
                    </td>
                    <td colspan="3"></td>
                </tr>
                <?php endif; ?>
            </tfoot>
        </table>
    </div>
</div>

<style>
.ss-ec {
    width:100%; padding:0.22rem 0.3rem; border:1px solid transparent; border-radius:3px;
    background:transparent; color:var(--brown); font-size:0.74rem; box-sizing:border-box;
    transition:border-color 0.1s, background 0.1s;
}
.ss-ec:focus { border-color:var(--gold); outline:none; background:#fff; box-shadow:0 0 0 2px rgba(200,164,107,0.22); }
.ss-ec-num { text-align:right; font-family:monospace; }
.ss-ec-sel { cursor:pointer; }
.ss-ec-ro { opacity:0.65; cursor:not-allowed; background:rgba(0,0,0,0.03); }
.ss-ec-ro:focus { border-color:transparent; box-shadow:none; background:rgba(0,0,0,0.03); }
#ss-table thead th { color:#fff; font-weight:700; }
</style>
<script>
(function(){
    var CSRF       = <?php echo json_encode(generate_csrf_token()); ?>;
    var RDATE      = <?php echo json_encode($report_date); ?>;
    var IS_CASHIER = <?php echo is_cashier() ? 'true' : 'false'; ?>;
    var _rptLocked = <?php echo json_encode((bool)$locked); ?>;
    var _ssUnlocked= <?php echo json_encode($ss_unlocked); ?>;
    var _ssExpires = <?php echo json_encode((int)($_SESSION['ss_edit_expires'] ?? 0)); ?>;
    var SS_SERVICES    = <?php echo json_encode($ss_services_list,   JSON_HEX_TAG|JSON_HEX_APOS); ?>;
    var SS_THERAPISTS  = <?php echo json_encode($ss_therapists_list, JSON_HEX_TAG|JSON_HEX_APOS); ?>;
    var SS_MOP         = <?php echo json_encode($ss_mop_list,        JSON_HEX_TAG|JSON_HEX_APOS); ?>;
    var SS_COMMISSIONS = <?php echo json_encode($ss_commissions,     JSON_HEX_TAG|JSON_HEX_APOS); ?>;
    var SS_PACKAGES    = <?php echo json_encode((object)$ss_packages, JSON_HEX_TAG|JSON_HEX_APOS); ?>;

    function canEdit() {
        if (_rptLocked) return false;
        if (!IS_CASHIER) return true;
        return _ssUnlocked && (Math.floor(Date.now()/1000) < _ssExpires);
    }

    // ── Entry row element refs ───────────────────────────────────────────────
    var sfSvc    = document.getElementById('er-service');
    var sfStylist= document.getElementById('er-stylist');
    var sfRp     = document.getElementById('er-regular_price');
    var sfPromo  = document.getElementById('er-promo_price');
    var sfPwdSel = document.getElementById('er-disc_20_pwd_sel');
    var sfStfSel = document.getElementById('er-disc_50_staff_sel');
    var sfPwdHid = document.getElementById('er-disc_20_pwd');
    var sfStfHid = document.getElementById('er-disc_50_staff');
    var sfC30    = document.getElementById('er-comm_30');
    var sfC20    = document.getElementById('er-comm_20');
    var sfC15    = document.getElementById('er-comm_15');
    var sfC25    = document.getElementById('er-comm_25');
    var sfNet    = document.getElementById('er-net_sales');
    var commNote = document.getElementById('ss-comm-note');
    var _promoUserEdited = false;
    var _commUserEdited  = false;
    var _editingRowId    = null;

    // ── Auto-compute ─────────────────────────────────────────────────────────
    function recompute() {
        if (!sfRp) return;
        var rp     = parseFloat(sfRp.value) || 0;
        var pwdAmt = (sfPwdSel && sfPwdSel.value === 'valid') ? rp * 0.20 : 0;
        var stfAmt = (sfStfSel && sfStfSel.value === 'valid') ? rp * <?php echo STAFF_DISCOUNT_PCT; ?> / 100 : 0;
        if (sfPwdHid) sfPwdHid.value = pwdAmt.toFixed(2);
        if (sfStfHid) sfStfHid.value = stfAmt.toFixed(2);

        // Promo Price = Regular − pwd_amount − staff_amount (or = Regular if no discounts)
        var hasDist = pwdAmt > 0 || stfAmt > 0;
        if (sfPromo) {
            if (hasDist) {
                sfPromo.value    = (rp - pwdAmt - stfAmt).toFixed(2);
                sfPromo.readOnly = true;
                sfPromo.classList.add('ss-ec-ro');
            } else {
                sfPromo.readOnly = false;
                sfPromo.classList.remove('ss-ec-ro');
                if (!_promoUserEdited) sfPromo.value = rp > 0 ? rp.toFixed(2) : '';
            }
        }
        var promo = sfPromo ? (parseFloat(sfPromo.value) || 0) : 0;

        // Commission = Promo × rate% for this stylist+service
        var svcId  = sfSvc     ? (parseInt(sfSvc.value)    || 0) : 0;
        var stylId = sfStylist ? (parseInt(sfStylist.value) || 0) : 0;
        var pct = 0;
        var c30 = 0, c20 = 0, c15 = 0, c25 = 0, noteText = '';
        var pkgFields = null;
        if (svcId && stylId && Object.prototype.hasOwnProperty.call(SS_PACKAGES, svcId)) {
            // Package: each component pays its own rate on its own promo price.
            pkgFields = [];
            SS_PACKAGES[svcId].forEach(function(cp) {
                var r = SS_COMMISSIONS[stylId + '_' + cp.id] || 0;
                if (!r) return;
                var a = Math.round(cp.base * r) / 100;
                if      (r >= 28 && r <= 32) { c30 += a; pkgFields.push(sfC30); }
                else if (r >= 23 && r <= 27) { c25 += a; pkgFields.push(sfC25); }
                else if (r >= 18 && r <= 22) { c20 += a; pkgFields.push(sfC20); }
                else if (r >= 13 && r <= 17) { c15 += a; pkgFields.push(sfC15); }
                else                         { c30 += a; pkgFields.push(sfC30); }
            });
            pct = pkgFields.length ? 1 : 0;
            noteText = pkgFields.length ? 'package: per-service commission' : 'no commission set';
        } else if (svcId && stylId) {
            var key = stylId + '_' + svcId;
            if (Object.prototype.hasOwnProperty.call(SS_COMMISSIONS, key)) {
                pct = SS_COMMISSIONS[key];
                var amt = promo * pct / 100;
                if      (pct >= 28 && pct <= 32) { c30 = amt; }
                else if (pct >= 23 && pct <= 27) { c25 = amt; }
                else if (pct >= 18 && pct <= 22) { c20 = amt; }
                else if (pct >= 13 && pct <= 17) { c15 = amt; }
                else                             { c30 = amt; noteText = 'rate ' + pct + '%'; }
            } else { noteText = 'no commission set'; }
        }

        // Lock/unlock: only the field matching this therapist's rate is editable
        var activeField = null;
        if (pct >= 28 && pct <= 32)      activeField = sfC30;
        else if (pct >= 23 && pct <= 27) activeField = sfC25;
        else if (pct >= 18 && pct <= 22) activeField = sfC20;
        else if (pct >= 13 && pct <= 17) activeField = sfC15;
        else if (pct > 0)                activeField = sfC30; // fallback for non-standard rates

        [sfC30, sfC20, sfC15, sfC25].forEach(function(f) {
            if (!f) return;
            if (pkgFields ? pkgFields.indexOf(f) !== -1 : f === activeField) {
                f.readOnly = false;
                f.classList.remove('ss-ec-ro');
            } else {
                f.readOnly = true;
                f.classList.add('ss-ec-ro');
            }
        });

        // If no stylist/service selected yet, lock all four
        if (!svcId || !stylId || !pct) {
            [sfC30, sfC20, sfC15, sfC25].forEach(function(f) {
                if (f) { f.readOnly = true; f.classList.add('ss-ec-ro'); }
            });
        }

        if (!_commUserEdited) {
            if (sfC30) sfC30.value = c30.toFixed(2);
            if (sfC20) sfC20.value = c20.toFixed(2);
            if (sfC15) sfC15.value = c15.toFixed(2);
            if (sfC25) sfC25.value = c25.toFixed(2);
        }
        if (commNote) commNote.textContent = noteText;

        // Net Sales = Promo − commission (read actual field values to honour manual overrides)
        var actualC30 = parseFloat(sfC30 ? sfC30.value : 0) || 0;
        var actualC20 = parseFloat(sfC20 ? sfC20.value : 0) || 0;
        var actualC15 = parseFloat(sfC15 ? sfC15.value : 0) || 0;
        var actualC25 = parseFloat(sfC25 ? sfC25.value : 0) || 0;
        var net = promo - (actualC30 + actualC20 + actualC15 + actualC25);
        if (sfNet) sfNet.value = net.toFixed(2);
    }

    // ── Event wiring ─────────────────────────────────────────────────────────
    if (sfSvc) sfSvc.addEventListener('change', function() {
        _promoUserEdited = false; _commUserEdited = false;
        if (sfRp) {
            var opt = sfSvc.options[sfSvc.selectedIndex];
            var price = opt ? (parseFloat(opt.dataset.price) || 0) : 0;
            if (price > 0) sfRp.value = price.toFixed(2);
        }
        recompute();
    });
    if (sfStylist) sfStylist.addEventListener('change', function() { _commUserEdited = false; recompute(); });
    if (sfRp) sfRp.addEventListener('input', function() { _promoUserEdited = false; _commUserEdited = false; recompute(); });
    if (sfPromo) sfPromo.addEventListener('input', function() { _promoUserEdited = true; recompute(); });
    if (sfPwdSel) sfPwdSel.addEventListener('change', function() { _promoUserEdited = false; _commUserEdited = false; recompute(); });
    if (sfStfSel) sfStfSel.addEventListener('change', function() { _promoUserEdited = false; _commUserEdited = false; recompute(); });
    if (sfC30) sfC30.addEventListener('input', function() {
        if (!this.readOnly) { _commUserEdited = true; recompute(); }
    });
    if (sfC20) sfC20.addEventListener('input', function() {
        if (!this.readOnly) { _commUserEdited = true; recompute(); }
    });
    if (sfC15) sfC15.addEventListener('input', function() {
        if (!this.readOnly) { _commUserEdited = true; recompute(); }
    });
    if (sfC25) sfC25.addEventListener('input', function() {
        if (!this.readOnly) { _commUserEdited = true; recompute(); }
    });

    // ── Helpers ──────────────────────────────────────────────────────────────
    function fmtNum(n) { return (n % 1 ? n.toFixed(2) : n.toFixed(0)).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function gv(id) { var el=document.getElementById(id); return el ? el.value.trim() : ''; }
    function eH(s) { return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;'); }

    // ── Spa vs aesthetic slip series ─────────────────────────────────────────
    var SS_AES_IDS = <?php echo json_encode(array_map('intval', array_keys($ss_aes_ids ?? []))); ?>;
    function ssSlipKind(d) {
        var sid = parseInt(d.service_id, 10) || 0;
        if (sid) return SS_AES_IDS.indexOf(sid) >= 0 ? 'aes' : 'spa';
        return /diode|exilis|hifu|pico|carbon|drip|tightening|botox|filler|lemon bottle|tirzepatide|peptide|jawtox|gluta/i.test(d.service_name || '') ? 'aes' : 'spa';
    }
    var ssSlipFilter = 'all';
    function ssApplySlipFilter() {
        document.querySelectorAll('#ss-table tr.ss-row').forEach(function (tr) {
            tr.style.display = (ssSlipFilter === 'all' || tr.dataset.slipKind === ssSlipFilter) ? '' : 'none';
        });
    }
    document.querySelectorAll('[data-slipf]').forEach(function (b) {
        b.addEventListener('click', function () {
            ssSlipFilter = b.dataset.slipf;
            document.querySelectorAll('[data-slipf]').forEach(function (x) { x.classList.toggle('on', x === b); });
            ssApplySlipFilter();
        });
    });
    var _ssBody = document.querySelector('#ss-table tbody');
    if (_ssBody) new MutationObserver(function () { if (ssSlipFilter !== 'all') ssApplySlipFilter(); }).observe(_ssBody, { childList: true });
    function peso(v) { var n=parseFloat(v)||0; return n ? '₱'+fmtNum(n) : ''; }

    // ── Recalculate totals row + header count ────────────────────────────────
    function recalcTotals() {
        var rows = document.querySelectorAll('#ss-tbody tr.ss-row');
        var net = 0, refund = 0;
        rows.forEach(function(tr) {
            var nv = parseFloat(tr.dataset.netSales || '0') || 0;
            net += nv;
            if (tr.dataset.isRefund === '1') refund += nv;
        });
        var ntEl = document.getElementById('ss-totals-net');
        if (ntEl) ntEl.textContent = '₱' + fmtNum(net);
        var ntH = document.getElementById('ss-net-total');
        if (ntH) ntH.textContent = fmtNum(net);
        var cntEl = document.getElementById('ss-row-count');
        if (cntEl) cntEl.innerHTML = rows.length + ' rows &nbsp;|&nbsp; Net Sales: ₱<span id="ss-net-total">' + fmtNum(net) + '</span>';
        var refRow = document.getElementById('ss-refund-row');
        if (refund > 0) {
            if (!refRow) {
                refRow = document.createElement('tr');
                refRow.id = 'ss-refund-row';
                refRow.style.cssText = 'background:rgba(220,53,69,0.08);border-top:1px solid var(--border2);';
                var blank = _rptLocked ? '' : '<td></td>';
                refRow.innerHTML = blank +
                    '<td colspan="15" style="padding:0.4rem 0.75rem;font-size:0.78rem;color:#dc3545;font-weight:600;">↩ Refund Rows (deducted from Net Cash)</td>' +
                    '<td id="ss-refund-total" style="padding:0.4rem 0.5rem;text-align:right;font-size:0.82rem;font-weight:700;color:#dc3545;"></td>' +
                    '<td colspan="3"></td>';
                document.getElementById('ss-tfoot').appendChild(refRow);
            }
            refRow.style.display = '';
            var rtEl = document.getElementById('ss-refund-total');
            if (rtEl) rtEl.textContent = '₱' + fmtNum(refund);
        } else if (refRow) {
            refRow.style.display = 'none';
        }
    }

    // ── Build read-only preview <tr> after successful save ───────────────────
    function buildPreviewRow(d, rowId) {
        var isRef = d.is_refund === '1' || d.is_refund === 1;
        var tr = document.createElement('tr');
        tr.className = 'ss-row';
        tr.dataset.rowId        = rowId;
        tr.dataset.netSales     = parseFloat(d.net_sales) || 0;
        tr.dataset.isRefund     = isRef ? '1' : '0';
        tr.dataset.imported     = d.imported || '0';
        tr.dataset.timeIn       = d.time_in       || '';
        tr.dataset.timeOut      = d.time_out      || '';
        tr.dataset.slipNo       = d.slip_no       || '';
        tr.dataset.slipKind     = ssSlipKind(d);
        tr.dataset.clientName   = d.client_name   || '';
        tr.dataset.serviceId    = d.service_id    || '0';
        tr.dataset.serviceName  = d.service_name  || '';
        tr.dataset.therapistId  = d.therapist_id  || '0';
        tr.dataset.stylist      = d.stylist        || '';
        tr.dataset.regularPrice = d.regular_price  || '0';
        tr.dataset.promoPrice   = d.promo_price    || '0';
        tr.dataset.celeb10      = d.celeb_10       || '0';
        tr.dataset.disc20       = d.disc_20_pwd    || '0';
        tr.dataset.comm30       = d.comm_30        || '0';
        tr.dataset.comm20       = d.comm_20        || '0';
        tr.dataset.comm15       = d.comm_15        || '0';
        tr.dataset.comm25       = d.comm_25        || '0';
        tr.dataset.disc50       = d.disc_50_staff  || '0';
        tr.dataset.mop          = d.mode_of_payment || '';
        tr.dataset.remarks      = d.remarks        || '';
        tr.style.cssText        = (isRef ? 'background:rgba(220,53,69,0.04);' : '') + 'border-bottom:1px solid var(--border2);';
        var delCell = _rptLocked ? '' :
            '<td style="padding:2px 4px;vertical-align:middle;white-space:nowrap;">' +
            '<button class="btn btn-secondary btn-sm ss-edit-btn" style="font-size:0.65rem;padding:0.15rem 0.4rem;" title="Edit this row">Edit</button>' +
            '<button class="btn btn-danger btn-sm ss-del-btn" style="font-size:0.65rem;padding:0.15rem 0.4rem;">✕</button></td>';
        tr.innerHTML = delCell +
            '<td style="padding:0.3rem 0.5rem;white-space:nowrap;">'  + eH(d.time_in)         + '</td>' +
            '<td style="padding:0.3rem 0.5rem;white-space:nowrap;">'  + eH(d.time_out)        + '</td>' +
            '<td style="padding:0.3rem 0.5rem;font-family:monospace;white-space:nowrap;">'+ eH(d.slip_no) + '<span class="ss-slipk ' + tr.dataset.slipKind + '">' + (tr.dataset.slipKind === 'aes' ? 'AES' : 'SPA') + '</span></td>' +
            '<td style="padding:0.3rem 0.5rem;">'                      + eH(d.client_name)     + '</td>' +
            '<td style="padding:0.3rem 0.5rem;">'                      + eH(d.service_name)    + '</td>' +
            '<td style="padding:0.3rem 0.5rem;color:var(--gray);">'   + eH(d.stylist)         + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:right;color:var(--gray);">'           + peso(d.regular_price)  + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:right;font-weight:700;color:var(--brown);">' + peso(d.promo_price) + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);">'           + peso(d.celeb_10)       + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);">'           + peso(d.disc_20_pwd)    + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);">'           + peso(d.comm_30)        + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);">'           + peso(d.comm_20)        + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);">'           + peso(d.comm_15)        + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);">'           + peso(d.comm_25)        + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:right;color:var(--rust);">'           + peso(d.disc_50_staff)  + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:right;font-weight:700;background:rgba(25,135,84,0.05);color:' +
                (isRef ? '#dc3545' : '#198754') + ';">'                                         + peso(d.net_sales)      + '</td>' +
            '<td style="padding:0.3rem 0.5rem;">'                      + eH(d.mode_of_payment) + '</td>' +
            '<td style="padding:0.3rem 0.5rem;color:var(--gray);">'   + eH(d.remarks)         + '</td>' +
            '<td style="padding:0.3rem 0.5rem;text-align:center;">'   + (isRef ? '✓' : '')   + '</td>';
        if (!_rptLocked) { attachDel(tr); attachEdit(tr); }
        return tr;
    }

    // ── Delete handler ───────────────────────────────────────────────────────
    function attachDel(tr) {
        var btn = tr.querySelector('.ss-del-btn');
        if (!btn) return;
        if (!canEdit()) { btn.style.display = 'none'; return; }
        // Imported rows: hide delete button for cashier/receptionist users
        if (tr.dataset.imported === '1' && IS_CASHIER) { btn.style.display = 'none'; return; }
        btn.addEventListener('click', function() {
            var rid = tr.dataset.rowId;
            uiConfirm('Delete this row?').then(function(ok) {
                if (!ok) return;
                btn.disabled = true; btn.textContent = '…';
                var fd = new FormData();
                fd.append('action',     'delete_ss_row');
                fd.append('csrf_token', CSRF);
                fd.append('row_id',     rid);
                fetch('daily_report.php?date='+RDATE, {method:'POST',body:fd})
                    .then(function(r){return r.json();})
                    .then(function(j){
                        if (j.ok) { tr.remove(); recalcTotals(); }
                        else { btn.disabled = false; btn.textContent = '✕'; if (window.uiAlert) uiAlert((j.msg||'Delete failed')); }
                    })
                    .catch(function() { btn.disabled = false; btn.textContent = '✕'; });
            });
        });
    }
    document.querySelectorAll('#ss-tbody tr.ss-row').forEach(function(tr) {
        attachDel(tr); attachEdit(tr);
    });

    // ── Edit handler ─────────────────────────────────────────────────────────
    function attachEdit(tr) {
        var btn = tr.querySelector('.ss-edit-btn');
        if (!btn) return;
        btn.addEventListener('click', function() {
            if (!canEdit()) return;
            var d = tr.dataset;
            _editingRowId = parseInt(d.rowId);

            var sf = function(id, val) { var el=document.getElementById(id); if(el) el.value=val; };
            sf('er-time_in',       d.timeIn       || '');
            sf('er-time_out',      d.timeOut      || '');
            sf('er-slip_no',       d.slipNo       || '');
            sf('er-client_name',   d.clientName   || '');
            sf('er-regular_price', parseFloat(d.regularPrice) > 0 ? d.regularPrice : '');
            sf('er-promo_price',   parseFloat(d.promoPrice)   > 0 ? d.promoPrice   : '');
            sf('er-celeb_10',      parseFloat(d.celeb10)      > 0 ? d.celeb10      : '');
            sf('er-comm_30',       parseFloat(d.comm30)       > 0 ? d.comm30       : '');
            sf('er-comm_20',       parseFloat(d.comm20)       > 0 ? d.comm20       : '');
            sf('er-comm_15',       parseFloat(d.comm15)       > 0 ? d.comm15       : '');
            sf('er-comm_25',       parseFloat(d.comm25)       > 0 ? d.comm25       : '');
            sf('er-net_sales',     d.netSales || '');
            sf('er-remarks',       d.remarks  || '');
            sf('er-mop',           d.mop      || '');

            // Service dropdown
            if (sfSvc) {
                sfSvc.value = d.serviceId;
                if (String(sfSvc.value) !== String(d.serviceId) && d.serviceName) {
                    var opt = document.createElement('option');
                    opt.value = d.serviceId;
                    opt.textContent = d.serviceName + ' (archived)';
                    sfSvc.appendChild(opt);
                    sfSvc.value = d.serviceId;
                }
            }
            // Therapist dropdown
            if (sfStylist) sfStylist.value = d.therapistId;
            // Discount dropdowns
            if (sfPwdSel) sfPwdSel.value = parseFloat(d.disc20) > 0 ? 'valid' : 'none';
            if (sfStfSel) sfStfSel.value = parseFloat(d.disc50) > 0 ? 'valid' : 'none';
            // Refund checkbox
            var refChk = document.getElementById('er-is_refund');
            if (refChk) refChk.checked = d.isRefund === '1';
            // Keep manually-entered values intact (prevent recompute overwrite)
            _commUserEdited  = true;
            _promoUserEdited = true;
            // Unlock all commission fields so admin can adjust
            [sfC30, sfC20, sfC15, sfC25].forEach(function(f) {
                if (f) { f.readOnly = false; f.classList.remove('ss-ec-ro'); }
            });
            // UI state
            var addBtn = document.getElementById('ss-add-btn');
            if (addBtn) addBtn.textContent = 'Save Edit';
            var cancelBtn = document.getElementById('ss-cancel-edit');
            if (cancelBtn) cancelBtn.style.display = 'inline-flex';
            document.querySelectorAll('.ss-row').forEach(function(r) {
                r.style.opacity = r === tr ? '1' : '0.4';
            });
            var entryRow = document.getElementById('ss-entry-row');
            if (entryRow) entryRow.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
    }

    // ── "Add Row" ────────────────────────────────────────────────────────────
    var addBtn = document.getElementById('ss-add-btn');
    if (addBtn) {
        addBtn.addEventListener('click', function() {
            if (!canEdit()) return;
            var errEl = document.getElementById('ss-form-err');
            errEl.style.display = 'none';

            if (!sfSvc || !sfSvc.value) {
                errEl.textContent   = 'Please select a Service.';
                errEl.style.display = 'block';
                if (sfSvc) sfSvc.focus();
                return;
            }

            var svcOpt  = sfSvc.options[sfSvc.selectedIndex];
            var stylOpt = sfStylist && sfStylist.value ? sfStylist.options[sfStylist.selectedIndex] : null;
            var mopSel  = document.getElementById('er-mop');
            var rowCount= document.querySelectorAll('#ss-tbody tr.ss-row').length;

            var fd = new FormData();
            fd.append('action',          'save_ss_row');
            fd.append('csrf_token',      CSRF);
            fd.append('row_id',          _editingRowId ? String(_editingRowId) : '0');
            fd.append('row_order',       String(rowCount + 1));
            fd.append('time_in',         gv('er-time_in'));
            fd.append('time_out',        gv('er-time_out'));
            fd.append('slip_no',         gv('er-slip_no'));
            fd.append('client_name',     gv('er-client_name'));
            fd.append('service_name',    svcOpt.dataset.name || svcOpt.text);
            fd.append('service_id',      sfSvc.value);
            fd.append('stylist',         stylOpt ? (stylOpt.dataset.name || stylOpt.text) : '');
            fd.append('therapist_id',    sfStylist ? (sfStylist.value || '0') : '0');
            fd.append('regular_price',   gv('er-regular_price')  || '0');
            fd.append('promo_price',     gv('er-promo_price')    || '0');
            fd.append('celeb_10',        gv('er-celeb_10')       || '0');
            fd.append('disc_20_pwd',     gv('er-disc_20_pwd')    || '0');
            fd.append('comm_30',         gv('er-comm_30')        || '0');
            fd.append('comm_20',         gv('er-comm_20')        || '0');
            fd.append('comm_15',         gv('er-comm_15')        || '0');
            fd.append('comm_25',         gv('er-comm_25')        || '0');
            fd.append('disc_50_staff',   gv('er-disc_50_staff')  || '0');
            fd.append('net_sales',       gv('er-net_sales')      || '0');
            fd.append('mode_of_payment', mopSel ? mopSel.value : '');
            fd.append('remarks',         gv('er-remarks'));
            fd.append('is_refund',       document.getElementById('er-is_refund').checked ? '1' : '0');

            addBtn.disabled    = true;
            addBtn.textContent = 'Saving…';

            fetch('daily_report.php?date='+RDATE, {method:'POST',body:fd})
                .then(function(r){return r.json();})
                .then(function(j){
                    addBtn.disabled = false;
                    if (!j.ok) {
                        addBtn.textContent  = _editingRowId ? 'Save Edit' : 'Add Row';
                        errEl.textContent   = (j.msg||'Save failed.');
                        errEl.style.display = 'block';
                        return;
                    }
                    var d = {
                        time_in:         gv('er-time_in'),
                        time_out:        gv('er-time_out'),
                        slip_no:         gv('er-slip_no'),
                        client_name:     gv('er-client_name'),
                        service_name:    svcOpt.dataset.name || svcOpt.text,
                        service_id:      sfSvc ? (sfSvc.value || '0') : '0',
                        stylist:         stylOpt ? (stylOpt.dataset.name || stylOpt.text) : '',
                        therapist_id:    sfStylist ? (sfStylist.value || '0') : '0',
                        regular_price:   gv('er-regular_price'),
                        promo_price:     gv('er-promo_price'),
                        celeb_10:        gv('er-celeb_10'),
                        disc_20_pwd:     gv('er-disc_20_pwd'),
                        comm_30:         gv('er-comm_30'),
                        comm_20:         gv('er-comm_20'),
                        comm_15:         gv('er-comm_15'),
                        comm_25:         gv('er-comm_25'),
                        disc_50_staff:   gv('er-disc_50_staff'),
                        net_sales:       gv('er-net_sales'),
                        mode_of_payment: mopSel ? mopSel.value : '',
                        remarks:         gv('er-remarks'),
                        is_refund:       document.getElementById('er-is_refund').checked ? '1' : '0'
                    };
                    if (_editingRowId) {
                        // Replace the existing row in the table
                        var existingRow = document.querySelector('#ss-tbody tr.ss-row[data-row-id="'+_editingRowId+'"]');
                        if (existingRow) {
                            d.imported = existingRow.dataset.imported || '0';
                            var newRow = buildPreviewRow(d, _editingRowId);
                            existingRow.parentNode.replaceChild(newRow, existingRow);
                        }
                        // Reset edit state
                        _editingRowId = null;
                        addBtn.textContent = 'Add Row';
                        var cancelBtn = document.getElementById('ss-cancel-edit');
                        if (cancelBtn) cancelBtn.style.display = 'none';
                        document.querySelectorAll('.ss-row').forEach(function(r) { r.style.opacity = '1'; });
                    } else {
                        // Append new row
                        var emptyRow = document.getElementById('ss-empty-row');
                        if (emptyRow) emptyRow.remove();
                        document.getElementById('ss-tbody').appendChild(buildPreviewRow(d, j.row_id));
                        addBtn.textContent = 'Add Row';
                    }
                    recalcTotals();
                    // Clear entry row for next entry
                    ['er-time_in','er-time_out','er-slip_no','er-client_name',
                     'er-regular_price','er-celeb_10','er-remarks'].forEach(function(id){
                        var el=document.getElementById(id); if(el) el.value='';
                    });
                    if (sfSvc)    sfSvc.selectedIndex    = 0;
                    if (sfStylist)sfStylist.selectedIndex = 0;
                    if (mopSel)   mopSel.selectedIndex    = 0;
                    if (sfPwdSel) sfPwdSel.selectedIndex  = 0;
                    if (sfStfSel) sfStfSel.selectedIndex  = 0;
                    if (sfPwdHid) sfPwdHid.value = '0';
                    if (sfStfHid) sfStfHid.value = '0';
                    if (sfPromo)  { sfPromo.value=''; sfPromo.readOnly=false; sfPromo.classList.remove('ss-ec-ro'); }
                    if (sfC30) sfC30.value=''; if (sfC20) sfC20.value=''; if (sfC15) sfC15.value=''; if (sfC25) sfC25.value='';
                    if (sfC30) { sfC30.readOnly = true; sfC30.classList.add('ss-ec-ro'); }
                    if (sfC20) { sfC20.readOnly = true; sfC20.classList.add('ss-ec-ro'); }
                    if (sfC15) { sfC15.readOnly = true; sfC15.classList.add('ss-ec-ro'); }
                    if (sfC25) { sfC25.readOnly = true; sfC25.classList.add('ss-ec-ro'); }
                    if (sfNet)    sfNet.value='';
                    if (commNote) commNote.textContent='';
                    _promoUserEdited = false;
                    _commUserEdited  = false;
                    var refEl = document.getElementById('er-is_refund');
                    if (refEl) refEl.checked = false;
                    if (sfSvc) sfSvc.focus();
                })
                .catch(function(e){
                    addBtn.disabled    = false;
                    addBtn.textContent = _editingRowId ? 'Save Edit' : 'Add Row';
                    errEl.textContent   = 'Network error.';
                    errEl.style.display = 'block';
                    console.error('SS add', e);
                });
        });
    }

    // ── Cancel edit ──────────────────────────────────────────────────────────
    function cancelEdit() {
        _editingRowId = null;
        ['er-time_in','er-time_out','er-slip_no','er-client_name',
         'er-regular_price','er-celeb_10','er-remarks'].forEach(function(id) {
            var el = document.getElementById(id); if (el) el.value = '';
        });
        if (sfSvc)    sfSvc.selectedIndex     = 0;
        if (sfStylist)sfStylist.selectedIndex  = 0;
        var _ms = document.getElementById('er-mop'); if (_ms) _ms.selectedIndex = 0;
        if (sfPwdSel) sfPwdSel.selectedIndex   = 0;
        if (sfStfSel) sfStfSel.selectedIndex   = 0;
        if (sfPwdHid) sfPwdHid.value = '0';
        if (sfStfHid) sfStfHid.value = '0';
        if (sfPromo)  { sfPromo.value = ''; sfPromo.readOnly = false; sfPromo.classList.remove('ss-ec-ro'); }
        if (sfC30) { sfC30.value = ''; sfC30.readOnly = true; sfC30.classList.add('ss-ec-ro'); }
        if (sfC20) { sfC20.value = ''; sfC20.readOnly = true; sfC20.classList.add('ss-ec-ro'); }
        if (sfC15) { sfC15.value = ''; sfC15.readOnly = true; sfC15.classList.add('ss-ec-ro'); }
        if (sfC25) { sfC25.value = ''; sfC25.readOnly = true; sfC25.classList.add('ss-ec-ro'); }
        if (sfNet)    sfNet.value = '';
        if (commNote) commNote.textContent = '';
        _promoUserEdited = false;
        _commUserEdited  = false;
        var refEl = document.getElementById('er-is_refund');
        if (refEl) refEl.checked = false;
        var addBtn = document.getElementById('ss-add-btn');
        if (addBtn) addBtn.textContent = 'Add Row';
        var cancelBtn = document.getElementById('ss-cancel-edit');
        if (cancelBtn) cancelBtn.style.display = 'none';
        document.querySelectorAll('.ss-row').forEach(function(r) { r.style.opacity = '1'; });
    }
    window.cancelEdit = cancelEdit;

    // ── PIN unlock (cashier path) ────────────────────────────────────────────
    var unlockBtn = document.getElementById('ss-unlock-btn');
    if (unlockBtn) {
        unlockBtn.addEventListener('click', function(){
            window._pgmCallback = function(pin){
                var fd=new FormData();
                fd.append('action',     'unlock_ss_edit');
                fd.append('csrf_token', CSRF);
                fd.append('pin',        pin);
                fetch('daily_report.php?date='+RDATE,{method:'POST',body:fd})
                    .then(function(r){return r.json();})
                    .then(function(j){
                        if (j.ok) {
                            window.location.href='daily_report.php?date='+RDATE+'&tab=spreadsheet';
                        } else {
                            if(window.uiAlert) uiAlert((j.msg||'Invalid PIN'));
                        }
                    });
            };
            document.getElementById('pgm-label').textContent='Unlock Spreadsheet Editing';
            document.getElementById('pgm-pin').value='';
            document.getElementById('pgm-error').textContent='';
            document.getElementById('pinGateModal').style.display='flex';
            setTimeout(function(){document.getElementById('pgm-pin').focus();},80);
        });
    }
})();
</script>

<!-- ══════════════════════════════════════════════════════════════════════════
     TAB: ANALYSIS
══════════════════════════════════════════════════════════════════════════ -->
<?php elseif ($active_tab === 'analysis'):
// WoW helper closures
$_wpct = fn($cur,$last) => ($last != 0) ? round(($cur - $last) / abs($last) * 100, 1) : null;
$_warr = function($pct) {
    if ($pct === null) return '<span style="color:var(--gray);font-size:0.72rem;">— no data</span>';
    $color = $pct >= 0 ? '#198754' : '#dc3545';
    $arrow = $pct >= 0 ? '▲' : '▼';
    return "<span style=\"color:{$color};font-weight:700;font-size:0.78rem;\">{$arrow} " . abs($pct) . "%</span>";
};
?>

<!-- KPI Snapshot ─────────────────────────────────────────────────────────── -->
<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:1rem;margin-bottom:1.5rem;">
<?php
$_kpis = [
    ['Gross Sales',        $gross_sales,      $wow['gross_sales'],       true,  '#198754'],
    ['Net Sales',          $net_sales,        $wow['net_sales'],         true,  'var(--brown)'],
    ['Transactions',       $transaction_count,$wow['transaction_count'], false, 'var(--brown)'],
    ['Avg. Check',         $avg_check,        $wow['avg_check'],         true,  'var(--brown)'],
    ['Guests Served',      $guests_served,    $wow['guests_served'],     false, 'var(--brown)'],
    ['Cash Over / Short',  $short_over,       null,                      true,  $short_over >= 0 ? '#198754' : '#dc3545'],
];
foreach ($_kpis as [$_kl, $_kv, $_kw, $_is_money, $_kc]):
    $_pct  = $_kw !== null ? $_wpct($_kv, $_kw) : null;
?>
<div style="background:var(--bg3);border:1px solid var(--border2);border-radius:12px;padding:1.1rem 1.25rem;">
    <div style="font-size:0.68rem;font-weight:700;color:var(--gray);letter-spacing:0.06em;text-transform:uppercase;margin-bottom:0.3rem;"><?php echo $_kl; ?></div>
    <div style="font-size:1.55rem;font-weight:800;color:<?php echo $_kc; ?>;font-family:monospace;">
        <?php if ($_is_money): ?>
            <?php echo $_kv < 0 ? '(' : ''; ?>₱<?php echo number_format(abs($_kv), 2); ?><?php echo $_kv < 0 ? ')' : ''; ?>
        <?php else: ?>
            <?php echo number_format($_kv); ?>
        <?php endif; ?>
    </div>
    <div style="margin-top:0.3rem;display:flex;align-items:center;gap:0.4rem;">
        <?php echo $_warr($_pct); ?>
        <?php if ($_kw !== null): ?>
        <span style="color:var(--gray);font-size:0.68rem;">vs <?php echo date('M d', strtotime($wow_date)); ?><?php echo $_is_money ? ' ₱'.number_format($_kw,0) : ' '.number_format($_kw); ?></span>
        <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:1.25rem;margin-bottom:1.25rem;">

<!-- Sales Mix ─────────────────────────────────────────────────────────────── -->
<div class="panel">
    <div class="panel-header"><span class="panel-title">Sales Mix</span></div>
    <div class="panel-body" style="padding:1rem;">
    <?php
    $_total_gross = max(1, $gross_sales);
    $_mix = [
        ['Services',  $gross_sales - $addon_gross, 'var(--brown)'],
        ['Add-ons',   $addon_gross,                'var(--gold)'],
        ['Products',  $prod_sold_total,             '#198754'],
    ];
    foreach ($_mix as [$_ml, $_mv, $_mc]):
        $_pct_bar = min(100, round($_mv / $_total_gross * 100, 1));
    ?>
    <div style="margin-bottom:0.85rem;">
        <div style="display:flex;justify-content:space-between;font-size:0.82rem;margin-bottom:3px;">
            <span style="font-weight:600;color:var(--brown);"><?php echo $_ml; ?></span>
            <span style="color:<?php echo $_mc; ?>;font-weight:700;font-family:monospace;">₱<?php echo number_format($_mv,2); ?> <span style="color:var(--gray);font-weight:400;">(<?php echo $_pct_bar; ?>%)</span></span>
        </div>
        <div style="background:var(--border2);border-radius:6px;height:10px;overflow:hidden;">
            <div style="background:<?php echo $_mc; ?>;width:<?php echo $_pct_bar; ?>%;height:100%;border-radius:6px;transition:width 0.4s;"></div>
        </div>
    </div>
    <?php endforeach; ?>
    </div>
</div>

<!-- Payment Mix ───────────────────────────────────────────────────────────── -->
<div class="panel">
    <div class="panel-header"><span class="panel-title">Payment Mix</span></div>
    <div class="panel-body" style="padding:1rem;">
    <?php
    $_pm_display = [
        ['Cash',        ($pm_totals['cash']  ?? 0), '#198754'],
        ['GCash',       $gcash_total,               '#0070f3'],
        ['Maya',        $maya_total,                '#9333ea'],
        ['QR PH',       $qrph_total,                '#0891b2'],
        ['Card / Bank', $card_total,                '#f59e0b'],
        ['Online',      $online_total,              '#6b7280'],
    ];
    $_pm_total = max(1, array_sum(array_column($_pm_display, 1)));
    foreach ($_pm_display as [$_pml, $_pmv, $_pmc]):
        if ($_pmv <= 0) continue;
        $_pct_bar = min(100, round($_pmv / $_pm_total * 100, 1));
    ?>
    <div style="margin-bottom:0.85rem;">
        <div style="display:flex;justify-content:space-between;font-size:0.82rem;margin-bottom:3px;">
            <span style="font-weight:600;color:var(--brown);"><?php echo $_pml; ?></span>
            <span style="color:<?php echo $_pmc; ?>;font-weight:700;font-family:monospace;">₱<?php echo number_format($_pmv,2); ?> <span style="color:var(--gray);font-weight:400;">(<?php echo $_pct_bar; ?>%)</span></span>
        </div>
        <div style="background:var(--border2);border-radius:6px;height:10px;overflow:hidden;">
            <div style="background:<?php echo $_pmc; ?>;width:<?php echo $_pct_bar; ?>%;height:100%;border-radius:6px;"></div>
        </div>
    </div>
    <?php endforeach; ?>
    </div>
</div>

</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:1.25rem;margin-bottom:1.25rem;">

<!-- Daypart Performance ───────────────────────────────────────────────────── -->
<div class="panel">
    <div class="panel-header"><span class="panel-title">Daypart Performance</span></div>
    <div class="panel-body" style="padding:0;">
        <table style="width:100%;border-collapse:collapse;font-size:0.85rem;">
            <thead><tr style="background:var(--bg3);">
                <th style="padding:7px 10px;text-align:left;font-size:0.78rem;color:var(--gray);">Period</th>
                <th style="padding:7px 10px;text-align:left;font-size:0.78rem;color:var(--gray);">Time</th>
                <th style="padding:7px 10px;text-align:center;font-size:0.78rem;color:var(--gray);">Txns</th>
                <th style="padding:7px 10px;text-align:right;font-size:0.78rem;color:var(--gray);">Revenue</th>
            </tr></thead>
            <tbody>
            <?php foreach ($daypart_data as $_dpk => $_dpv): ?>
            <tr style="border-bottom:1px solid var(--border2);">
                <td style="padding:7px 10px;font-weight:600;"><?php echo $_dpk; ?></td>
                <td style="padding:7px 10px;font-size:0.75rem;color:var(--gray);"><?php echo $_dpv['label']; ?></td>
                <td style="padding:7px 10px;text-align:center;"><?php echo $_dpv['txn_count']; ?></td>
                <td style="padding:7px 10px;text-align:right;font-weight:700;color:var(--brown);font-family:monospace;">₱<?php echo number_format($_dpv['revenue'],2); ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Top Services ──────────────────────────────────────────────────────────── -->
<div class="panel">
    <div class="panel-header"><span class="panel-title">Top Services</span></div>
    <div class="panel-body" style="padding:0;">
        <?php if (empty($top_services)): ?>
        <p style="padding:1rem;color:var(--gray);font-size:0.85rem;">No service data.</p>
        <?php else:
        $_top_max = max(1, floatval($top_services[0]['revenue']));
        foreach ($top_services as $_ti => $_ts_row):
            $_ts_pct = min(100, round(floatval($_ts_row['revenue']) / $_top_max * 100));
        ?>
        <div style="padding:0.65rem 1rem;border-bottom:1px solid var(--border2);">
            <div style="display:flex;justify-content:space-between;font-size:0.82rem;margin-bottom:3px;">
                <span style="font-weight:600;color:var(--brown);"><?php echo htmlspecialchars($_ts_row['service_name']); ?></span>
                <span style="font-family:monospace;font-weight:700;color:#198754;">₱<?php echo number_format($_ts_row['revenue'],2); ?></span>
            </div>
            <div style="display:flex;align-items:center;gap:0.5rem;">
                <div style="flex:1;background:var(--border2);border-radius:4px;height:6px;">
                    <div style="background:var(--brown);width:<?php echo $_ts_pct; ?>%;height:100%;border-radius:4px;"></div>
                </div>
                <span style="font-size:0.72rem;color:var(--gray);"><?php echo $_ts_row['txn_count']; ?> txns</span>
            </div>
        </div>
        <?php endforeach; endif; ?>
    </div>
</div>

</div>

<!-- Therapist Productivity ─────────────────────────────────────────────────── -->
<div class="panel" style="margin-bottom:1.25rem;">
    <div class="panel-header"><span class="panel-title">Therapist Productivity</span></div>
    <div class="panel-body" style="padding:0;">
        <?php if (empty($therapist_stats)): ?>
        <p style="padding:1rem;color:var(--gray);font-size:0.85rem;">No therapist data.</p>
        <?php else: ?>
        <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;font-size:0.85rem;min-width:500px;">
            <thead><tr style="background:var(--bg3);">
                <th style="padding:7px 10px;text-align:left;">Therapist</th>
                <th style="padding:7px 10px;text-align:center;">Services</th>
                <th style="padding:7px 10px;text-align:right;">Revenue</th>
                <th style="padding:7px 10px;text-align:right;">Commission</th>
                <th style="padding:7px 10px;text-align:right;">Net to Salon</th>
            </tr></thead>
            <tbody>
            <?php foreach ($therapist_stats as $_thr): ?>
            <tr style="border-bottom:1px solid var(--border2);">
                <td style="padding:7px 10px;font-weight:600;"><?php echo htmlspecialchars($_thr['full_name']); ?></td>
                <td style="padding:7px 10px;text-align:center;"><?php echo intval($_thr['svc_count']); ?></td>
                <td style="padding:7px 10px;text-align:right;font-family:monospace;font-weight:700;color:var(--brown);">₱<?php echo number_format($_thr['revenue'],2); ?></td>
                <td style="padding:7px 10px;text-align:right;font-family:monospace;color:var(--rust);">₱<?php echo number_format($_thr['commission'],2); ?></td>
                <td style="padding:7px 10px;text-align:right;font-family:monospace;font-weight:700;color:#198754;">₱<?php echo number_format($_thr['revenue'] - $_thr['commission'],2); ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot><tr style="background:var(--bg3);font-weight:700;border-top:2px solid var(--border2);">
                <td style="padding:7px 10px;">Totals</td>
                <td style="padding:7px 10px;text-align:center;"><?php echo array_sum(array_column($therapist_stats,'svc_count')); ?></td>
                <td style="padding:7px 10px;text-align:right;font-family:monospace;color:var(--brown);">₱<?php echo number_format(array_sum(array_column($therapist_stats,'revenue')),2); ?></td>
                <td style="padding:7px 10px;text-align:right;font-family:monospace;color:var(--rust);">₱<?php echo number_format(array_sum(array_column($therapist_stats,'commission')),2); ?></td>
                <td style="padding:7px 10px;text-align:right;font-family:monospace;color:#198754;">₱<?php echo number_format(array_sum(array_column($therapist_stats,'revenue')) - array_sum(array_column($therapist_stats,'commission')),2); ?></td>
            </tr></tfoot>
        </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Discount Impact ───────────────────────────────────────────────────────── -->
<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:1rem;">
<?php
$_disc_kpis = [
    ['Total Discounts Given', '₱'.number_format($total_discounts,2), 'var(--rust)'],
    ['% of Gross Sales',      $discount_pct_of_gross.'%',             $discount_pct_of_gross > 10 ? '#dc3545' : 'var(--brown)'],
    ['Influencer Comp Cost',  '₱'.number_format($influencer_comp_total,2), 'var(--rust)'],
];
foreach ($_disc_kpis as [$_dl, $_dv, $_dc]):
?>
<div style="background:var(--bg3);border:1px solid var(--border2);border-radius:12px;padding:1rem 1.25rem;text-align:center;">
    <div style="font-size:0.68rem;font-weight:700;color:var(--gray);letter-spacing:0.06em;text-transform:uppercase;margin-bottom:0.4rem;"><?php echo $_dl; ?></div>
    <div style="font-size:1.4rem;font-weight:800;color:<?php echo $_dc; ?>;font-family:monospace;"><?php echo $_dv; ?></div>
</div>
<?php endforeach; ?>
</div>

<?php endif; ?>

<script>
(function () {
    var serverNetCash = <?php echo json_encode((float)$net_cash); ?>;

    function fmtMoney(n) {
        return n.toLocaleString('en-PH', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    }

    function sumDenomInputs(prefix) {
        var total = 0;
        document.querySelectorAll('input[name^="' + prefix + '_denom_"]').forEach(function(inp) {
            var d = parseFloat(inp.name.replace(prefix + '_denom_', '')) || 0;
            var q = Math.max(0, parseInt(inp.value) || 0);
            total += d * q;
        });
        return total;
    }

    // Recalculate SHORT / OVER live
    function recalcShortOver() {
        var closingTotal = sumDenomInputs('closing');
        var shortOver    = closingTotal - serverNetCash;
        var isOver = shortOver >= 0;
        var soRow = document.getElementById('live-short-over');
        var soVal = document.getElementById('live-short-over-val');
        if (soRow) soRow.style.background = isOver ? 'rgba(25,135,84,0.1)' : 'rgba(220,53,69,0.1)';
        if (soVal) {
            soVal.style.color = isOver ? '#198754' : '#dc3545';
            soVal.textContent = shortOver < 0
                ? '(₱' + fmtMoney(Math.abs(shortOver)) + ')'
                : '₱' + fmtMoney(shortOver);
        }
    }
    window.recalcShortOver = recalcShortOver;

    window.updateDenomTotal = function (input, denom, dtype) {
        // 1. Per-row subtotal for this denomination
        var qty = Math.max(0, parseInt(input.value) || 0);
        var rowCell = document.getElementById(dtype + '-denom-total-' + denom);
        if (rowCell) rowCell.textContent = '₱' + fmtMoney(denom * qty);

        // 2. Grand total for this type
        var typeTotal = sumDenomInputs(dtype);
        var grandEl = document.getElementById(dtype + '-grand-total');
        if (grandEl) grandEl.textContent = '₱' + fmtMoney(typeTotal);

        // 3. If closing, sync COH header input and live-coh display
        if (dtype === 'closing') {
            var cohInput = document.getElementById('coh-input');
            if (cohInput) cohInput.value = typeTotal.toFixed(2);
            var cohVal = document.getElementById('live-coh-val');
            if (cohVal) cohVal.textContent = '₱' + fmtMoney(typeTotal);
        }

        // 4. SHORT / OVER — delegates to shared function that reads #opening-coh
        recalcShortOver();
    };
}());
</script>

<?php require_once 'admin_footer.php'; ?>
