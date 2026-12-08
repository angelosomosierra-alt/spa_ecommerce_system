<?php
/**
 * _needs_attention.php
 * ─────────────────────────────────────────────────────────────────────────────
 * Dashboard "Needs Attention" card: online bookings still missing a
 * therapist (same definition admin/appointments.php uses for its own
 * "Needs therapist" pending-card badge: status = pending and fewer
 * therapists assigned than people_count). Surfaced right on the Dashboard,
 * above the Live Resource Grid, instead of only inside Appointments'
 * pending column -- a booking with no resource_id yet never appears on the
 * resource grid, so without this card it's invisible until someone opens
 * Appointments.
 *
 * Polled every 5s by admin/needs_attention_ajax.php (see the JS in
 * admin/index.php) so a new online booking shows up without a page reload.
 * Clicking a card or its button opens the same booking drawer as everywhere
 * else (_appt_desk.php's openApptPanel) -- no booking logic duplicated here.
 */

if (!function_exists('render_needs_attention_html')) {
function render_needs_attention_html(mysqli $conn): string {
    $rows = $conn->query("
        SELECT a.id, a.appointment_date, a.people_count, a.charged_price,
               s.name AS service_name, COALESCE(a.duration_minutes, s.session_time, 60) AS mins,
               COALESCE(o.customer_name, u.full_name) AS customer,
               o.payment_status, o.final_amount, o.total_amount,
               (SELECT COUNT(*) FROM appointment_therapists at2 WHERE at2.appointment_id = a.id AND at2.therapist_id IS NOT NULL) AS t_count
        FROM appointments a
        JOIN services s ON s.id = a.service_id
        LEFT JOIN order_items oi ON oi.id = a.order_item_id
        LEFT JOIN orders o ON o.id = oi.order_id
        LEFT JOIN users u ON u.id = a.user_id
        WHERE a.status = 'pending'
        HAVING t_count < GREATEST(1, a.people_count)
        ORDER BY a.appointment_date ASC
    ")->fetch_all(MYSQLI_ASSOC);

    ob_start();
    if (empty($rows)) { ?>
    <div class="panel" id="needsAttentionCard" style="margin-bottom:1.5rem;">
        <div class="panel-body" style="padding:0.9rem 1.1rem;display:flex;align-items:center;gap:0.6rem;">
            <span style="width:9px;height:9px;border-radius:50%;background:var(--green);flex-shrink:0;"></span>
            <span style="font-size:0.82rem;color:var(--gray);">All caught up &mdash; no online bookings waiting for a therapist or room.</span>
        </div>
    </div>
    <?php } else {
        $shown = array_slice($rows, 0, 3);
        ?>
    <div class="panel" id="needsAttentionCard" style="margin-bottom:1.5rem;border:1px solid #f0c987;">
        <div class="panel-header">
            <span style="width:9px;height:9px;border-radius:50%;background:#c9682c;display:inline-block;margin-right:0.5rem;box-shadow:0 0 0 4px rgba(201,104,44,0.15);"></span>
            <span class="panel-title" style="color:#92400e;">Needs a therapist &amp; room</span>
            <span style="margin-left:auto;background:#c9682c;color:#fff;font-size:0.72rem;font-weight:800;border-radius:999px;min-width:20px;height:20px;display:inline-flex;align-items:center;justify-content:center;padding:0 6px;"><?php echo count($rows); ?></span>
        </div>
        <div class="panel-body" style="padding:0.75rem;">
            <?php foreach ($shown as $r):
                $amt = (float)($r['final_amount'] ?: $r['total_amount'] ?: $r['charged_price']);
                $paid = ($r['payment_status'] ?? '') === 'paid';
            ?>
            <button type="button" class="na-item-btn" data-appt="<?php echo (int)$r['id']; ?>"
                    style="display:block;width:100%;text-align:left;border:1px solid var(--border2);border-left:3px solid #c9682c;
                           border-radius:10px;padding:0.65rem 0.8rem;margin-bottom:0.5rem;background:var(--bg3);cursor:pointer;font:inherit;color:inherit;">
                <div style="display:flex;justify-content:space-between;gap:0.5rem;align-items:baseline;">
                    <span style="font-weight:800;font-size:0.88rem;"><?php echo date('g:i A', strtotime($r['appointment_date'])); ?></span>
                    <span style="font-size:0.66rem;font-weight:700;background:var(--bg);color:var(--gray);padding:0.15rem 0.5rem;border-radius:999px;">Online</span>
                </div>
                <div style="font-weight:700;font-size:0.85rem;margin:0.15rem 0 0.1rem;"><?php echo htmlspecialchars($r['customer'] ?: 'Customer'); ?></div>
                <div style="font-size:0.78rem;color:var(--gray);margin-bottom:0.4rem;"><?php echo htmlspecialchars($r['service_name']); ?> &middot; <?php echo (int)$r['mins']; ?>m</div>
                <div style="display:flex;gap:0.35rem;flex-wrap:wrap;">
                    <span style="font-size:0.66rem;font-weight:700;background:#fde2e2;color:#9c2b2b;padding:0.15rem 0.5rem;border-radius:999px;">No therapist yet</span>
                    <?php if ($paid): ?>
                    <span style="font-size:0.66rem;font-weight:700;background:#dcfce7;color:#166534;padding:0.15rem 0.5rem;border-radius:999px;">Paid</span>
                    <?php elseif ($amt > 0): ?>
                    <span style="font-size:0.66rem;font-weight:700;background:#fdedc7;color:#8a5a06;padding:0.15rem 0.5rem;border-radius:999px;">Unpaid &#8369;<?php echo number_format($amt, $amt % 1 ? 2 : 0); ?></span>
                    <?php endif; ?>
                </div>
            </button>
            <?php endforeach; ?>
            <?php if (count($rows) > count($shown)): ?>
            <a href="appointments.php" style="display:block;text-align:center;font-size:0.78rem;font-weight:700;color:#92400e;text-decoration:none;margin-top:0.3rem;">
                See <?php echo count($rows) - count($shown); ?> more in Appointments &rarr;
            </a>
            <?php endif; ?>
        </div>
    </div>
    <?php }
    return ob_get_clean();
}
}
