<?php
/**
 * _appt_desk.php
 * ─────────────────────────────────────────────────────────────────────────────
 * Appointments "desk" view (the default view of appointments.php; the old
 * board is still at appointments.php?view=classic).
 *
 * Board: Needs therapist · Booked · In service · Done, one next-step button
 * per card. Tapping a card opens a side panel with the services (therapist per
 * person, room, add-ons and package sessions), the bill, and Reschedule /
 * Cancel / Decline / Pay for group.
 *
 * Saves nothing itself: every button posts to an EXISTING action in
 * appointments.php (assign_person_slot, assign_extra_therapist, set_resource,
 * approve_pending, checkin_appointment, complete, reschedule, cancel, decline,
 * assign_session, checkin_session, complete_session, complete_extra_session,
 * remove_extra_service, revert_complete, pay_group), then reloads the board
 * from appointments.php?ajax=desk_data. Those actions answer with a
 * redirect + flash message, which desk_data hands back for the toast.
 *
 * $DESK_MODAL = true before including it (the Dashboard): the board stays
 * hidden and the panel opens as a centered window, from
 * window.openApptPanel(appointment id) (the Live Resource Grid's blocks).
 * ─────────────────────────────────────────────────────────────────────────────
 */
$DESK_MODAL = !empty($DESK_MODAL);
?>
<div class="dk-top">
    <div class="dk-bar">
        <input type="text" id="dkQ" class="dk-search" placeholder="Search name, service, therapist" aria-label="Search appointments">
        <div class="dk-bar" id="dkShow" role="group" aria-label="Which days to show"></div>
    </div>
    <a href="appointments.php?view=classic" class="dk-classic">Classic view</a>
</div>
<div class="dk-catlegend">
    <b>Service colors:</b>
    <span class="dk-cattag" style="background:#E8ABAB;color:#8A3B3B;">Nails</span>
    <span class="dk-cattag" style="background:#D9BE55;color:#6B5A1A;">Lash</span>
    <span class="dk-cattag" style="background:#7FAE7F;color:#355B35;">Brows</span>
    <span class="dk-cattag" style="background:#6FB8C2;color:#205E66;">Head Spa</span>
    <span class="dk-cattag" style="background:#9E8DD1;color:#4A3B82;">Body Scrub</span>
    <span class="dk-cattag" style="background:#C98FBC;color:#7A3D6C;">Foot</span>
    <span class="dk-cattag" style="background:#4FA3AC;color:#1D5962;">Massage</span>
    <span class="dk-cattag" style="background:#D99A4E;color:#7A4C13;">Waxing</span>
    <span class="dk-cattag" style="background:#D8C382;color:#6B541A;">Other</span>
</div>
<div id="dkBoard" class="dk-tablewrap"><div class="dk-empty">Loading appointments&hellip;</div></div>

<section class="dk-done">
    <div class="dk-done-h">
        <h2>Completed</h2>
        <span class="dk-hint" id="dkDoneRange"></span>
    </div>
    <div id="dkDoneList"></div>
    <button type="button" class="dk-btn" id="dkDoneMore" style="margin-top:0.6rem;">Show 7 more days</button>
</section>

<div class="dk-scrim" id="dkScrim" hidden></div>
<aside class="dk-drawer<?php echo $DESK_MODAL ? ' dk-modal' : ''; ?>" id="dkDrawer" hidden aria-label="Appointment details"<?php echo $DESK_MODAL ? ' role="dialog" aria-modal="true"' : ''; ?>></aside>
<div class="dk-toast" id="dkToast" hidden></div>

<style>
.dk-top { display:flex; justify-content:space-between; align-items:center; gap:0.75rem; flex-wrap:wrap; margin-bottom:1rem; }
.dk-bar { display:flex; gap:0.5rem; flex-wrap:wrap; align-items:center; }
.dk-search { padding:0.5rem 0.85rem; border:1px solid var(--border2); border-radius:20px; background:#fff; min-width:240px; font:inherit; font-size:0.85rem; color:var(--brown); }
.dk-classic { font-size:0.8rem; color:var(--gray); }
.dk-chip { border:1px solid var(--border2); background:#fff; color:var(--brown); border-radius:20px; padding:0.35rem 0.8rem; font-size:0.78rem; font-weight:700; cursor:pointer; }
.dk-chip.sel { background:var(--rust); border-color:var(--rust); color:#fff; }
.dk-chip.sm { padding:0.2rem 0.6rem; font-size:0.72rem; }
.dk-chip.owe.sel { background:#7A5300; border-color:#7A5300; }
.dk-sep { width:1px; align-self:stretch; background:var(--border2); margin:0 0.15rem; }
.dk-btn { border:1px solid var(--border2); background:#fff; color:var(--brown); border-radius:8px; padding:0.45rem 0.8rem; font-weight:700; cursor:pointer; font-size:0.82rem; }
.dk-btn.primary { background:var(--rust); border-color:var(--rust); color:#fff; }
.dk-btn.ok { background:var(--green); border-color:var(--green); color:#fff; }
.dk-btn.danger { color:var(--red); border-color:var(--red); background:transparent; }
.dk-btn:disabled { opacity:0.45; cursor:not-allowed; }

.dk-board { display:grid; grid-template-columns:repeat(3, minmax(0,1fr)); gap:0.85rem; align-items:start; }
@media (max-width:1100px) { .dk-board { grid-template-columns:repeat(2, minmax(0,1fr)); } }
.dk-slipk { display:inline-block; margin-top:0.35rem; border-radius:999px; padding:0.2rem 0.65rem; font-size:0.74rem; font-weight:700; }
.dk-slipk.spa { background:#DDF0EA; color:#1F6F5C; }
.dk-slipk.aes { background:#F7E3F0; color:#9B3D7A; }
.dk-day { font-size:0.68rem; font-weight:800; text-transform:uppercase; letter-spacing:0.08em; color:var(--brown-md); margin:0.35rem 0.25rem 0; }
.dk-day.over { color:var(--red); }
.dk-done { margin-top:1.4rem; background:#fff; border:1px solid var(--border2); border-radius:14px; padding:0.85rem 1rem; }
.dk-done-h { display:flex; justify-content:space-between; align-items:center; gap:0.6rem; flex-wrap:wrap; margin-bottom:0.6rem; }
.dk-done-h h2 { margin:0; font-size:0.95rem; color:var(--brown); }
.dk-done-h input[type=date] { padding:0.35rem 0.5rem; border:1px solid var(--border2); border-radius:8px; background:var(--bg3); color:var(--brown); font:inherit; font-size:0.82rem; }
.dk-drow2 { display:grid; grid-template-columns:70px minmax(0,1.2fr) minmax(0,1.6fr) minmax(0,1fr) auto; gap:0.6rem; align-items:center; padding:0.55rem 0.4rem; border-top:1px solid var(--border2); font-size:0.82rem; color:var(--brown); cursor:pointer; }
.dk-drow2:hover { background:var(--bg3); }
.dk-dsum { cursor:default; font-weight:800; background:var(--bg3); }
.dk-drow2 .amt { font-weight:800; font-variant-numeric:tabular-nums; text-align:right; }
.dk-drow2 small { color:var(--gray); display:block; font-size:0.7rem; }
@media (max-width:760px) { .dk-drow2 { grid-template-columns:60px 1fr auto; } .dk-drow2 .hide-sm { display:none; } }
@media (max-width:640px)  { .dk-board { grid-template-columns:1fr; } .dk-search { min-width:0; flex:1; } }
.dk-lane { background:var(--bg3); border:1px solid var(--border2); border-radius:14px; padding:0.65rem; display:flex; flex-direction:column; gap:0.55rem; min-height:110px; }
.dk-lane h2 { margin:0.15rem 0.25rem 0.2rem; font-size:0.74rem; text-transform:uppercase; letter-spacing:0.08em; color:var(--brown); display:flex; justify-content:space-between; gap:0.5rem; }
.dk-lane h2 small { display:block; text-transform:none; letter-spacing:0; font-weight:600; color:var(--gray); font-size:0.7rem; margin-top:2px; }
.dk-count { background:#fff; border-radius:20px; padding:1px 8px; font-size:0.72rem; height:fit-content; }
.dk-empty { color:var(--gray); font-size:0.8rem; text-align:center; padding:1.2rem 0.4rem; }

.dk-pill { font-size:0.66rem; font-weight:800; border-radius:20px; padding:2px 7px; white-space:nowrap; }
.p-unpaid { background:var(--amber-dim); color:var(--amber); }
.p-paid { background:var(--green-dim); color:var(--green); }
.p-down { background:#e1eafb; color:#2f63b8; }
.p-src { background:var(--bg3); color:var(--brown-md); }
.p-need { background:var(--red-dim); color:var(--red); }
.p-pkg { background:var(--rust-dim); color:var(--rust); }

.dk-tablewrap { display:flex; flex-direction:column; }
.dk-dayhead { font-size:0.68rem; font-weight:800; text-transform:uppercase; letter-spacing:0.08em; color:var(--brown-md); margin:0.6rem 0.25rem 0.5rem; }
.dk-dayhead.over { color:var(--red); }
.dk-card { display:flex; align-items:stretch; background:#fff; border:1px solid var(--border2); border-left:4px solid var(--stripe, var(--border2)); border-radius:12px; margin-bottom:0.55rem; box-shadow:0 2px 10px rgba(59,42,26,0.07), 0 1px 2px rgba(59,42,26,0.05); }
.dk-card.sel { box-shadow:0 0 0 2px var(--rust); }
@media (max-width:760px) { .dk-card { flex-wrap:wrap; } .dk-rtime { width:100%; border-radius:0; } }
.dk-rtime { flex:none; width:74px; display:flex; align-items:center; justify-content:center; text-align:center; font-weight:800; font-size:0.78rem; color:#fff; padding:0.5rem 0.3rem; font-variant-numeric:tabular-nums; align-self:stretch; border-radius:11px 0 0 11px; background:var(--stripe, var(--border2)); text-shadow:0 1px 2px rgba(0,0,0,0.25); cursor:pointer; }
.dk-rtime:hover { text-decoration:underline; }
.dk-rmain { flex:1; display:flex; align-items:flex-start; flex-wrap:wrap; gap:0.9rem; padding:0.6rem 0.9rem; min-width:0; }
.dk-rname { flex:0 0 150px; font-weight:800; font-size:0.78rem; padding-top:0.2rem; }
.dk-rsvc { flex:1 1 230px; min-width:190px; display:flex; flex-direction:column; gap:0.32rem; }
.dk-svcmain { display:flex; align-items:center; gap:0.4rem; flex-wrap:wrap; font-weight:700; }
.dk-svcsub { font-size:0.74rem; color:var(--brown-md); margin-top:2px; display:flex; align-items:center; gap:0.35rem; flex-wrap:wrap; }
.dk-svcsub.done { color:var(--green); }
.dk-svcsub.wait { color:var(--gray); }
.dk-rsvc select { font:inherit; font-size:0.7rem; font-weight:700; padding:0.2rem 0.6rem 0.2rem 0.65rem; border:1px solid var(--border2); border-radius:20px; background:var(--bg3); color:var(--brown); appearance:none; -webkit-appearance:none; cursor:pointer; max-width:100%; }
.dk-rsvc select.missing { border-color:var(--red); background:var(--red-dim); color:var(--red); }
.dk-rbadges { flex:none; display:flex; flex-direction:column; gap:0.35rem; align-items:flex-start; padding-top:0.1rem; }
.dk-rpaywrap { flex:none; display:flex; gap:0.9rem; align-items:flex-start; }
.dk-ramt { font-weight:800; font-variant-numeric:tabular-nums; white-space:nowrap; text-align:right; }
.dk-ramt small { display:block; font-weight:700; color:var(--amber); font-size:0.7rem; }
.dk-rkebab { flex:none; align-self:flex-start; margin-left:auto; }
.dk-statuspill { cursor:pointer; }
.dk-btn.sm { padding:0.2rem 0.55rem; font-size:0.72rem; }
.dk-kebab { position:relative; }
.dk-kebab summary { list-style:none; cursor:pointer; }
.dk-kebab summary::-webkit-details-marker { display:none; }
.dk-kebab:not(.dk-paypop) > summary { border:1px solid var(--border2); border-radius:6px; width:26px; height:26px; display:grid; place-items:center; color:var(--brown-md); }
.dk-paypop > summary { white-space:nowrap; }
.dk-kmenu { position:absolute; right:0; top:30px; background:#fff; border:1px solid var(--border2); border-radius:8px; box-shadow:0 8px 24px rgba(0,0,0,0.15); z-index:5; display:flex; flex-direction:column; min-width:150px; overflow:hidden; }
.dk-kmenu button { border:0; background:none; text-align:left; padding:0.5rem 0.75rem; font:inherit; font-size:0.8rem; color:var(--brown); cursor:pointer; }
.dk-kmenu button:hover { background:var(--bg3); }
.dk-vform { padding:0.4rem 0.75rem 0.6rem; display:flex; flex-direction:column; gap:0.3rem; min-width:220px; }
.dk-vform[hidden] { display:none; }
.dk-vform select, .dk-vform input { font:inherit; font-size:0.78rem; padding:0.35rem 0.5rem; border:1px solid var(--border2); border-radius:7px; background:#fff; color:var(--brown); }
.dk-vform .dk-payv { border:1px solid var(--gold); background:#fff; color:var(--brown); border-radius:7px; padding:0.25rem 0.5rem; font-size:0.74rem; font-weight:700; cursor:pointer; margin:2px 3px 0 0; }
.dk-vform .dk-payv:hover { background:var(--rust); border-color:var(--rust); color:#fff; }
.dk-cattag { font-size:0.6rem; font-weight:800; text-transform:uppercase; letter-spacing:0.02em; padding:1px 6px; border-radius:5px; margin-right:0.3rem; white-space:nowrap; display:inline-block; }
.dk-catlegend { display:flex; flex-wrap:wrap; gap:0.3rem 0.5rem; margin:0 0 0.7rem 0.1rem; font-size:0.68rem; color:var(--gray); align-items:center; }
.dk-catlegend b { font-weight:800; color:var(--gray); margin-right:0.1rem; }
/* Guests booked together: one shared bordered box, like the Excel booking sheet's grouping. */
.dk-groupbox { border:2px solid var(--rust); border-radius:14px; padding:0.6rem 0.6rem 0.65rem; margin-bottom:0.55rem; background:rgba(201,96,46,0.045); }
.dk-groupbox-head { font-size:0.66rem; font-weight:800; color:var(--rust); text-transform:uppercase; letter-spacing:0.05em; padding:0.05rem 0.25rem 0.45rem; }
.dk-groupbox .dk-card { margin-bottom:0.4rem; }
.dk-groupbox .dk-card:last-child { margin-bottom:0; }
.dk-paymore { display:flex; flex-direction:column; }
.dk-paymore .dk-vform { min-width:180px; }

.dk-scrim { position:fixed; inset:0; background:rgba(59,42,26,0.45); z-index:1000; }
.dk-drawer { position:fixed; top:0; right:0; bottom:0; width:min(580px, 100%); background:#fff; z-index:1001; display:flex; flex-direction:column; box-shadow:-12px 0 40px rgba(0,0,0,0.2); }
.dk-dh { padding:0.85rem 1rem; border-bottom:1px solid var(--border2); display:flex; flex-direction:column; gap:0.5rem; background:var(--bg3); }
.dk-drow { display:flex; justify-content:space-between; align-items:center; gap:0.5rem; flex-wrap:wrap; }
.dk-dh h3 { margin:0; font-size:1.1rem; color:var(--brown); }
.dk-x { border:0; background:none; font-size:1.1rem; cursor:pointer; color:var(--gray); }
.dk-steps { display:flex; gap:4px; }
.dk-step { flex:1; text-align:center; font-size:0.68rem; font-weight:800; padding:5px 4px; border-radius:6px; background:#fff; color:var(--gray); }
.dk-step.done { background:var(--green-dim); color:var(--green); }
.dk-step.now { background:var(--rust); color:#fff; }
.dk-db { flex:1; overflow-y:auto; padding:0.85rem 1rem; display:flex; flex-direction:column; gap:0.9rem; }
.dk-sec { display:flex; flex-direction:column; gap:0.5rem; }
.dk-sec > h4 { margin:0; font-size:0.7rem; text-transform:uppercase; letter-spacing:0.08em; color:var(--gray); display:flex; justify-content:space-between; align-items:center; }
.dk-svc { border:1px solid var(--border2); border-radius:10px; padding:0.6rem; display:flex; flex-direction:column; gap:0.5rem; }
.dk-svch { display:flex; justify-content:space-between; gap:0.5rem; align-items:baseline; color:var(--brown); }
.dk-svch b { font-size:0.88rem; }
.dk-svch small { color:var(--gray); }
.dk-amt { font-weight:800; font-variant-numeric:tabular-nums; }
.dk-g2 { display:grid; grid-template-columns:1fr 1fr; gap:0.5rem; }
.dk-lbl { font-size:0.7rem; font-weight:700; color:var(--brown-md); display:block; margin-bottom:3px; }
.dk-drawer select, .dk-drawer input[type=text], .dk-drawer input[type=date], .dk-drawer input[type=time], .dk-drawer input[type=datetime-local], .dk-drawer input[type=password], .dk-drawer input[type=number] { width:100%; padding:0.45rem 0.55rem; border:1px solid var(--border2); border-radius:8px; background:var(--bg3); color:var(--brown); font:inherit; font-size:0.85rem; box-sizing:border-box; }
.dk-drawer select.missing { border-color:var(--red); background:var(--red-dim); }
.dk-srow { display:grid; grid-template-columns:24px 1fr auto; gap:0.5rem; align-items:center; padding:0.4rem 0.5rem; border-radius:8px; background:var(--bg3); font-size:0.78rem; color:var(--brown); }
.dk-dot { width:22px; height:22px; border-radius:50%; display:grid; place-items:center; font-size:0.68rem; font-weight:800; background:var(--border2); color:var(--brown-md); }
.dk-dot.done { background:var(--green); color:#fff; }
.dk-dot.sched { background:#2f63b8; color:#fff; }
.dk-dot.in { background:var(--rust); color:#fff; }
.dk-srow small { color:var(--gray); display:block; }
.dk-inline { border:1px dashed var(--gold); border-radius:10px; padding:0.6rem; display:flex; flex-direction:column; gap:0.5rem; background:var(--bg3); }
.dk-bill { background:var(--bg3); border-radius:10px; padding:0.6rem 0.75rem; display:flex; flex-direction:column; gap:3px; font-variant-numeric:tabular-nums; }
.dk-bill div { display:flex; justify-content:space-between; gap:0.5rem; font-size:0.8rem; color:var(--brown-md); }
.dk-bill .big { font-size:1.05rem; font-weight:800; color:var(--brown); }
.dk-df { border-top:1px solid var(--border2); padding:0.75rem 1rem; display:flex; gap:0.5rem; flex-wrap:wrap; background:#fff; align-items:center; }
.dk-hint { font-size:0.72rem; color:var(--gray); margin:0; line-height:1.45; }
.dk-err { font-size:0.76rem; color:var(--red); margin:0; }
.dk-toast { position:fixed; left:50%; bottom:18px; transform:translateX(-50%); background:var(--brown); color:#fff; padding:0.65rem 1rem; border-radius:10px; font-weight:700; font-size:0.84rem; max-width:calc(100% - 32px); z-index:1100; }
.dk-toast.bad { background:var(--red); }
.dk-drawer[hidden], .dk-scrim[hidden], .dk-toast[hidden] { display:none !important; }
/* Dashboard: the same panel, centered */
.dk-drawer.dk-modal { top:50%; left:50%; right:auto; bottom:auto; transform:translate(-50%, -50%); width:min(640px, calc(100% - 32px)); max-height:calc(100% - 48px); border-radius:16px; overflow:hidden; box-shadow:0 24px 60px rgba(0,0,0,0.35); }
/* Group card: guests booked together share one card per lane */
.dk-gcard .dk-grows { display:flex; flex-direction:column; gap:0.45rem; }
.dk-grow { border:1px solid var(--border2); border-radius:9px; padding:0.5rem 0.6rem; display:flex; flex-direction:column; gap:0.3rem; cursor:pointer; background:#fff; }
.dk-grow:hover, .dk-grow.sel { border-color:var(--gold); background:var(--bg3); }
.dk-grow-top { display:flex; justify-content:space-between; gap:0.5rem; align-items:baseline; }
.dk-grow-top b { font-size:0.88rem; }
.dk-grow .dk-btn { align-self:stretch; padding:0.35rem 0.6rem; font-size:0.8rem; }
/* Add service picker */
.dk-add-q { width:100%; box-sizing:border-box; border:1px solid var(--border2); border-radius:8px; padding:0.5rem 0.65rem; background:#fff; font:inherit; }
.dk-add-list { display:flex; flex-direction:column; gap:0.35rem; max-height:300px; overflow:auto; }
.dk-add-item { border:1px solid var(--border2); border-radius:8px; padding:0.45rem 0.55rem; background:#fff; }
.dk-add-item b { font-size:0.84rem; }
.dk-add-item small { color:var(--gray); margin-left:0.3rem; }
.dk-add-durs { display:flex; flex-wrap:wrap; gap:0.3rem; margin-top:0.35rem; }
.dk-add-dur { border:1px solid var(--gold); background:#fff; color:var(--brown); border-radius:7px; padding:0.2rem 0.5rem; font-size:0.74rem; font-weight:700; cursor:pointer; }
.dk-add-dur:hover { background:var(--rust); border-color:var(--rust); color:#fff; }
.dk-add-dur:disabled, .dk-add-dur:disabled:hover { background:var(--bg3); border-color:var(--border2); color:var(--gray); cursor:not-allowed; }
</style>

<script>
(function () {
    var CSRF = <?php echo json_encode(generate_csrf_token()); ?>;
    var MODAL = <?php echo $DESK_MODAL ? 'true' : 'false'; ?>;
    var PAYS = [['cash','Cash'],['gcash','GCash'],['maya','Maya'],['qrph','QR Ph'],['card','Card']]; // Swiper = Card
    // Nothing collected: Unpaid (the customer owes it) or Charge to (a company / hotel).
    var OWE = [['unpaid','Unpaid'],['charge','Charge to']];
    function owing() { return S.method === 'unpaid' || S.method === 'charge'; }
    function oweTo() { var el = $('dkBill'); return ((el ? el.value : S.bill) || '').trim(); }
    function oweHtml(a) {
        if (S.method === 'charge') return '<div><label class="dk-lbl" for="dkBill">Charge to (company / hotel)</label><input id="dkBill" type="text" maxlength="120" placeholder="e.g. IQOR, Vermillion" value="' + esc(S.bill || '') + '"></div>';
        if (S.method === 'unpaid') return '<p class="dk-hint">' + esc(a.name) + ' will owe it. It goes to Unpaids under this name until paid.</p>';
        return '';
    }
    // Fixed-rate discounts carry their %; Voucher (₱ or %) and Celebration (%)
    // take a value typed in by the receptionist.
    var DISC = [['none','None',0],['senior','Senior 20%',20],['pwd','PWD 20%',20],['employee','Staff <?php echo STAFF_DISCOUNT_PCT; ?>%',<?php echo STAFF_DISCOUNT_PCT; ?>],['voucher','Voucher',null],['celebration','Celebration',null]];
    // Discount amount on a base, for a {disc, dv (value), vt ('fixed'|'percent')} choice.
    // elig: the part Senior / PWD / Staff / Voucher apply to (they leave out
    // Daytime promos, nails and lash, and in a booking for several people
    // count only the people who qualify); Celebration is on the whole base.
    function discAmt(base, d, elig) {
        var row = DISC.filter(function (x) { return x[0] === d.disc; })[0] || DISC[0], v = parseFloat(d.dv) || 0;
        var e = elig === undefined ? base : Math.min(elig, base);
        if (row[2] !== null) return Math.round(e * row[2]) / 100;
        if (d.disc === 'celebration') return Math.round(base * Math.min(v, 100)) / 100;
        if (d.disc === 'voucher') return d.vt === 'percent' ? Math.round(e * Math.min(v, 100)) / 100 : Math.min(v, e);
        return 0;
    }
    function voucherLabel(vs, no) { return VSCOPES[vs || 'all'] + (no && no.trim() ? ' · ' + no.trim() : ''); }
    function isPersonDisc(t) { return t === 'senior' || t === 'pwd' || t === 'employee' || t === 'voucher'; }
    // Voucher kinds (VOUCHER_SCOPES in config.php): each is for its own services.
    var VSCOPES = <?php echo json_encode(VOUCHER_SCOPES); ?>;
    // Eligible part of one booking for the discount and people chosen in the panel.
    function eligOf(x, isMain) {
        var e = S.disc === 'voucher' ? ((x.bill.velig || {})[S.vs || 'all'] ?? x.bill.order_total + x.bill.addons) : x.bill.eligible;
        if (isMain && x.people > 1 && isPersonDisc(S.disc)) e = e * Math.min(S.dp || 1, x.people) / x.people;
        return e;
    }
    function discNeedsValue(d) { return (d.disc === 'voucher' || d.disc === 'celebration') && !(parseFloat(d.dv) > 0); }

    // Three colors only, as asked: Pending = yellow, everything in progress
    // (Approved, waiting for the customer; Ongoing, checked in) = green,
    // Done (completed) = red. Labels stay distinct -- only the colors collapse.
    var LANES = [
        { k: 'pending',   l: 'Pending',  s: 'Online bookings to confirm', c: 'var(--amber)' },
        { k: 'assigned',  l: 'Approved', s: 'Waiting for the customer',   c: 'var(--green)' },
        { k: 'approved',  l: 'Ongoing',  s: 'Checked in',                 c: 'var(--green)' },
        { k: 'completed', l: 'Done',     s: 'Done',                       c: 'var(--red)' }
    ];
    var D = null, TH = {}, RES = {};
    var S = { q: '', open: null, panel: null, busy: false, doneDays: 7, todayOnly: false, unpaidOnly: false };
    // "Today only" is remembered on this computer (per receptionist screen).
    try { S.todayOnly = localStorage.getItem('dkTodayOnly') === '1'; } catch (e) {}
    // "Unpaid only" starts on when linked here from the Dashboard's Pending
    // Payments card (?unpaid=1), so clicking it actually lands on the list
    // instead of the whole board.
    try { S.unpaidOnly = new URLSearchParams(location.search).get('unpaid') === '1'; } catch (e) {}

    function $(id) { return document.getElementById(id); }
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function peso(n) { var v = Number(n || 0); return '₱' + v.toLocaleString('en-PH', { minimumFractionDigits: v % 1 ? 2 : 0, maximumFractionDigits: 2 }); }
    function pesoS(n) { return peso(n).replace(/\.00$/, ''); }
    function dt(s) { return new Date(String(s).replace(' ', 'T')); }
    function tm(s) { return dt(s).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' }); }
    function dayLabel(s) { var d = String(s).slice(0, 10); if (d === D.today) return 'Today'; var t = new Date(D.today + 'T00:00'); t.setDate(t.getDate() + 1); if (d === ymd(t)) return 'Tomorrow'; t.setDate(t.getDate() - 2); if (d === ymd(t)) return 'Yesterday'; return dt(s).toLocaleDateString('en-PH', { month: 'short', day: 'numeric' }); }
    function byId(id) { return (D.appointments || []).filter(function (a) { return a.id === id; })[0]; }
    // Server messages can arrive HTML-escaped (&#039; etc.); show them as text.
    function unescape(m) { var el = document.createElement('textarea'); el.innerHTML = String(m).replace(/<[^>]*>/g, ''); return el.value; }
    var tt; function toast(m, bad) { var t = $('dkToast'); t.textContent = unescape(m); t.className = 'dk-toast' + (bad ? ' bad' : ''); t.hidden = false; clearTimeout(tt); tt = setTimeout(function () { t.hidden = true; }, 4200); }

    // ── Server calls ──────────────────────────────────────────────────────
    function load(closeOnOk) {
        return fetch('appointments.php?ajax=desk_data&done_days=' + S.doneDays, { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                D = data; TH = {}; RES = {};
                D.therapists.forEach(function (t) { TH[t.id] = t; });
                D.resources.forEach(function (r) { RES[r.id] = r; });
                var failed = !!(D.flash && D.flash.type === 'danger');
                if (D.flash && D.flash.message) toast(D.flash.message, failed);
                renderBoard(); renderDone();
                // A main step that worked (confirm / check in / complete) closes
                // the panel; anything else keeps it open on the same booking.
                if (S.open) { if (byId(S.open) && !(closeOnOk && !failed)) renderDrawer(); else closeDrawer(); }
            })
            .catch(function () { $('dkBoard').innerHTML = '<div class="dk-empty">Could not load appointments. Refresh the page.</div>'; });
    }
    // json=true: the action answers JSON itself. Otherwise it answers with a
    // redirect + flash message; desk_data returns that message on reload.
    function post(action, appt, fields, json, closeOnOk, okMsg) {
        if (S.busy) return Promise.resolve();
        S.changed = true;
        var fd = new FormData();
        fd.append('csrf_token', CSRF); fd.append('action', action); fd.append('appt_id', appt);
        if (json) fd.append('ajax', '1');
        if (D.cashier) { var pin = $('dkPin'); fd.append('pin', pin ? pin.value : ''); }
        Object.keys(fields || {}).forEach(function (k) { fd.append(k, fields[k]); });
        S.busy = true;
        return fetch('appointments.php', { method: 'POST', body: fd, credentials: 'same-origin', redirect: json ? 'follow' : 'manual' })
            .then(function (r) { return json ? r.json() : null; })
            .then(function (res) {
                S.busy = false;
                var bad = json && res && res.success === false;
                if (bad) toast(res.message || 'That did not work.', true);
                else if (json && res && res.warning) toast(res.warning, true);
                else if (json && okMsg) toast(okMsg);
                else if (json && closeOnOk) toast('Saved');
                return load(closeOnOk && !bad);
            })
            .catch(function () { S.busy = false; toast('Could not reach the server. Try again.', true); });
    }

    // ── Helpers about a booking ───────────────────────────────────────────
    function slotOf(a, n) { return (a.slots.filter(function (s) { return s.slot === n; })[0] || {}).therapist_id; }
    function compOf(a, sid, n) { var row = a.pkg_therapists.filter(function (p) { return p.service_id === sid && p.slot === n; })[0]; return row ? row.therapist_id : undefined; }
    function hasSlotRow(a, n) { return a.slots.some(function (s) { return s.slot === n; }); }
    function missing(a, strict) {
        var m = [];
        for (var n = 1; n <= a.people && !a.service.med; n++) {
            if (strict ? !slotOf(a, n) : !hasSlotRow(a, n)) m.push('therapist' + (a.people > 1 ? ' for person ' + n : ''));
        }
        a.addons.forEach(function (x) { if (!x.med && !x.topup && x.rows.some(function (r) { return strict ? !r.therapist_id : !(r.selected || r.therapist_id); })) m.push('therapist for ' + x.name); });
        if (!a.resource_id && !a.online) m.push('room');
        return m;
    }
    function isPkg(a) { return a.sessions && a.sessions.length > 1; }
    // The same guest's other services from one Book Now booking (each is its
    // own appointment): same group, same name, same day, still to do.
    function visitOf(a) {
        if (!a.group) return [a];
        return D.appointments.filter(function (x) {
            return x.group === a.group && x.name === a.name && x.date === a.date && x.status !== 'cancelled' && x.status !== 'declined';
        }).sort(function (x, y) { return x.when < y.when ? -1 : x.when > y.when ? 1 : x.id - y.id; });
    }
    function sibs(a) { return visitOf(a).filter(function (x) { return x.id !== a.id && x.status !== 'completed'; }); }
    function sibsDone(a) { return visitOf(a).filter(function (x) { return x.id !== a.id && x.status === 'completed'; }); }
    // Still owing: the guest's other services, done or not (a service done
    // before the last one is paid together with the last one).
    function sibsOwe(a) { return visitOf(a).filter(function (x) { return x.id !== a.id && x.rate_type !== 'influencer' && x.bill.due > 0; }); }
    // Combined balance for EVERY guest booked together (not just this one's
    // own visit) -- what "Pay for group" actually settles. Sums bill.due
    // across every still-open, non-influencer appointment in the group, so
    // it stays correct as each guest's own services get paid off one by one.
    function groupTotalDue(a) {
        if (!a.group) return 0;
        return D.appointments.filter(function (x) {
            return x.group === a.group && x.status !== 'cancelled' && x.status !== 'declined' && x.rate_type !== 'influencer';
        }).reduce(function (t, x) { return t + x.bill.due; }, 0);
    }
    // The customer is checked in once any of their services is: the whole
    // card moves to In service, and the services run one after another at
    // their booked times, each marked complete on its own.
    function guestIn(a) { return visitOf(a).some(function (x) { return x.status === 'approved' || x.status === 'completed'; }); }
    // The service after this one in the guest's visit, if any is left.
    function nextOf(a) { var v = visitOf(a), i = v.indexOf(a); return v.slice(i + 1).filter(function (x) { return x.status === 'assigned'; })[0] || null; }
    function isLastOpen(a) { return sibs(a).length === 0; }
    // A package stays "approved" in the database between sessions; on the
    // board it waits in Booked until one of its sessions is checked in.
    function laneOf(a) {
        if (isPkg(a) && a.status === 'approved' && !a.sessions.some(function (x) { return x.status === 'checked_in'; })) return 'assigned';
        if (a.status === 'assigned' && a.group && guestIn(a)) return 'approved';   // waits its turn in the checked-in visit
        return a.status;
    }
    function nextAction(a) {
        if (a.legacy_two_session) return null;
        if (a.status === 'pending')  return { k: 'approve',  l: 'Confirm booking', cls: 'primary' };
        if (a.status === 'assigned' && a.group && guestIn(a)) return { k: 'start', l: 'Start ' + a.service.name, cls: 'primary' };
        if (a.status === 'assigned') return { k: 'checkin', l: sibs(a).length ? 'Check in · ' + (sibs(a).length + 1) + ' services' : 'Check in', cls: 'primary' };
        if (a.status === 'approved' && !isPkg(a) && !isLastOpen(a)) return { k: 'complete', l: 'Mark ' + a.service.name + ' complete', cls: 'ok' };
        if (a.status === 'approved' && !isPkg(a)) { var owe = a.bill.due + sibsOwe(a).reduce(function (t, x) { return t + x.bill.due; }, 0); return { k: 'complete', l: owe > 0 ? 'Complete & pay ' + pesoS(owe) : 'Complete', cls: 'ok' }; }
        return null;
    }
    function therNames(a) {
        var ids = a.slots.map(function (s) { return s.therapist_id; });
        a.addons.forEach(function (x) { x.rows.forEach(function (r) { ids.push(r.therapist_id); }); });
        return ids.filter(Boolean).filter(function (v, i, arr) { return arr.indexOf(v) === i; }).map(function (id) { return TH[id] ? TH[id].name : ''; }).join(', ');
    }

    // ── Board ─────────────────────────────────────────────────────────────
    // One flat table, all lanes together, sorted by time; Status replaces
    // the old lane grid. Grouping into "one guest's full visit" is the same
    // as before (see buildRows), just rendered as a table row per guest
    // instead of a card.
    function laneInfo(k) {
        var L = LANES.filter(function (x) { return x.k === k; })[0];
        return L || { l: k, c: 'var(--border2)' };
    }
    function buildRows() {
        var q = S.q;
        var list = D.appointments.filter(function (a) {
            var ln = laneOf(a);
            if (ln === 'completed') { if (String(a.when).slice(0, 10) !== D.today) return false; }
            else if (['pending', 'assigned', 'approved'].indexOf(ln) < 0) return false;
            if (S.todayOnly && String(a.when).slice(0, 10) > D.today) return false;
            if (S.unpaidOnly && !(a.bill.due > 0.005)) return false;
            if (!q) return true;
            return (a.name + ' ' + a.service.name + ' ' + a.addons.map(function (x) { return x.name; }).join(' ') + ' ' + therNames(a)).toLowerCase().indexOf(q) >= 0;
        });
        list.sort(function (x, y) { return x.when < y.when ? -1 : x.when > y.when ? 1 : 0; });
        // Bookings made together (same booking group) are bucketed per guest
        // name, same as the old card grouping -- one row per guest's visit.
        var visits = [], byGroup = {};
        list.forEach(function (a) {
            if (a.group) {
                var key = a.group + '|' + String(a.when).slice(0, 10);
                if (!byGroup[key]) { byGroup[key] = { when: a.when, list: [] }; visits.push(byGroup[key]); }
                byGroup[key].list.push(a);
            } else visits.push({ when: a.when, list: [a] });
        });
        var rows = [];
        visits.forEach(function (v) {
            var groupSize = v.list[0] && v.list[0].group_size > 1 ? v.list[0].group_size : 0;
            var buckets = [], byName = {};
            v.list.forEach(function (a) {
                if (!byName[a.name]) { byName[a.name] = { name: a.name, items: [] }; buckets.push(byName[a.name]); }
                byName[a.name].items.push(a);
            });
            buckets.forEach(function (bk) {
                bk.items.sort(function (x, y) { return x.when < y.when ? -1 : x.when > y.when ? 1 : 0; });
                var main = bk.items[0];
                rows.push({ main: main, waiting: bk.items.slice(1), done: sibsDone(main), groupSize: groupSize, day: String(v.when).slice(0, 10) });
            });
        });
        return rows;
    }
    // Inline per-service therapist pickers on the row itself (not the
    // drawer) -- same selects/wiring the drawer uses (therSelect/compSelect,
    // assign_person_slot / assign_package_component_therapist /
    // assign_extra_therapist), just rendered in the table row.
    // Inline next to the service name (not stacked below, no floating "Room"
    // label) -- a tiny prefix label only when there's more than one slot to
    // tell apart (several people, or a multi-component package).
    function rowSlotsHtml(a) {
        if (a.status === 'completed') return '';
        var html = '';
        if (!a.service.med) {
            for (var n = 1; n <= a.people; n++) {
                html += (a.people > 1 ? '<small>P' + n + '</small>' : '') + therSelect(a.service.qual, slotOf(a, n), 'data-slot="' + n + '" data-aid="' + a.id + '"', a.status === 'pending');
            }
            if (a.service.components && a.service.components.length > 1) {
                a.service.components.forEach(function (c) {
                    for (var n2 = 1; n2 <= a.people; n2++) {
                        html += '<small>' + esc(c.name) + (a.people > 1 ? ' p' + n2 : '') + '</small>' + compSelect(a, c, n2).replace('<select ', '<select data-aid="' + a.id + '" ');
                    }
                });
            }
        }
        html += roomSelect(a, 'data-room="1" data-aid="' + a.id + '"');
        return html;
    }
    function rowAddonSelect(a, x, xi) {
        if (x.topup || x.med || a.status === 'completed') return '';
        return therSelect(x.qual, x.rows[0].therapist_id, 'data-xth="' + xi + '" data-aid="' + a.id + '"', a.status === 'pending');
    }
    function rowAddonRemovable(a, x) {
        return !x.topup && !x.rows.some(function (r) { return r.paid || r.status === 'completed'; });
    }
    var QUICK_PAYS = ['cash', 'gcash', 'maya', 'qrph', 'card'];
    // Category color tags on service names, purely cosmetic -- matched by
    // keyword against the service name, same 9-color set the receptionists
    // already use in their Excel booking sheet.
    var CATCOLORS = [
        [/nail|mani|pedi/i, '#E8ABAB', '#8A3B3B', 'Nails'],
        [/lash/i, '#D9BE55', '#6B5A1A', 'Lash'],
        [/brow/i, '#7FAE7F', '#355B35', 'Brows'],
        [/head ?spa|scalp/i, '#6FB8C2', '#205E66', 'Head Spa'],
        [/body scrub|scrub/i, '#9E8DD1', '#4A3B82', 'Body Scrub'],
        [/foot/i, '#C98FBC', '#7A3D6C', 'Foot'],
        [/wax/i, '#D99A4E', '#7A4C13', 'Waxing'],
        [/massage|ventosa|thai|swedish|combination|hot stone|aroma/i, '#4FA3AC', '#1D5962', 'Massage']
    ];
    function catTag(name) {
        for (var i = 0; i < CATCOLORS.length; i++) {
            if (CATCOLORS[i][0].test(name)) return '<span class="dk-cattag" style="background:' + CATCOLORS[i][1] + ';color:' + CATCOLORS[i][2] + ';">' + CATCOLORS[i][3] + '</span>';
        }
        return '<span class="dk-cattag" style="background:#D8C382;color:#6B541A;">Other</span>';
    }
    function tableRow(r, gcls) {
        gcls = gcls || '';
        var main = r.main, waiting = r.waiting, done = r.done, L = laneInfo(laneOf(main));
        var inVisit = guestIn(main);
        var na = nextAction(main);
        var pkg = isPkg(main) ? ' <span class="dk-pill p-pkg">' + main.sessions.filter(function (s) { return s.status === 'completed'; }).length + '/' + main.sessions.length + '</span>' : '';
        var locked = main.status === 'completed';
        var products = (main.products || []).map(function (p) {
            return '<div class="dk-svcsub">' + esc(p.name) + (p.qty > 1 ? ' ×' + p.qty : '') + ' · ' + peso(p.amount) + (p.paid === false ? ' <small>(to collect)</small>' : '') + '</div>';
        }).join('');
        var svcHtml = '<div class="dk-svcmain" data-id="' + main.id + '">' + catTag(main.service.name) + '<b>' + esc(main.service.name) + '</b><small>· ' + main.service.mins + 'm</small>' + pkg +
                rowSlotsHtml(main) +
            '</div>' +
            main.addons.map(function (x, xi) {
                return '<div class="dk-svcsub">' + (x.topup ? '' : catTag(x.name)) + '+ ' + (x.topup ? 'upgrade difference' : esc(x.name)) + (x.rows.length > 1 ? ' <span class="dk-pill p-pkg">' + x.rows.filter(function (y) { return y.status === 'completed'; }).length + '/' + x.rows.length + '</span>' : '') +
                    rowAddonSelect(main, x, xi) +
                    (!locked && rowAddonRemovable(main, x) ? ' <button type="button" class="dk-btn danger" data-rmaddon="' + xi + '" data-aid="' + main.id + '" style="padding:0 4px;font-size:0.68rem;">✕</button>' : '') + '</div>';
            }).join('') +
            products +
            (locked && main.resource_id && RES[main.resource_id] ? '<div class="dk-svcsub">' + esc(RES[main.resource_id].name) + '</div>' : '') +
            done.map(function (w) { return '<div class="dk-svcsub done" data-id="' + w.id + '">✓ ' + esc(w.service.name) + ' · ' + peso(w.service.price) + '</div>'; }).join('') +
            waiting.map(function (w) {
                var wdone = w.status === 'completed', inSession = isCheckedInOrDone(w) && !wdone;
                var label = wdone ? 'Done' : inSession ? 'In session' : (inVisit ? 'Next · ' + tm(w.when) : 'Waiting · ' + tm(w.when));
                return '<div class="dk-svcsub wait" data-id="' + w.id + '">' + catTag(w.service.name) + esc(w.service.name) + ' · ' + label +
                    (!isCheckedInOrDone(w) && !inVisit ? ' <button type="button" class="dk-btn danger" data-rmwait="' + w.id + '" style="padding:0 4px;font-size:0.68rem;">✕</button>' : '') + '</div>';
            }).join('') +
            (!locked && canAdd(main) && !isPkg(main) ? '<button type="button" class="dk-btn sm" data-open="add" data-id="' + main.id + '" style="margin-top:4px;align-self:flex-start;">+ Add service</button>' : '');
        var oweExtra = waiting.concat(done).reduce(function (t, x) { return t + (x.rate_type === 'influencer' ? 0 : x.bill.due); }, 0);
        var totalDue = main.bill.due + oweExtra;
        // A guest can pay as soon as anything's due, even with a later
        // service still queued in the same visit -- payNowAs already routes
        // through payGuestThen/pay_group (scoped to just this guest's name)
        // whenever sibsOwe(main) isn't empty, which only settles payment
        // status, never marks the not-yet-started service as done.
        var payBtn = '';
        if (!locked && totalDue > 0.005) {
            var discQuick = ['senior', 'pwd', 'employee'].map(function (k) {
                var row = DISC.filter(function (d) { return d[0] === k; })[0];
                return '<button type="button" data-dopen="' + k + '" data-id="' + main.id + '">' + esc(row[1]) + '…</button>' +
                    '<div class="dk-vform" data-dform="' + k + '" hidden>' +
                        QUICK_PAYS.map(function (m) { return '<button type="button" class="dk-payv" data-payd="' + k + '" data-method="' + m + '" data-id="' + main.id + '">' + m[0].toUpperCase() + m.slice(1) + '</button>'; }).join('') +
                    '</div>';
            }).join('');
            var celebQuick = '<button type="button" data-dopen="celebration" data-id="' + main.id + '">Celebration…</button>' +
                '<div class="dk-vform" data-dform="celebration" hidden>' +
                    '<label class="dk-lbl">Discount %</label>' +
                    '<input type="number" class="dk-celebamt" min="0" max="100" step="1" placeholder="%">' +
                    QUICK_PAYS.map(function (m) { return '<button type="button" class="dk-payv" data-payd="celebration" data-method="' + m + '" data-id="' + main.id + '">' + m[0].toUpperCase() + m.slice(1) + '</button>'; }).join('') +
                '</div>';
            var oweQuick = '<button type="button" data-oweq="unpaid" data-id="' + main.id + '">Unpaid (bill later)</button>' +
                '<button type="button" data-oweq="charge" data-id="' + main.id + '">Charge to…</button>';
            var soloPay = '<details class="dk-kebab dk-paypop"><summary class="dk-btn primary sm">Pay' + (r.groupSize ? ' just ' + esc(main.name) : '') + ' ' + pesoS(totalDue) + '</summary><div class="dk-kmenu dk-paymore">' +
                QUICK_PAYS.map(function (m) { return '<button type="button" data-pay="' + m + '" data-id="' + main.id + '">' + m[0].toUpperCase() + m.slice(1) + '</button>'; }).join('') +
                '<hr style="margin:4px 8px;border:0;border-top:1px solid var(--border2);">' +
                '<button type="button" data-vopen="1">Use a voucher…</button>' +
                '<div class="dk-vform" hidden>' +
                    '<label class="dk-lbl">Voucher kind</label>' +
                    '<select class="dk-vscope">' + Object.keys(VSCOPES).filter(function (k) { return k !== 'all'; }).map(function (k) { return '<option value="' + k + '">' + esc(VSCOPES[k]) + '</option>'; }).join('') + '<option value="all">' + esc(VSCOPES.all) + '</option></select>' +
                    '<label class="dk-lbl">Voucher value</label>' +
                    '<input type="number" class="dk-vamt" min="0" step="0.01" max="' + totalDue + '" placeholder="₱0.00">' +
                    '<p class="dk-hint" style="margin:2px 0;">If this doesn\'t cover the full balance, pick how the rest is paid:</p>' +
                    QUICK_PAYS.map(function (m) { return '<button type="button" class="dk-payv" data-payv="' + m + '" data-id="' + main.id + '">' + m[0].toUpperCase() + m.slice(1) + '</button>'; }).join('') +
                '</div>' +
                discQuick + celebQuick +
                '<hr style="margin:4px 8px;border:0;border-top:1px solid var(--border2);">' +
                oweQuick +
                '</div></details>';
            payBtn = soloPay + (r.groupSize ? '<button type="button" class="dk-btn primary sm" data-open="pay_group" data-id="' + main.id + '" style="margin-top:4px;">Pay for group ' + pesoS(groupTotalDue(main)) + '</button>' : '');
        }
        var statusPill = na
            ? '<span class="dk-pill dk-statuspill" data-statusgo="1" data-id="' + main.id + '" style="background:rgba(0,0,0,0.06);color:' + L.c + ';" title="' + esc(na.l) + '">' + esc(L.l) + ' →</span>'
            : '<span class="dk-pill" style="background:rgba(0,0,0,0.06);color:' + L.c + ';">' + esc(L.l) + '</span>';
        return '<div class="dk-card' + (S.open === main.id ? ' sel' : '') + gcls + '" data-id="' + main.id + '" style="--stripe:' + L.c + '">' +
            '<div class="dk-rtime" data-id="' + main.id + '">' + tm(main.when) + '</div>' +
            '<div class="dk-rmain">' +
            '<div class="dk-rname"><b>' + esc(main.name) + '</b>' + (groupSizeTag(r.groupSize)) + '</div>' +
            '<div class="dk-rsvc">' + svcHtml + '</div>' +
            '<div class="dk-rbadges"><span class="dk-pill p-src">' + esc(main.source) + '</span>' + statusPill + '</div>' +
            '<div class="dk-rpaywrap">' +
            '<div>' + payPill(main) + (payBtn ? '<div style="margin-top:4px;">' + payBtn + '</div>' : '') + '</div>' +
            '<div class="dk-ramt">' + peso(main.bill.order_total + main.bill.addons) + (totalDue > 0.005 ? '<small>due ' + pesoS(totalDue) + '</small>' : '') + '</div>' +
            '</div>' +
            (locked ? '' : '<details class="dk-kebab dk-rkebab"><summary>⋯</summary><div class="dk-kmenu">' +
                '<button type="button" data-open="view" data-id="' + main.id + '">View details</button>' +
                '<button type="button" data-open="reschedule" data-id="' + main.id + '">Reschedule</button>' +
                '<button type="button" data-open="cancel" data-id="' + main.id + '">Cancel booking</button>' +
                '</div></details>') +
            '</div>' +
            '</div>';
    }
    function groupSizeTag(n) { return n ? ' <span class="dk-pill p-src" title="Booked together">👥 of ' + n + '</span>' : ''; }
    // One-click status cycling straight from the row's pill: Pending ->
    // Approved -> Ongoing -> Complete, no drawer. Mirrors the drawer's own
    // "go" button for the no-extra-info-needed path (same missing()/PIN
    // checks), but a service that still needs payment can only reach
    // Complete through the Pay button/popover below, never a bare click.
    function statusGo(a, na) {
        var pin = '';
        if (D.cashier && na.k !== 'approve') {
            pin = prompt('Enter your 4-digit PIN to continue') || '';
            if (!/^\d{4}$/.test(pin)) return toast('Enter your 4-digit PIN.', true);
        }
        if (na.k === 'approve') {
            var m = missing(a, false); if (m.length) return toast('Choose a ' + m.join(', ') + ' first.', true);
            return post('approve_pending', a.id, { resource_id: a.resource_id || '' }, true, true);
        }
        if (na.k === 'checkin' || na.k === 'start') {
            var m2 = missing(a, true); if (m2.length) return toast('Choose a ' + m2.join(', ') + ' first.', true);
            return post('checkin_appointment', a.id, { pay_choice: 'later', pin: pin }, false, true);
        }
        if (na.k === 'complete') {
            if (!isLastOpen(a)) {
                var nx = nextOf(a);
                return post('complete', a.id, { complete_pay_method: a.bill.due > 0 ? 'later' : 'cash', complete_unpaid_billto: '', complete_disc_type: 'none', complete_voucher_type: 'cash', complete_voucher_value: 0, voucher_label: '', celebration_discount: 0, advance_payment: 0, pin: pin }, false, true)
                    .then(function () { if (nx && !missing(nx, true).length) return post('checkin_appointment', nx.id, { pay_choice: 'later' }, false, true); });
            }
            var oweAll = a.bill.due + sibsOwe(a).reduce(function (t, x) { return t + x.bill.due; }, 0);
            if (oweAll > 0.005) return toast('Settle the remaining balance first (use Pay).', true);
            return post('complete', a.id, { complete_pay_method: 'cash', complete_unpaid_billto: '', complete_disc_type: 'none', complete_voucher_type: 'cash', complete_voucher_value: 0, voucher_label: '', celebration_discount: 0, advance_payment: 0, pin: pin }, false, true);
        }
    }
    // The row's Pay popover: settle the guest's remaining balance with one
    // tap on a payment method, through the exact same checkin_appointment /
    // complete actions (and pay_group-style payGuestThen for a guest's own
    // earlier unpaid services) the drawer already uses -- just with no
    // discount applied here (discounts still go through View details).
    // Settles a guest's remaining balance, exactly through the same
    // checkin_appointment / complete actions (and the pay_group-style
    // payGuestThen fallback for a guest's own earlier unpaid services) the
    // drawer already uses for every discount type and for Unpaid/Charge to.
    // disc: {type:'none'|'senior'|'pwd'|'employee'|'voucher'|'celebration', value, vtype:'fixed'|'percent', label, scope}
    function payNowAs(a, method, disc, billto) {
        disc = disc || { type: 'none' };
        var pin = '';
        if (D.cashier) {
            pin = prompt('Enter your 4-digit PIN to continue') || '';
            if (!/^\d{4}$/.test(pin)) return toast('Enter your 4-digit PIN.', true);
        }
        var oweMethod = method === 'charge' ? 'charge' : (method === 'unpaid' ? 'unpaid' : '');
        if (a.status === 'assigned') {
            if (sibsOwe(a).length) {
                S.disc = disc.type; S.dv = String(disc.value || 0); S.vt = disc.vtype || 'fixed'; S.vs = disc.scope || 'all'; S.vl = disc.label || ''; S.method = method;
                return payGuestThen(a, function () {
                    return oweMethod
                        ? post('checkin_appointment', a.id, { pay_choice: 'later', owe_method: oweMethod, owe_to: billto || '', pin: pin }, false, true)
                        : post('checkin_appointment', a.id, { pay_choice: 'later', pin: pin }, false, true);
                });
            }
            if (oweMethod) return post('checkin_appointment', a.id, { pay_choice: 'later', owe_method: oweMethod, owe_to: billto || '', pin: pin }, false, true);
            return post('checkin_appointment', a.id, { pay_choice: 'now', pay_method: method, discount_type: disc.type, voucher_type: disc.vtype || 'fixed', voucher_value: disc.value || 0, voucher_label: disc.label || '', voucher_scope: disc.scope || 'all', discount_people: a.people || 0, pin: pin }, false, true);
        }
        var cpFields = { complete_pay_method: method, complete_unpaid_billto: billto || '', complete_disc_type: disc.type, complete_voucher_type: disc.vtype === 'percent' ? 'percent' : 'cash', complete_voucher_value: disc.value || 0, voucher_label: disc.label || '', celebration_discount: 0, advance_payment: 0, discount_people: a.people || 0, pin: pin };
        if (sibsOwe(a).length) {
            S.disc = disc.type; S.dv = String(disc.value || 0); S.vt = disc.vtype || 'fixed'; S.vs = disc.scope || 'all'; S.vl = disc.label || ''; S.method = method;
            return payGuestThen(a, function () { return post('complete', a.id, cpFields, false, true); });
        }
        return post('complete', a.id, cpFields, false, true);
    }
    function payNow(a, method) { return payNowAs(a, method, { type: 'none' }); }
    // Same as Pay, but applies a category voucher (Body massage / Head spa /
    // Lash / Nails / Gift card, per VOUCHER_SCOPES) as the discount first;
    // whatever's left of the balance is settled with the chosen method.
    function payNowVoucher(a, scope, amount, method) {
        return payNowAs(a, method, { type: 'voucher', value: amount, vtype: 'fixed', label: voucherLabel(scope), scope: scope });
    }
    function renderBoard() {
        var later = D.appointments.filter(function (a) { return a.status !== 'completed' && String(a.when).slice(0, 10) > D.today; }).length;
        $('dkShow').innerHTML =
            '<button type="button" class="dk-chip' + (!S.todayOnly ? ' sel' : '') + '" data-show="all">All days</button>' +
            '<button type="button" class="dk-chip' + (S.todayOnly ? ' sel' : '') + '" data-show="today">Today only' + (S.todayOnly && later ? ' · ' + later + ' later' : '') + '</button>' +
            '<button type="button" class="dk-chip' + (S.unpaidOnly ? ' sel' : '') + '" id="dkUnpaidToggle">Unpaid only</button>';
        $('dkShow').querySelectorAll('[data-show]').forEach(function (b) { b.onclick = function () {
            S.todayOnly = b.dataset.show === 'today';
            try { localStorage.setItem('dkTodayOnly', S.todayOnly ? '1' : '0'); } catch (e) {}
            renderBoard();
        }; });
        $('dkUnpaidToggle').onclick = function () { S.unpaidOnly = !S.unpaidOnly; renderBoard(); renderDone(); };
        var rows = buildRows();
        var body = '', lastDay = null;
        rows.forEach(function (r, i) {
            if (r.day !== lastDay) {
                body += '<div class="dk-dayhead' + (r.day < D.today ? ' over' : '') + '">' + (r.day < D.today ? 'Overdue · ' : '') + dayLabel(r.main.when) + '</div>';
                lastDay = r.day;
            }
            // Guests booked together (same booking group) sit in adjacent rows
            // already (buildRows keeps them together) -- one shared bordered
            // box ties them together, like the Excel booking sheet's grouping.
            var prevSame = i > 0 && r.main.group && rows[i - 1].main.group === r.main.group && rows[i - 1].day === r.day;
            var nextSame = i < rows.length - 1 && r.main.group && rows[i + 1].main.group === r.main.group && rows[i + 1].day === r.day;
            if (r.groupSize && !prevSame) body += '<div class="dk-groupbox"><div class="dk-groupbox-head">👥 Group booking · ' + tm(r.main.when) + ' · ' + r.groupSize + ' guests together</div>';
            body += tableRow(r, '');
            if (r.groupSize && !nextSame) body += '</div>';
        });
        $('dkBoard').innerHTML = rows.length ? body : '<div class="dk-empty">Nothing here.</div>';
        var root = $('dkBoard');
        // Only the Time cell opens the drawer -- the rest of the row is its
        // own controls (selects, status pill, Pay, kebab) and shouldn't
        // compete with a click-anywhere-to-open-the-drawer behavior.
        root.querySelectorAll('.dk-rtime[data-id]').forEach(function (c) {
            c.tabIndex = 0;
            c.onclick = function (e) { e.stopPropagation(); openDrawer(+c.dataset.id); };
            c.onkeydown = function (e) { if (e.key === 'Enter') openDrawer(+c.dataset.id); };
        });
        root.querySelectorAll('[data-open]').forEach(function (b) { b.onclick = function (e) { e.stopPropagation(); var d = e.target.closest('details'); if (d) d.open = false; openDrawer(+b.dataset.id, b.dataset.open); }; });
        root.querySelectorAll('[data-statusgo]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            var a = byId(+b.dataset.id); if (!a) return;
            var na = nextAction(a); if (na) statusGo(a, na);
        }; });
        root.querySelectorAll('[data-pay]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            var d = e.target.closest('details'); if (d) d.open = false;
            var a = byId(+b.dataset.id); if (!a) return;
            payNow(a, b.dataset.pay);
        }; });
        root.querySelectorAll('[data-vopen]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            var box = b.nextElementSibling; if (box) box.hidden = !box.hidden;
        }; });
        root.querySelectorAll('.dk-vform').forEach(function (box) { box.onclick = function (e) { e.stopPropagation(); }; });
        root.querySelectorAll('[data-payv]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            var d = e.target.closest('details'); var box = e.target.closest('.dk-vform');
            var a = byId(+b.dataset.id); if (!a || !box) return;
            var scope = box.querySelector('.dk-vscope').value;
            var amt = parseFloat(box.querySelector('.dk-vamt').value) || 0;
            if (amt <= 0) return toast('Type the voucher value.', true);
            if (d) d.open = false;
            payNowVoucher(a, scope, amt, b.dataset.payv);
        }; });
        // Senior / PWD / Staff / Celebration: each "…" button reveals its own
        // small payment-method row (same open/close trick as "Use a voucher…").
        root.querySelectorAll('[data-dopen]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            var box = b.nextElementSibling; if (box) box.hidden = !box.hidden;
        }; });
        root.querySelectorAll('[data-payd]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            var d = e.target.closest('details'); var box = e.target.closest('[data-dform]');
            var a = byId(+b.dataset.id); if (!a || !box) return;
            var kind = b.dataset.payd, value = 0;
            if (kind === 'celebration') {
                value = parseFloat((box.querySelector('.dk-celebamt') || {}).value) || 0;
                if (value <= 0) return toast('Type the celebration discount percentage.', true);
            }
            if (d) d.open = false;
            payNowAs(a, b.dataset.method, { type: kind, value: value, vtype: 'percent' });
        }; });
        // Unpaid (bill later) / Charge to…: these settle the visit with no
        // payment method of their own -- 'unpaid'/'charge' already is one.
        root.querySelectorAll('[data-oweq]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            var d = e.target.closest('details'); var a = byId(+b.dataset.id); if (!a) return;
            var billto = '';
            if (b.dataset.oweq === 'charge') {
                billto = (prompt('Charge this bill to which company / hotel?') || '').trim();
                if (!billto) return;
            }
            if (d) d.open = false;
            payNowAs(a, b.dataset.oweq, { type: 'none' }, billto);
        }; });
        root.querySelectorAll('[data-gcv]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            var amt = prompt('Amount received (₱)?'); if (amt === null) return;
            var v = parseFloat(amt); if (!(v > 0)) return toast('Enter the amount received.', true);
            var pin = '';
            if (D.cashier) { pin = prompt('Enter your 4-digit PIN to continue') || ''; if (!/^\d{4}$/.test(pin)) return toast('Enter your 4-digit PIN.', true); }
            post('verify_manual_payment', +b.dataset.id, { mp_id: b.dataset.gcv, amount_received: v, pin: pin }, false, true);
        }; });
        root.querySelectorAll('[data-gcr]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            var why = (prompt('Reason the customer will see:') || '').trim(); if (!why) return;
            var pin = '';
            if (D.cashier) { pin = prompt('Enter your 4-digit PIN to continue') || ''; if (!/^\d{4}$/.test(pin)) return toast('Enter your 4-digit PIN.', true); }
            post('reject_manual_payment', +b.dataset.id, { mp_id: b.dataset.gcr, reject_reason: why, pin: pin }, false, true);
        }; });
        root.querySelectorAll('[data-rmwait]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            if (!confirm('Remove this service? The customer no longer wants it.')) return;
            post('cancel', +b.dataset.rmwait, { cancel_reason: 'Removed before it started' });
        }; });
        root.querySelectorAll('[data-rmaddon]').forEach(function (b) { b.onclick = function (e) {
            e.stopPropagation();
            if (!confirm('Remove this add-on?')) return;
            var a = byId(+b.dataset.aid); if (!a) return;
            var rows = a.addons[+b.dataset.rmaddon].rows, chain = Promise.resolve();
            rows.forEach(function (row) { chain = chain.then(function () { return post('remove_extra_service', a.id, { extra_id: row.id }, true); }); });
        }; });
        // Inline per-service therapist selects, same posts the drawer uses.
        root.querySelectorAll('[data-slot]').forEach(function (s) {
            s.onclick = function (e) { e.stopPropagation(); };
            s.onchange = function () { if (!s.value) return; post('assign_person_slot', +s.dataset.aid, { person_slot: s.dataset.slot, therapist_id: s.value, override: isOvr(s) }, true); };
        });
        root.querySelectorAll('[data-pkgcomp]').forEach(function (s) {
            s.onclick = function (e) { e.stopPropagation(); };
            s.onchange = function () { post('assign_package_component_therapist', +s.dataset.aid, { component_service_id: s.dataset.pkgcomp, person_slot: s.dataset.pkgslot, therapist_id: s.value, override: isOvr(s) }, true); };
        });
        root.querySelectorAll('[data-xth]').forEach(function (s) {
            s.onclick = function (e) { e.stopPropagation(); };
            s.onchange = function () {
                if (!s.value) return;
                var a = byId(+s.dataset.aid); if (!a) return;
                var rows = a.addons[+s.dataset.xth].rows, chain = Promise.resolve();
                rows.forEach(function (row) { chain = chain.then(function () { return post('assign_extra_therapist', a.id, { aes_id: row.id, therapist_id: s.value }, true); }); });
            };
        });
        root.querySelectorAll('[data-room]').forEach(function (s) {
            s.onclick = function (e) { e.stopPropagation(); };
            s.onchange = function () { if (s.value) post('set_resource', +s.dataset.aid, { resource_id: s.value }); };
        });
        root.querySelectorAll('.dk-kebab').forEach(function (d) {
            d.addEventListener('click', function (e) { e.stopPropagation(); });
            d.addEventListener('toggle', function () { if (d.open) root.querySelectorAll('.dk-kebab').forEach(function (o) { if (o !== d) o.open = false; }); });
        });
    }
    function payPill(a) {
        var b = a.bill;
        if (a.rate_type === 'influencer') return '<span class="dk-pill p-pkg">Influencer · ₱0</span>' + (b.due > 0 ? '<span class="dk-pill p-unpaid">Add-ons ' + pesoS(b.due) + '</span>' : '');
        if (b.gcash && b.gcash.status === 'pending') return '<span class="dk-pill p-need">Check payment · ' + pesoS(b.gcash.amount) + ' GCash</span>' +
            '<div style="margin-top:3px;"><button type="button" class="dk-btn ok sm" data-gcv="' + b.gcash.id + '" data-id="' + a.id + '" style="padding:1px 7px;">Verify</button> ' +
            '<button type="button" class="dk-btn danger sm" data-gcr="' + b.gcash.id + '" data-id="' + a.id + '" style="padding:1px 7px;">Reject</button></div>';
        if (b.gcash && b.gcash.status === 'rejected' && !b.paid && !b.advance) return '<span class="dk-pill p-need">GCash rejected · unpaid ' + pesoS(b.due) + '</span>';
        if (b.gcash && b.gcash.status === 'verified' && b.gcash.kind === 'full' && !b.paid) {
            return '<span class="dk-pill p-paid">Paid in full · GCash</span>' + (b.due > 0 ? '<span class="dk-pill p-unpaid">Add-ons ' + pesoS(b.due) + '</span>' : '');
        }
        if (b.paid && b.due <= 0) return '<span class="dk-pill p-paid">Paid' + (b.method ? ' · ' + esc(b.method) : '') + '</span>' + (b.voucher_label ? '<span class="dk-pill p-pkg">' + esc(b.voucher_label) + '</span>' : '');
        if (b.advance > 0 && !b.paid) return '<span class="dk-pill p-down">Down ' + pesoS(b.advance) + (b.advance_method ? ' · ' + esc(b.advance_method) : '') + ' · bal ' + pesoS(b.due) + '</span>';
        return '<span class="dk-pill p-unpaid">' + (b.paid ? 'Add-ons unpaid ' : 'Unpaid ') + pesoS(b.due) + '</span>';
    }
    // Checked in == status 'approved' or later (see stepIdx in renderDrawer).
    // A service that hasn't reached that yet is still waiting its turn.
    function isCheckedInOrDone(a) { return a.status === 'approved' || a.status === 'completed'; }
    // ── Completed (last N days, newest first, by day; open a row for Undo) ──
    function renderDone() {
        var q = S.q;
        var list = D.appointments.filter(function (a) {
            if (a.status !== 'completed') return false;
            if (S.unpaidOnly && !(a.bill.due > 0.005)) return false;
            return !q || (a.name + ' ' + a.service.name + ' ' + therNames(a)).toLowerCase().indexOf(q) >= 0;
        });
        list.sort(function (x, y) { return x.start < y.start ? 1 : x.start > y.start ? -1 : 0; });
        $('dkDoneRange').textContent = S.doneDays === 1 ? 'Today' : 'Last ' + S.doneDays + ' days';
        var html = '', day = null, dayTotal = 0, dayCount = 0;
        function closeDay() {
            if (day !== null) html += '<div class="dk-drow2 dk-dsum"><span></span><span>' + dayCount + ' completed</span><span class="hide-sm"></span><span class="hide-sm"></span><span class="amt">' + peso(dayTotal) + '</span></div>';
        }
        list.forEach(function (a) {
            var d = String(a.start).slice(0, 10), b = a.bill, disc = b.completion_discount || b.discount, amt = b.paid ? b.paid_amount : 0;
            if (d !== day) { closeDay(); day = d; dayTotal = 0; dayCount = 0; html += '<div class="dk-day" style="margin-top:0.6rem;">' + dayLabel(a.start) + '</div>'; }
            dayTotal += amt; dayCount++;
            html += '<div class="dk-drow2" data-id="' + a.id + '" tabindex="0"><span>' + tm(a.start) + '</span>' +
                '<span><b>' + esc(a.name) + '</b><small>' + esc(a.source) + '</small></span>' +
                '<span class="hide-sm">' + esc(a.service.name) + (a.addons.length ? ' + ' + a.addons.map(function (x) { return esc(x.name); }).join(', ') : '') + '<small>' + esc(therNames(a)) + '</small></span>' +
                '<span class="hide-sm">' + (a.rate_type === 'influencer' ? 'Influencer · ₱0' : (b.paid ? 'Paid · ' + esc(b.method || '') : 'Unpaid / on account')) + (disc ? '<small>Discount ' + peso(disc) + (b.voucher_label ? ' · voucher: ' + esc(b.voucher_label) : '') + '</small>' : '') + '</span>' +
                '<span class="amt">' + peso(amt) + '</span></div>';
        });
        closeDay();
        $('dkDoneList').innerHTML = list.length ? html : '<div class="dk-empty">Nothing completed in the ' + (S.doneDays === 1 ? 'day' : 'last ' + S.doneDays + ' days') + '.</div>';
        $('dkDoneList').querySelectorAll('.dk-drow2[data-id]').forEach(function (r) { r.onclick = function () { openDrawer(+r.dataset.id); }; });
    }
    function ymd(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); } // local date, not UTC
    $('dkDoneMore').onclick = function () { S.doneDays += 7; load(); };

    $('dkQ').addEventListener('input', function () { S.q = this.value.trim().toLowerCase(); if (D) { renderBoard(); renderDone(); } });

    // ── Drawer ────────────────────────────────────────────────────────────
    function openDrawer(id, panel) {
        S.open = id; S.panel = panel === 'checkin' || panel === 'complete' ? panel : null;
        var oa = byId(id); S.method = oa && oa.owe ? oa.owe.m : null; S.bill = oa && oa.owe ? oa.owe.to || '' : ''; S.dp = 1; S.vs = 'all'; S.disc = 'none'; S.dv = ''; S.vt = 'fixed'; S.vl = ''; S.payNow = true; S.infl = false; S.schedFor = null; S.resched = S.cancelling = S.grp = false; S.add = null; S.addProduct = null;
        if (panel === 'reschedule') S.resched = true;
        if (panel === 'cancel') S.cancelling = true;
        if (panel === 'pay_group') S.grp = true;
        renderBoard(); renderDrawer(); $('dkDrawer').hidden = false; $('dkScrim').hidden = false;
        if (panel === 'add') {
            S.add = { q: '', svc: null, di: 0, th: '', person: 'Person 1' };
            renderDrawer();
            loadCat().then(function () { if (S.add) { renderDrawer(); var q = $('dkAddQ'); if (q) q.focus(); } });
        }
    }
    function closeDrawer() {
        S.open = null; S.pin = ''; $('dkDrawer').hidden = true; $('dkScrim').hidden = true; if (D) renderBoard();
        // Dashboard: show what changed on the Live Resource Grid.
        if (MODAL && S.changed) { S.changed = false; if (window.refreshResourceGrid) window.refreshResourceGrid(); }
    }
    $('dkScrim').onclick = closeDrawer;
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && S.open) closeDrawer(); });

    function isOvr(sel) { var o = sel.options[sel.selectedIndex]; return o && o.dataset.ovr ? '1' : ''; }
    function compSelect(a, c, n) {
        var mainId = slotOf(a, n), ovrId = compOf(a, c.service_id, n), val = ovrId !== undefined ? ovrId : mainId;
        var opts = D.therapists.filter(function (t) { return c.qual.indexOf(t.id) >= 0; });
        var others = D.therapists.filter(function (t) { return c.qual.indexOf(t.id) < 0; });
        function o(t) { return '<option value="' + t.id + '"' + (t.id === val ? ' selected' : '') + '>' + esc(t.name) + (t.on ? '' : ' (off duty)') + '</option>'; }
        function oOvr(t) { return '<option value="' + t.id + '" data-ovr="1"' + (t.id === val ? ' selected' : '') + '>' + esc(t.name) + (t.on ? '' : ' (off duty)') + '</option>'; }
        return '<select data-pkgcomp="' + c.service_id + '" data-pkgslot="' + n + '">' +
            '<option value="__reset__"' + (ovrId === undefined ? ' selected' : '') + '>Same as main' + (mainId && TH[mainId] ? ' (' + esc(TH[mainId].name) + ')' : '') + '</option>' +
            opts.map(o).join('') +
            (others.length ? '<optgroup label="Not trained · pick anyway">' + others.map(oOvr).join('') + '</optgroup>' : '') +
            '</select>';
    }
    function therSelect(qual, val, attrs, allowAny) {
        var opts = D.therapists.filter(function (t) { return qual.indexOf(t.id) >= 0; });
        // Therapists not trained for it can still be picked on purpose
        // (e.g. the customer asks for them); the server is told it's deliberate.
        var others = D.therapists.filter(function (t) { return qual.indexOf(t.id) < 0; });
        return '<select ' + attrs + (val ? '' : ' class="missing"') + '><option value="">Choose therapist…</option>' +
            (allowAny ? '<option value="__any__">Any available</option>' : '') +
            opts.map(function (t) { return '<option value="' + t.id + '"' + (t.id === val ? ' selected' : '') + '>' + esc(t.name) + (t.on ? '' : ' (off duty)') + '</option>'; }).join('') +
            (others.length ? '<optgroup label="Not trained · pick anyway">' + others.map(function (t) { return '<option value="' + t.id + '" data-ovr="1"' + (t.id === val ? ' selected' : '') + '>' + esc(t.name) + (t.on ? '' : ' (off duty)') + '</option>'; }).join('') + '</optgroup>' : '') +
            '</select>';
    }
    // ── Add service (any open booking: needs therapist, booked, checked in) ──
    // Uses the same catalogue as Book Now and posts to add_extra_service,
    // which prices it by the booking's rate, handles multi-session add-ons,
    // therapist qualification and commission.
    var CAT = null;
    function loadCat() {
        if (CAT) return Promise.resolve(CAT);
        return fetch('appointments.php?ajax=desk_catalog', { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) { CAT = d.services || []; return CAT; });
    }
    function canAdd(a) { return ['pending', 'assigned', 'approved'].indexOf(a.status) >= 0 && !a.legacy_two_session; }
    function durLabel(d) { return d.m + ' min' + (d.n > 1 ? ' × ' + d.n + ' sessions' : ''); }
    function addServiceHtml(a) {
        if (!canAdd(a)) return '';
        if (!S.add) return '<button type="button" class="dk-btn" id="dkAddOpen" style="align-self:flex-start;">+ Add service</button>';
        var A = S.add, up = A.mode === 'upgrade', h = '<div class="dk-inline" id="dkAddBox">' + (up ? '<b>Upgrade ' + esc(a.service.name) + ' to…</b>' : '');
        if (!CAT) return h + '<span class="dk-hint">Loading services…</span></div>';
        if (!A.svc) {
            var q = (A.q || '').toLowerCase();
            var list = CAT.filter(function (s) { return !q || (s.name + ' ' + s.cat).toLowerCase().indexOf(q) >= 0; }).slice(0, 12);
            h += '<input class="dk-add-q" id="dkAddQ" type="search" placeholder="Search a service…" autocomplete="off" value="' + esc(A.q || '') + '" aria-label="Search a service">' +
                '<div class="dk-add-list">' + (list.length ? list.map(function (s) {
                    return '<div class="dk-add-item"><b>' + esc(s.name) + '</b><small>' + esc(s.cat) + (s.med ? ' · Doctor' : '') + '</small><div class="dk-add-durs">' +
                        s.durs.map(function (d, di) { if (up && d.n > 1) return ''; return '<button type="button" class="dk-add-dur" data-addpick="' + s.id + ',' + di + '">' + (up ? '' : '+ ') + durLabel(d) + ' · ' + pesoS(d.p) + '</button>'; }).join('') + '</div></div>';
                }).join('') : '<span class="dk-hint">No service matches.</span>') + '</div>' +
                '<div class="dk-bar"><button type="button" class="dk-btn" id="dkAddCancel">Cancel</button></div></div>';
            return h;
        }
        var s = A.svc, d = s.durs[A.di];
        if (up) {
            var newP = a.rate_type === 'influencer' ? 0 : d.p * a.people, diff = newP - a.service.price;
            return h + '<div class="dk-svch"><span>' + esc(a.service.name) + ' → <b>' + esc(s.name) + '</b> <small>' + durLabel(d) + '</small></span><span class="dk-amt">' + peso(newP) + '</span></div>' +
                '<p class="dk-hint">' + (diff >= 0 ? 'Adds ' + peso(diff) + ' to the bill' : 'Lowers the bill by ' + peso(-diff)) + (a.bill.paid && diff > 0 ? '; already paid, so the difference is collected at check-in or when completing' : '') + '. Reports will show only ' + esc(s.name) + '.</p>' +
                '<div class="dk-bar"><button type="button" class="dk-btn primary" id="dkUpGo">Upgrade</button><button type="button" class="dk-btn" id="dkAddBack">Pick another</button><button type="button" class="dk-btn" id="dkAddCancel">Cancel</button></div></div>';
        }
        var addPrice = (A.price !== undefined && A.price !== null && A.price !== '') ? A.price : d.p;
        h += '<div class="dk-svch"><span><b>' + esc(s.name) + '</b> <small>' + durLabel(d) + '</small></span><span class="dk-amt">' + peso(d.p) + '</span></div>' +
            (d.n > 1 ? '<p class="dk-hint">Adds ' + d.n + ' sessions; each one is marked done here as it happens.</p>' : '') +
            '<div class="dk-g2">' +
            (s.med ? '<div><label class="dk-lbl">Done by</label><div class="dk-hint">Doctor</div></div>'
                   : '<div><label class="dk-lbl" for="dkAddTh">Therapist</label>' + therSelect(s.qual, A.th ? +A.th : null, 'id="dkAddTh"', false).replace('<option value="">Choose therapist…</option>', '<option value="">Assign later</option>') + '</div>') +
            (a.people > 1 ? '<div><label class="dk-lbl" for="dkAddPerson">For</label><select id="dkAddPerson">' +
                Array.apply(null, Array(a.people)).map(function (_, i) { var v = 'Person ' + (i + 1); return '<option' + (A.person === v ? ' selected' : '') + '>' + v + '</option>'; }).join('') + '</select></div>' : '') +
            '<div><label class="dk-lbl" for="dkAddPrice">Price</label><input id="dkAddPrice" type="number" min="0" step="0.01" value="' + esc(addPrice) + '"></div>' +
            '</div>' +
            (Number(addPrice) !== d.p ? '<p class="dk-hint">Overriding the usual ' + peso(d.p) + ' — e.g. set to ' + pesoS(0) + ' for a free/complimentary add-on.</p>'
                                       : '<p class="dk-hint">Charged with this booking (' + (a.rate_type === 'regular' ? 'regular rate' : esc(a.rate_type) + ' rate') + '); collected at check-in or when completing. Change the price above for a free/complimentary add-on.</p>') +
            '<div class="dk-bar"><button type="button" class="dk-btn primary" id="dkAddGo">Add to booking</button><button type="button" class="dk-btn" id="dkAddBack">Pick another</button><button type="button" class="dk-btn" id="dkAddCancel">Cancel</button></div></div>';
        return h;
    }
    function wireAdd(a) {
        var open = $('dkAddOpen');
        if (open) open.onclick = function () { S.add = { q: '', svc: null, di: 0, th: '', person: 'Person 1' }; renderDrawer(); loadCat().then(function () { if (S.add) { renderDrawer(); var q = $('dkAddQ'); if (q) q.focus(); } }); };
        var upOpen = $('dkUpOpen');
        if (upOpen) upOpen.onclick = function () { S.add = { mode: 'upgrade', q: '', svc: null, di: 0 }; renderDrawer(); loadCat().then(function () { if (S.add) { renderDrawer(); var q = $('dkAddQ'); if (q) q.focus(); } }); };
        var upGo = $('dkUpGo');
        if (upGo) upGo.onclick = function () {
            var s = S.add.svc, d = s.durs[S.add.di];
            S.add = null;
            post('upgrade_service', a.id, { new_service_id: s.id, new_duration_id: d.id || '' }, true, false, 'Upgraded to ' + s.name);
        };
        var q = $('dkAddQ');
        if (q) q.oninput = function () { S.add.q = q.value; var pos = q.selectionStart; renderDrawer(); var n = $('dkAddQ'); if (n) { n.focus(); try { n.setSelectionRange(pos, pos); } catch (x) {} } };
        document.querySelectorAll('[data-addpick]').forEach(function (b) { b.onclick = function () {
            var p = b.dataset.addpick.split(','), s = CAT.filter(function (x) { return x.id === +p[0]; })[0];
            // Default to the booking's own therapist when qualified.
            var own = (a.slots[0] || {}).therapist_id;
            S.add.svc = s; S.add.di = +p[1]; S.add.th = own && s.qual.indexOf(own) >= 0 ? String(own) : ''; S.add.price = null;
            renderDrawer();
        }; });
        var th = $('dkAddTh'); if (th) th.onchange = function () { S.add.th = th.value; };
        var pe = $('dkAddPerson'); if (pe) pe.onchange = function () { S.add.person = pe.value; };
        var pr = $('dkAddPrice'); if (pr) pr.oninput = function () { S.add.price = pr.value; var el = $('dkAddPrice'); var pos = el ? el.selectionStart : null; renderDrawer(); var n = $('dkAddPrice'); if (n && pos !== null) { n.focus(); try { n.setSelectionRange(pos, pos); } catch (x) {} } };
        var back = $('dkAddBack'); if (back) back.onclick = function () { S.add.svc = null; renderDrawer(); };
        var cancel = $('dkAddCancel'); if (cancel) cancel.onclick = function () { S.add = null; renderDrawer(); };
        var go = $('dkAddGo'); if (go) go.onclick = function () {
            var s = S.add.svc, d = s.durs[S.add.di];
            var priceOverride = (S.add.price !== undefined && S.add.price !== null && S.add.price !== '') ? S.add.price : d.p;
            var f = { extra_svc_id: s.id, extra_duration_id: d.id || '', extra_therapist: s.med ? '' : (S.add.th || ''), person_label: S.add.person || 'Person 1', extra_payment_method: 'cash',
                      extra_price: priceOverride,
                      override: !s.med && S.add.th && s.qual.indexOf(+S.add.th) < 0 ? '1' : '' };
            S.add = null;
            post('add_extra_service', a.id, f, true, false, s.name + ' added');
        };
    }
    // Products/vouchers bought alongside this visit (Scenario 3a). Allowed
    // even once the booking is completed -- buying something on the way out
    // is the common case this exists for. Reuses Sell Product's own save
    // logic server-side; this is just a lighter picker tagged to the visit.
    function canAddProduct(a) { return ['cancelled', 'declined'].indexOf(a.status) < 0; }
    function productsHtml(a) {
        var bought = (a.products || []).map(function (p) {
            return '<div><span>' + esc(p.name) + (p.qty > 1 ? ' ×' + p.qty : '') + (p.paid === false ? ' <small>· to collect</small>' : '') + '</span><span>' + peso(p.amount) + '</span></div>';
        }).join('');
        var boughtBlock = bought ? '<div class="dk-bill">' + bought + '</div>' : '';
        if (!canAddProduct(a)) return boughtBlock;
        if (!S.addProduct) return boughtBlock + '<button type="button" class="dk-btn" id="dkAddProdOpen" style="align-self:flex-start;">+ Add product</button>';
        var AP = S.addProduct;
        if (!AP.item) {
            var q = (AP.q || '').toLowerCase();
            // In stock first; out-of-stock ones stay listed but can't be added.
            var list = (D.products_catalog || []).filter(function (p) { return !q || (p.name + ' ' + p.cat).toLowerCase().indexOf(q) >= 0; })
                .sort(function (x, y) { return (y.stock > 0) - (x.stock > 0); }).slice(0, 12);
            return boughtBlock + '<div class="dk-inline" id="dkAddProdBox">' +
                '<input class="dk-add-q" id="dkAddProdQ" type="search" placeholder="Search a product…" autocomplete="off" value="' + esc(AP.q || '') + '" aria-label="Search a product">' +
                '<div class="dk-add-list">' + (list.length ? list.map(function (p) {
                    return '<div class="dk-add-item"><b>' + esc(p.name) + '</b><small>' + esc(p.cat) + ' · ' + p.stock + ' in stock</small>' +
                        '<div class="dk-add-durs"><button type="button" class="dk-add-dur" data-prodpick="' + p.id + '"' + (p.stock < 1 ? ' disabled title="Add stock in Products first">Out of stock · ' + pesoS(p.price) : '>+ ' + pesoS(p.price)) + '</button></div></div>';
                }).join('') : '<span class="dk-hint">No product matches.</span>') + '</div>' +
                '<div class="dk-bar"><button type="button" class="dk-btn" id="dkAddProdCancel">Cancel</button></div></div>';
        }
        var p = AP.item, qty = AP.qty || 1;
        return boughtBlock + '<div class="dk-inline" id="dkAddProdBox">' +
            '<div class="dk-svch"><span><b>' + esc(p.name) + '</b></span><span class="dk-amt">' + peso(p.price * qty) + '</span></div>' +
            '<div class="dk-g2"><div><label class="dk-lbl" for="dkAddProdQty">Quantity</label><input id="dkAddProdQty" type="number" min="1" max="' + p.stock + '" value="' + qty + '"></div></div>' +
            // Before the visit is done the product goes on its bill (To collect);
            // after it, it is paid on the spot.
            (a.status === 'completed'
                ? '<div><label class="dk-lbl">Payment method</label><div class="dk-bar">' + PAYS.map(function (m) { return '<button type="button" class="dk-chip sm' + (AP.method === m[0] ? ' sel' : '') + '" data-apm="' + m[0] + '">' + m[1] + '</button>'; }).join('') + '</div></div>'
                : '<p class="dk-hint">Added to this booking\'s bill (To collect) and paid together with the service.</p>') +
            '<div class="dk-bar"><button type="button" class="dk-btn primary" id="dkAddProdGo">' + (a.status === 'completed' ? 'Add &amp; charge' : 'Add to bill') + '</button><button type="button" class="dk-btn" id="dkAddProdBack">Pick another</button><button type="button" class="dk-btn" id="dkAddProdCancel">Cancel</button></div></div>';
    }
    function wireProducts(a) {
        var open = $('dkAddProdOpen');
        if (open) open.onclick = function () { S.addProduct = { q: '', item: null, qty: 1, method: 'cash' }; renderDrawer(); var q = $('dkAddProdQ'); if (q) q.focus(); };
        var q = $('dkAddProdQ');
        if (q) q.oninput = function () { S.addProduct.q = q.value; var pos = q.selectionStart; renderDrawer(); var n = $('dkAddProdQ'); if (n) { n.focus(); try { n.setSelectionRange(pos, pos); } catch (x) {} } };
        document.querySelectorAll('[data-prodpick]').forEach(function (b) { b.onclick = function () {
            var p = (D.products_catalog || []).filter(function (x) { return x.id === +b.dataset.prodpick; })[0];
            if (!p) return;
            S.addProduct.item = p; S.addProduct.qty = 1;
            renderDrawer();
        }; });
        var qty = $('dkAddProdQty'); if (qty) qty.onchange = function () { S.addProduct.qty = Math.max(1, Math.min(S.addProduct.item.stock, +qty.value || 1)); renderDrawer(); };
        document.querySelectorAll('[data-apm]').forEach(function (b) { b.onclick = function () { S.addProduct.method = b.dataset.apm; renderDrawer(); }; });
        var back = $('dkAddProdBack'); if (back) back.onclick = function () { S.addProduct.item = null; renderDrawer(); };
        var cancel = $('dkAddProdCancel'); if (cancel) cancel.onclick = function () { S.addProduct = null; renderDrawer(); };
        var go = $('dkAddProdGo'); if (go) go.onclick = function () {
            var p = S.addProduct.item, qty = S.addProduct.qty || 1, method = S.addProduct.method || 'cash';
            S.addProduct = null;
            post('add_product_to_booking', a.id, { items: JSON.stringify([{ id: p.id, qty: qty }]), payment_method: method }, true, false, p.name + ' added');
        };
    }
    function roomSelect(a, attrs) {
        var pref = D.resources.filter(function (r) { return r.type === a.service.res; }), other = D.resources.filter(function (r) { return r.type !== a.service.res; });
        function o(r) { return '<option value="' + r.id + '"' + (r.id === a.resource_id ? ' selected' : '') + '>' + esc(r.name) + '</option>'; }
        return '<select ' + (attrs || 'id="dkRoom"') + (a.resource_id ? '' : ' class="missing"') + '><option value="">Choose room…</option>' + pref.map(o).join('') +
            (other.length ? '<optgroup label="Other">' + other.map(o).join('') + '</optgroup>' : '') + '</select>';
    }
    function sessDot(st) { return st === 'completed' ? 'done' : st === 'checked_in' ? 'in' : st === 'scheduled' ? 'sched' : ''; }

    function renderDrawer() {
        var a = byId(S.open); if (!a) return;
        var b = a.bill, na = nextAction(a), locked = a.status === 'completed';
        var stepIdx = { pending: 0, assigned: 1, approved: 2, completed: 3 }[a.status];
        var steps = ['Booked', a.service.med ? 'Ready' : 'Therapist set', 'Checked in', 'Done'].map(function (l, i) { return '<span class="dk-step ' + (i < stepIdx ? 'done' : i === stepIdx ? 'now' : '') + '">' + l + '</span>'; }).join('');

        // Main service: therapist per person + room + package sessions
        // A Doctor service has no therapist to pick.
        var slotsHtml = a.service.med ? '<div><label class="dk-lbl">Done by</label><div class="dk-hint">Doctor</div></div>' : '';
        for (var n = 1; n <= a.people && !a.service.med; n++) {
            slotsHtml += '<div><label class="dk-lbl">Therapist' + (a.people > 1 ? ' · person ' + n : '') + '</label>' +
                (locked ? '<div class="dk-hint">' + esc(TH[slotOf(a, n)] ? TH[slotOf(a, n)].name : '—') + '</div>' : therSelect(a.service.qual, slotOf(a, n), 'data-slot="' + n + '"', a.status === 'pending')) + '</div>';
        }
        // Multi-component package (2+ real services under one price/session,
        // e.g. "Body Package 1" = Swedish + Ventosa) -- NOT the same as a
        // multi-session package (isPkg below). One therapist is assumed for
        // every component by default; this lets a different one be picked
        // per component when that's actually what happened.
        var compsHtml = '';
        if (!a.service.med && a.service.components && a.service.components.length > 1 && !locked) {
            compsHtml = '<div class="dk-inline"><label class="dk-lbl">Per-service therapist <small>(only if a different therapist did one part)</small></label>' +
                a.service.components.map(function (c) {
                    var rows = '';
                    for (var n = 1; n <= a.people; n++) {
                        rows += '<div class="dk-g2"><div><small>' + esc(c.name) + (a.people > 1 ? ' · person ' + n : '') + '</small>' + compSelect(a, c, n) + '</div></div>';
                    }
                    return rows;
                }).join('') + '</div>';
        }
        var sessHtml = '';
        if (isPkg(a)) {
            sessHtml = '<div class="dk-sess">' + a.sessions.map(function (x) {
                var label = x.status === 'completed' ? 'Done' : x.status === 'checked_in' ? 'In service now' : x.status === 'scheduled' ? dayLabel(x.date) + ' ' + tm(x.date) + (TH[x.therapist_id] ? ' · ' + TH[x.therapist_id].name : '') : 'Not scheduled yet';
                var act = '';
                if (!locked && a.status !== 'pending') {
                    if (x.status === 'checked_in') act = '<button type="button" class="dk-btn ok" data-sdone="' + x.id + '">Mark done</button>';
                    else if (x.status === 'scheduled' && x.n > 1 && a.status === 'approved' && String(x.date).slice(0, 10) <= D.today) act = '<button type="button" class="dk-btn primary" data-sin="' + x.id + '">Check in</button>';
                    else if (x.status === 'scheduled' && x.n > 1 && a.status === 'approved') act = '<button type="button" class="dk-btn" data-ssched="' + x.id + '">Change</button>';
                    else if (x.status !== 'completed' && x.n > 1) act = '<button type="button" class="dk-btn" data-ssched="' + x.id + '">' + (x.status === 'scheduled' ? 'Change' : 'Schedule') + '</button>';
                }
                return '<div class="dk-srow"><span class="dk-dot ' + sessDot(x.status) + '">' + x.n + '</span><span>Session ' + x.n + '<small>' + esc(label) + '</small></span>' + act + '</div>' +
                    (S.schedFor === x.id ? '<div class="dk-inline"><div class="dk-g2"><div><label class="dk-lbl" for="dkSd">Date &amp; time</label><input id="dkSd" type="datetime-local"></div>' +
                    (a.service.med ? '<div><label class="dk-lbl">Done by</label><div class="dk-hint">Doctor</div></div></div>'
                        : '<div><label class="dk-lbl" for="dkSt">Therapist</label>' + therSelect(a.service.qual, x.therapist_id || slotOf(a, 1), 'id="dkSt"', false) + '</div></div>') +
                    '<div class="dk-bar"><button type="button" class="dk-btn primary" data-ssave="' + x.id + '">Save session</button><button type="button" class="dk-btn" data-sx="1">Cancel</button></div></div>' : '');
            }).join('') + '</div>' + (a.status === 'assigned' ? '<p class="dk-hint">Session 1 is checked in with the booking. Later sessions are scheduled, checked in and completed here.</p>' : '');
        }
        var mainHtml = '<div class="dk-svc"><div class="dk-svch"><span><b>' + esc(a.service.name) + '</b> <small>' + a.service.mins + ' min' + (isPkg(a) ? ' · ' + a.sessions.length + '-session package' : '') + '</small>' +
                (a.upgraded_from ? '<br><small class="dk-hint">Upgraded from ' + esc(a.upgraded_from) + '</small>' : '') + '</span><span class="dk-amt">' + peso(a.service.price) + '</span></div>' +
            (a.service.med && !locked ? '<div class="dk-g2"><div><label class="dk-lbl" for="dkDocPrice">Doctor\'s price (total for this visit)</label><input id="dkDocPrice" type="number" min="0" step="0.01" placeholder="₱0.00" value="' + (a.service.price > 0 ? a.service.price : '') + '"></div>' +
                '<div style="align-self:flex-end;"><button type="button" class="dk-btn primary" id="dkDocPriceSave">Save price</button></div></div>' +
                (a.service.price <= 0 ? '<p class="dk-hint">Walang fixed price ang serbisyong ito -- ilagay ang totoong presyo mula sa doktor.</p>' : '') : '') +
            (canAdd(a) && !isPkg(a) && !S.add ? '<button type="button" class="dk-btn" id="dkUpOpen" style="align-self:flex-start;">Upgrade service</button>' : '') +
            '<div class="dk-g2">' + slotsHtml + '<div><label class="dk-lbl" for="dkRoom">Room</label>' + (locked ? '<div class="dk-hint">' + esc(RES[a.resource_id] ? RES[a.resource_id].name : '—') + '</div>' : roomSelect(a)) + '</div></div>' +
            compsHtml +
            ('<div class="dk-g2"><div><label class="dk-lbl" for="dkSlip">' + (a.slip_aes ? 'Aesthetic slip #' : 'Slip #') + '</label>' + (locked ? '<div class="dk-hint">' + esc(a.slip || '—') + '</div>' : '<input id="dkSlip" type="text" maxlength="50" placeholder="' + (a.slip_aes ? 'Aesthetic slip number' : 'Service slip number') + '" value="' + esc(a.slip || '') + '">') + '</div>' +
             '<div><label class="dk-lbl">Slip type</label><span class="dk-slipk ' + (a.slip_aes ? 'aes' : 'spa') + '">' + (a.slip_aes ? 'Aesthetic slip' : 'Spa slip') + '</span></div></div>') +
            sessHtml + '</div>';

        // Add-ons (a multi-session add-on lists its sessions)
        var addHtml = a.addons.map(function (x, xi) {
            if (x.topup) return '<div class="dk-svc"><div class="dk-svch"><span><b>Upgrade difference</b> <small>' + (x.rows[0].paid ? 'paid' : 'to collect') + '</small></span><span class="dk-amt">' + peso(x.price) + '</span></div></div>';
            var th = x.rows[0].therapist_id;
            var rows = x.rows.length > 1 ? '<div class="dk-sess">' + x.rows.map(function (r) {
                return '<div class="dk-srow"><span class="dk-dot ' + (r.status === 'completed' ? 'done' : '') + '">' + r.n + '</span><span>Session ' + r.n + ' of ' + r.of + '<small>' + (r.status === 'completed' ? 'Done' : 'Not done yet') + '</small></span>' +
                    (!locked && r.status !== 'completed' && a.status === 'approved' ? '<button type="button" class="dk-btn ok" data-xdone="' + r.id + '">Mark done</button>' : '') + '</div>';
            }).join('') + '</div>' : '';
            var slipHtml = x.slip_aes ? ('<div class="dk-g2"><div><label class="dk-lbl" for="dkXSlip' + xi + '">Aesthetic slip #</label>' +
                (locked ? '<div class="dk-hint">' + esc(x.slip || '—') + '</div>' : '<input id="dkXSlip' + xi + '" type="text" maxlength="50" placeholder="Aesthetic slip number" value="' + esc(x.slip || '') + '" data-xslip="' + x.id + '">') + '</div>' +
                '<div><label class="dk-lbl">Slip type</label><span class="dk-slipk aes">Aesthetic slip</span></div></div>') : '';
            return '<div class="dk-svc"><div class="dk-svch"><span><b>' + esc(x.name) + '</b> <small>add-on' + (x.rows.length > 1 ? ' · ' + x.rows.length + ' sessions' : '') + (x.person ? ' · ' + esc(x.person) : '') + '</small></span><span class="dk-amt">' + peso(x.price) + '</span></div>' +
                (x.med ? '<div><label class="dk-lbl">Done by</label><div class="dk-hint">Doctor</div></div>' : locked ? '<div class="dk-hint">' + esc(TH[th] ? TH[th].name : '—') + '</div>' : '<div><label class="dk-lbl">Therapist</label>' + therSelect(x.qual, th, 'data-xth="' + xi + '"', a.status === 'pending') + '</div>') +
                slipHtml +
                rows +
                (!locked && !x.rows.some(function (r) { return r.paid || r.status === 'completed'; }) ? '<button type="button" class="dk-btn danger" data-xrm="' + xi + '" style="align-self:flex-start;">Remove add-on</button>' : '') +
                '</div>';
        }).join('');

        // The guest's other services from the same booking (Book Now books one
        // appointment per service): listed here, opened on their own.
        var others = visitOf(a).filter(function (x) { return x.id !== a.id; });
        var sibHtml = others.length ? '<div class="dk-svc"><div class="dk-svch"><span><b>Also booked for ' + esc(a.name) + '</b></span></div><div class="dk-sess">' + others.map(function (x) {
            var st = x.status === 'completed' ? 'Done' : x.status === 'approved' ? 'In session' : (guestIn(a) ? 'Next' : 'Waiting its turn');
            var who = therNames(x) || (x.service.med ? 'Doctor' : 'No therapist yet');
            return '<div class="dk-srow" data-sib="' + x.id + '" tabindex="0" style="cursor:pointer;"><span class="dk-dot' + (x.status === 'completed' ? ' done' : x.status === 'approved' ? ' in' : '') + '">' + (x.status === 'completed' ? '✓' : x.status === 'approved' ? '●' : '') + '</span>' +
                '<span>' + esc(x.service.name) + ' · ' + x.service.mins + 'm — ' + peso(x.service.price) + '<small>' + tm(x.when) + ' · ' + esc(who) + (x.resource_id && RES[x.resource_id] ? ' · ' + esc(RES[x.resource_id].name) : '') + ' · ' + st + '</small></span>' +
                '<span class="dk-hint">' + (x.bill.paid && x.bill.due <= 0 ? 'Paid' : 'Open') + ' ›</span></div>';
        }).join('') + '</div></div>' : '';

        // Bill
        var owe = sibsOwe(a);
        var addonBillLines = a.addons.map(function (x) {
            if (x.price <= 0.005) return '';
            var label = x.topup ? 'Upgrade difference' : (esc(x.name) + (x.person ? ' · ' + esc(x.person) : ''));
            var paidRows = x.rows.filter(function (r) { return r.paid; }).length;
            var tag = paidRows === x.rows.length ? ' · paid' : paidRows === 0 ? ' · to pay' : ' · partly paid';
            return '<div><span>' + label + tag + '</span><span>' + peso(x.price) + '</span></div>';
        }).join('');
        var billHtml = '<div class="dk-bill"><div><span>' + (Math.abs(b.order_total - a.service.price) > 0.01 ? 'Order total' : esc(a.service.name)) + '</span><span>' + peso(b.order_total) + '</span></div>' +
            addonBillLines +
            (b.products_due > 0 ? '<div><span>Products</span><span>' + peso(b.products_due) + '</span></div>' : '') +
            (b.discount ? '<div><span>Discount (' + esc(b.discount_type === 'voucher' && b.voucher_label ? 'voucher: ' + b.voucher_label : b.discount_type) + ')</span><span>−' + peso(b.discount) + '</span></div>' : '') +
            (b.advance ? '<div><span>Down payment' + (b.advance_method ? ' (' + esc(b.advance_method) + ')' : '') + '</span><span>−' + peso(b.advance) + '</span></div>' : '') +
            (b.paid ? '<div><span>Paid' + (b.method ? ' · ' + esc(b.method) : '') + '</span><span>' + peso(b.paid_amount) + '</span></div>' : '') +
            owe.map(function (x) { return '<div><span>' + esc(x.service.name) + (x.bill.paid ? ' · added services' : (x.bill.advance > 0 ? ' (less down payment)' : '')) + '</span><span>' + peso(x.bill.due) + '</span></div>'; }).join('') +
            '<div class="big"><span>To collect' + (owe.length ? ' · all services' : '') + '</span><span>' + peso(b.due + owe.reduce(function (t, x) { return t + x.bill.due; }, 0)) + '</span></div></div>';
        // GCash QR payment the customer sent with an online booking.
        var g = b.gcash, gcHtml = '';
        if (g) {
            var gk = g.kind === 'full' ? 'paid in full' : 'down payment';
            gcHtml = '<div class="dk-inline"><div class="dk-svch"><span><b>GCash ' + gk + '</b> <small>ref ' + esc(g.ref) + ' · sent ' + dayLabel(g.sent) + ', ' + tm(g.sent) + '</small></span><span class="dk-amt">' + peso(g.amount) + '</span></div>' +
                '<a class="dk-hint" href="payment_file.php?id=' + g.id + '" target="_blank" rel="noopener">View receipt screenshot ›</a>';
            if (g.status === 'pending' && !locked) {
                gcHtml += '<p class="dk-hint">Open the spa GCash and find this reference number. Check the amount, then verify.</p>' +
                    '<div class="dk-bar"><input type="number" id="dkGcAmt" min="0" step="0.01" value="' + g.amount + '" style="max-width:150px;" aria-label="Amount received"><span class="dk-hint">amount received</span></div>' +
                    (S.gcRej ? '<div><label class="dk-lbl" for="dkGcWhy">Why reject?</label><input id="dkGcWhy" type="text" placeholder="e.g. reference number not found"></div>' +
                        '<div class="dk-bar"><button type="button" class="dk-btn danger" id="dkGcRejSave">Reject payment</button><button type="button" class="dk-btn" id="dkGcRejX">Back</button></div>'
                      : '<div class="dk-bar"><button type="button" class="dk-btn ok" id="dkGcOk">Verify payment</button><button type="button" class="dk-btn danger" id="dkGcRej">Reject</button></div>');
            } else if (g.status === 'verified') {
                gcHtml += '<p class="dk-hint">Verified' + (g.by ? ' by ' + esc(g.by) : '') + ' · ' + peso(g.received) + ' received.</p>';
            } else if (g.status === 'rejected') {
                gcHtml += '<p class="dk-hint">Rejected' + (g.by ? ' by ' + esc(g.by) : '') + (g.reason ? ': ' + esc(g.reason) : '') + '. Collect payment at the spa.</p>';
            }
            gcHtml += '</div>';
        }
        var payForm = '';
        if (S.panel === 'checkin' && (!b.paid || b.due > 0)) {
            // Already paid but services were added since: only those are due now.
            payForm = '<div class="dk-inline">' + (b.paid ? '<p class="dk-hint">Already paid; the services added since come to ' + peso(b.due) + '.</p>' : '') +
                '<div class="dk-bar"><button type="button" class="dk-chip' + (S.payNow ? ' sel' : '') + '" data-pn="1">Pay now</button><button type="button" class="dk-chip' + (!S.payNow ? ' sel' : '') + '" data-pn="0">Pay later</button></div>' +
                (S.payNow ? (b.paid || owing() ? '' : discChips()) + methodChips(true) + oweHtml(a) + (owing() ? '<p class="dk-hint">Discounts (senior, staff…) are chosen at Complete.</p>' : '') : '<p class="dk-hint">Payment will be collected when the session is done.</p>') + '</div>';
        } else if (S.panel === 'complete' && !isLastOpen(a)) {
            var nx = nextOf(a);
            payForm = '<div class="dk-inline"><p class="dk-hint">' + esc(a.service.name) + ' is done.' + (nx ? ' <b>' + esc(nx.service.name) + '</b> starts next (booked ' + tm(nx.when) + ').' : '') +
                (owe.length || b.due > 0 ? ' Payment for all services is taken when the last service is completed.' : '') + '</p></div>';
        } else if (S.panel === 'complete' && (b.due > 0 || owe.length)) {
            payForm = '<div class="dk-inline">' + (b.paid ? '' : discChips()) + methodChips(true) +
                (a.owe ? '<p class="dk-hint">Picked at check-in: <b>' + (a.owe.m === 'charge' ? 'Charge to ' + esc(a.owe.to) : 'Unpaid') + '</b>. You can still change it.</p>' : '') + oweHtml(a) + '</div>';
        }

        var groupHtml = '';
        if (a.group && a.group_size > 1 && S.grp) {
            groupHtml = '<div class="dk-inline" id="dkGrp"><p class="dk-hint">Loading the group…</p></div>';
        }

        var extra = '';
        if (S.resched) extra += '<div class="dk-inline"><div class="dk-g2"><div><label class="dk-lbl" for="dkRd">New date</label><input id="dkRd" type="date" value="' + a.date + '"></div><div><label class="dk-lbl" for="dkRt">New time</label><input id="dkRt" type="time" value="' + a.start.slice(11, 16) + '"></div></div>' +
            '<div class="dk-bar"><button type="button" class="dk-btn primary" id="dkRsSave">Save new time</button><button type="button" class="dk-btn" id="dkRsX">Cancel</button></div></div>';
        if (S.cancelling) extra += '<div class="dk-inline">' + (a.status === 'pending' ? '<p class="dk-hint">Decline this online booking? The customer is notified.</p>'
            : '<div><label class="dk-lbl" for="dkCr">Why cancel?</label><input id="dkCr" type="text" placeholder="e.g. customer called to cancel"></div>') +
            '<div class="dk-bar"><button type="button" class="dk-btn danger" id="dkCxSave">' + (a.status === 'pending' ? 'Decline booking' : 'Cancel booking') + '</button><button type="button" class="dk-btn" id="dkCxX">Keep it</button></div></div>';

        var primary = na ? '<button type="button" class="dk-btn ' + na.cls + '" id="dkGo" style="flex:1;padding:0.7rem;">' + goLabel(a) + '</button>' : '';

        $('dkDrawer').innerHTML =
            '<div class="dk-dh"><div class="dk-drow"><h3>' + esc(a.name) + '</h3><button type="button" class="dk-x" id="dkX" aria-label="Close">✕</button></div>' +
            '<div class="dk-drow"><span class="dk-hint">' + dayLabel(a.start) + ', ' + tm(a.start) + ' · ' + esc(a.source) + (a.phone ? ' · ' + esc(a.phone) : '') + (a.note ? ' · “' + esc(a.note) + '”' : '') + '</span>' + (a.group && a.group_size > 1 ? '<span class="dk-pill p-src">Group of ' + a.group_size + '</span>' : '') + '</div>' +
            '<div class="dk-steps">' + steps + '</div></div>' +
            '<div class="dk-db">' +
            (a.legacy_two_session ? '<p class="dk-hint">This is an old 2-session package booking. Manage it in the <a href="appointments.php?view=classic">classic view</a>.</p>' : '') +
            '<div class="dk-sec"><h4>Services</h4>' + mainHtml + addHtml + sibHtml +
                addServiceHtml(a) +
                (!locked ? '<a class="dk-hint" href="appointments.php?view=classic&appt_date=' + a.date + '">Edit other details in the classic view</a>' : '') + '</div>' +
            '<div class="dk-sec"><h4>Products</h4>' + productsHtml(a) + '</div>' +
            '<div class="dk-sec"><h4><span>Payment</span>' + (a.group && a.group_size > 1 && groupOwes(a) && !locked ? '<button type="button" class="dk-btn" id="dkGrpOpen">' + (S.grp ? 'Back to this guest' : 'Pay for group') + '</button>' : '') + '</h4>' + gcHtml + billHtml + inflHtml(a) + payForm + groupHtml + '</div>' +
            (extra ? '<div class="dk-sec">' + extra + '</div>' : '') +
            '<p class="dk-err" id="dkErr"></p></div>' +
            '<div class="dk-df">' +
            (D.cashier ? '<input type="password" id="dkPin" maxlength="4" inputmode="numeric" placeholder="PIN" value="' + esc(S.pin || '') + '" style="width:80px;text-align:center;letter-spacing:0.2em;">' : '') +
            primary +
            (locked ? (D.full_access ? '<button type="button" class="dk-btn" id="dkUndo">Undo complete</button>' : '<span class="dk-hint">Only the owner or IT can undo a completed booking.</span>')
                : '<button type="button" class="dk-btn" id="dkRsOpen">Reschedule</button><button type="button" class="dk-btn danger" id="dkCxOpen">' + (a.status === 'pending' ? 'Decline' : 'Cancel') + '</button>') +
            '</div>';
        wire(a);
        if (a.group && a.group_size > 1 && S.grp) loadGroup(a);
    }
    // Influencer / PR: a free booking (₱0). Saved through set_rate_type so the
    // Daily Report counts it under Marketing Expense and the therapist gets the
    // influencer flat rate. Only before payment, without a down payment, and
    // not for multi-session packages.
    function inflHtml(a) {
        var b = a.bill;
        if (a.status === 'completed' || a.legacy_two_session) return '';
        if (a.rate_type === 'influencer') {
            return '<div class="dk-bar"><span class="dk-pill p-pkg">Influencer / PR · free</span><button type="button" class="dk-btn" id="dkInflOff">Back to regular price</button></div>';
        }
        if (b.paid || b.advance > 0 || isPkg(a) || (b.gcash && b.gcash.status !== 'rejected')) return '';
        if (!S.infl) return '<button type="button" class="dk-btn" id="dkInflOpen" style="align-self:flex-start;">Influencer / PR (free)</button>';
        return '<div class="dk-inline"><p class="dk-hint"><b>Make this a free Influencer / PR booking?</b> The price becomes ₱0, it is counted as a Marketing Expense in the Daily Report, and the therapist gets the influencer rate when it is completed. Add-ons are still charged.</p>' +
            '<div class="dk-bar"><button type="button" class="dk-btn primary" id="dkInflSave">Yes, make it free</button><button type="button" class="dk-btn" id="dkInflX">Keep the price</button></div></div>';
    }
    // Anyone in this booking's group still owing (a paid guest's later add-ons count).
    function groupOwes(a) {
        return D.appointments.some(function (x) { return x.group === a.group && x.status !== 'completed' && x.rate_type !== 'influencer' && x.bill.due > 0; });
    }
    function goLabel(a) {
        var na = nextAction(a), b = a.bill; if (!na) return '';
        if (na.k === 'checkin' && S.panel === 'checkin') return b.due <= 0 && !sibsOwe(a).length ? 'Check in' : (!S.payNow ? 'Check in · pay later' : S.method === 'unpaid' ? 'Check in · Unpaid' : S.method === 'charge' ? 'Check in · Charge to ' + (oweTo() || '…') : 'Check in & take ' + peso(dueWithDisc(a)));
        if (na.k === 'complete' && !isLastOpen(a)) return na.l;
        if (na.k === 'complete' && dueWithDisc(a) <= 0) return 'Complete';
        if (na.k === 'complete' && S.panel === 'complete') return S.method === 'unpaid' ? 'Complete · Unpaid ' + peso(dueWithDisc(a)) : S.method === 'charge' ? 'Complete · Charge to ' + (oweTo() || '…') + ' ' + peso(dueWithDisc(a)) : 'Complete & take ' + peso(dueWithDisc(a));
        return na.l;
    }
    function discChips() {
        var extra = '';
        if (S.disc === 'voucher') extra = '<div class="dk-bar" style="margin-top:0.35rem;">' + Object.keys(VSCOPES).map(function (k) { return '<button type="button" class="dk-chip sm' + ((S.vs || 'all') === k ? ' sel' : '') + '" data-vs="' + k + '">' + esc(VSCOPES[k]) + '</button>'; }).join('') + '</div>' +
            '<div class="dk-bar" style="margin-top:0.35rem;"><input type="text" id="dkVl" maxlength="60" placeholder="Voucher no. (optional)" value="' + esc(S.vl || '') + '" style="flex:1 1 200px;min-width:0;" aria-label="Voucher number">' + '</div><div class="dk-bar" style="margin-top:0.35rem;"><input type="number" id="dkDv" min="0" step="1" placeholder="' + (S.vt === 'percent' ? 'Voucher %' : 'Voucher amount ₱') + '" value="' + esc(S.dv) + '" style="max-width:150px;">' +
            '<button type="button" class="dk-chip sm' + (S.vt !== 'percent' ? ' sel' : '') + '" data-vt="fixed">₱ off</button><button type="button" class="dk-chip sm' + (S.vt === 'percent' ? ' sel' : '') + '" data-vt="percent">% off</button></div>';
        if (S.disc === 'celebration') extra = '<div class="dk-bar" style="margin-top:0.35rem;"><input type="number" id="dkDv" min="0" max="100" step="1" placeholder="Celebration %" value="' + esc(S.dv) + '" style="max-width:150px;"><span class="dk-hint">% off</span></div>';
        var a = byId(S.open), info = '';
        if (a && isPersonDisc(S.disc)) {
            var visit = [a].concat(sibsOwe(a)).filter(function (x) { return !x.bill.paid; });
            var off = [];
            visit.forEach(function (x) { if (x.service.nodisc) off.push(x.service.name); x.addons.forEach(function (y) { if (y.nodisc) off.push(y.name); }); });
            if (a.people > 1) info += '<div class="dk-bar" style="margin-top:0.35rem;align-items:center;"><span class="dk-hint">How many of the ' + a.people + ' people?</span>' +
                '<button type="button" class="dk-chip sm" data-dp="-1" aria-label="Fewer">−</button><b>' + Math.min(S.dp || 1, a.people) + '</b><button type="button" class="dk-chip sm" data-dp="1" aria-label="More">+</button></div>';
            if (S.disc === 'voucher') {
                var ve = visit.reduce(function (t, x) { return t + eligOf(x, x === a); }, 0);
                info += '<p class="dk-hint" style="margin-top:0.35rem;">' + esc(VSCOPES[S.vs || 'all']) + ': for ' + peso(ve) + ' of this bill' + (S.vs && S.vs !== 'all' ? ' (only its own services)' : ' (all services)') + '.</p>';
            } else if (off.length) info += '<p class="dk-hint" style="margin-top:0.35rem;">No ' + (DISC.filter(function (d) { return d[0] === S.disc; })[0] || ['', 'this discount'])[1].replace(/ \d+%$/, '') + ' discount on: ' + off.map(esc).join(', ') + ' (Daytime promos, nails and lash).</p>';
        }
        return '<div><label class="dk-lbl">Discount</label><div class="dk-bar">' + DISC.map(function (d) { return '<button type="button" class="dk-chip sm' + (S.disc === d[0] ? ' sel' : '') + '" data-disc="' + d[0] + '">' + d[1] + '</button>'; }).join('') + '</div>' + extra + info + '</div>';
    }
    // What will actually be collected with the discount chosen in the panel,
    // for this service and the guest's other unpaid services (paid together
    // through pay_group: discount on the full price, then the advances off).
    function dueWithDisc(a) {
        var list = [a].concat(sibsOwe(a)), base = 0, elig = 0, adv = 0, paidDue = 0, prod = 0;
        list.forEach(function (x) {
            var b = x.bill;
            if (b.paid) paidDue += b.due;
            else { base += b.order_total + b.addons - b.discount; elig += eligOf(x, x === a); adv += b.advance; prod += b.products_due || 0; }
        });
        // Products on the bill take no service discount.
        return paidDue + prod + Math.max(0, base - discAmt(base, S, elig) - adv);
    }
    // Pay this guest's services in one go (book_now_pay_group), then run the
    // step (check in / complete) on this service, which is then already paid.
    function payGuestThen(a, step) {
        var map = {}; map[a.name] = { type: S.disc, value: parseFloat(S.dv) || 0, vtype: S.vt === 'percent' ? 'percent' : 'fixed', label: S.disc === 'voucher' ? voucherLabel(S.vs, S.vl) : '', scope: S.vs || 'all' };
        return post('pay_group', a.id, { booking_group: a.group, guest_discounts: JSON.stringify(map), pay_method: S.method }).then(step);
    }
    function methodChips(allowOwe) {
        function chip(p, cls) { return '<button type="button" class="dk-chip sm' + cls + (S.method === p[0] ? ' sel' : '') + '" data-pm="' + p[0] + '">' + p[1] + '</button>'; }
        return '<div><label class="dk-lbl">Payment method</label><div class="dk-bar">' + PAYS.map(function (p) { return chip(p, ''); }).join('') +
            (allowOwe ? '<span class="dk-sep" aria-hidden="true"></span>' + OWE.map(function (p) { return chip(p, ' owe'); }).join('') : '') + '</div></div>';
    }

    function wire(a) {
        var W = $('dkDrawer'), err = function (m) { $('dkErr').textContent = m; };
        $('dkX').onclick = closeDrawer;
        var pinEl = $('dkPin'); if (pinEl) pinEl.oninput = function () { S.pin = pinEl.value; }; // kept across redraws
        wireAdd(a);
        wireProducts(a);
        W.querySelectorAll('[data-slot]').forEach(function (s) { s.onchange = function () { if (s.value) post('assign_person_slot', a.id, { person_slot: s.dataset.slot, therapist_id: s.value, override: isOvr(s) }, true); }; });
        W.querySelectorAll('[data-pkgcomp]').forEach(function (s) { s.onchange = function () { post('assign_package_component_therapist', a.id, { component_service_id: s.dataset.pkgcomp, person_slot: s.dataset.pkgslot, therapist_id: s.value, override: isOvr(s) }, true); }; });
        W.querySelectorAll('[data-xth]').forEach(function (s) { s.onchange = function () {
            if (!s.value) return;
            var rows = a.addons[+s.dataset.xth].rows, chain = Promise.resolve();
            rows.forEach(function (r) { chain = chain.then(function () { return post('assign_extra_therapist', a.id, { aes_id: r.id, therapist_id: s.value }, true); }); });
        }; });
        var docPriceBtn = $('dkDocPriceSave');
        if (docPriceBtn) docPriceBtn.onclick = function () {
            var val = ($('dkDocPrice') || {}).value;
            if (val === '' || isNaN(val) || parseFloat(val) < 0) return err('Enter a valid amount.');
            post('set_doctor_price', a.id, { doctor_price: val }, true, false, 'Price saved');
        };
        var room = $('dkRoom'); if (room) room.onchange = function () { if (room.value) post('set_resource', a.id, { resource_id: room.value }); };
        var slip = $('dkSlip'); if (slip) slip.onchange = function () { post('set_slip', a.id, { slip_number: slip.value.trim() }); };
        W.querySelectorAll('[data-xslip]').forEach(function (inp) { inp.onchange = function () { post('set_extra_slip', a.id, { extra_id: inp.dataset.xslip, slip_number: inp.value.trim() }); }; });
        W.querySelectorAll('[data-xrm]').forEach(function (bt) { bt.onclick = function () {
            var rows = a.addons[+bt.dataset.xrm].rows, chain = Promise.resolve();
            rows.forEach(function (r) { chain = chain.then(function () { return post('remove_extra_service', a.id, { extra_id: r.id }, true); }); });
        }; });
        W.querySelectorAll('[data-xdone]').forEach(function (bt) { bt.onclick = function () { post('complete_extra_session', a.id, { extra_id: bt.dataset.xdone }, true); }; });
        W.querySelectorAll('[data-ssched]').forEach(function (bt) { bt.onclick = function () { S.schedFor = +bt.dataset.ssched; renderDrawer(); }; });
        W.querySelectorAll('[data-sx]').forEach(function (bt) { bt.onclick = function () { S.schedFor = null; renderDrawer(); }; });
        W.querySelectorAll('[data-ssave]').forEach(function (bt) { bt.onclick = function () {
            if (!$('dkSd').value) return err('Pick a date and time for this session.');
            S.schedFor = null;
            post('assign_session', a.id, { session_id: bt.dataset.ssave, session_date: $('dkSd').value, session_therapist_id: ($('dkSt') || {}).value || '' });
        }; });
        W.querySelectorAll('[data-sin]').forEach(function (bt) { bt.onclick = function () { post('checkin_session', a.id, { session_id: bt.dataset.sin }); }; });
        W.querySelectorAll('[data-sdone]').forEach(function (bt) { bt.onclick = function () { post('complete_session', a.id, { session_id: bt.dataset.sdone }); }; });
        W.querySelectorAll('[data-pn]').forEach(function (bt) { bt.onclick = function () { S.payNow = bt.dataset.pn === '1'; renderDrawer(); }; });
        W.querySelectorAll('[data-disc]').forEach(function (bt) { bt.onclick = function () { S.disc = bt.dataset.disc; S.dv = ''; renderDrawer(); }; });
        W.querySelectorAll('[data-dp]').forEach(function (bt) { bt.onclick = function () { S.dp = Math.max(1, Math.min(a.people, (S.dp || 1) + +bt.dataset.dp)); renderDrawer(); }; });
        W.querySelectorAll('[data-vt]').forEach(function (bt) { bt.onclick = function () { S.vt = bt.dataset.vt; renderDrawer(); }; });
        var vlEl = $('dkVl'); if (vlEl) vlEl.oninput = function () { S.vl = vlEl.value; };
        W.querySelectorAll('[data-vs]').forEach(function (bt) { bt.onclick = function () { S.vs = bt.dataset.vs; renderDrawer(); }; });
        var dvEl = $('dkDv'); if (dvEl) dvEl.oninput = function () { S.dv = dvEl.value; var g = $('dkGo'), a2 = byId(S.open); if (g && a2) g.textContent = goLabel(a2); };
        W.querySelectorAll('[data-pm]').forEach(function (bt) { bt.onclick = function () { S.method = bt.dataset.pm; renderDrawer(); }; });
        var bill = $('dkBill'); if (bill) bill.oninput = function () { S.bill = bill.value; var g = $('dkGo'); if (g) g.textContent = goLabel(a); };

        var go = $('dkGo');
        if (go) go.onclick = function () {
            var na = nextAction(a), b = a.bill;
            if (D.cashier && !/^\d{4}$/.test(($('dkPin') || {}).value || '') && na.k !== 'approve') return err('Enter your 4-digit PIN.');
            if (na.k === 'approve') {
                var m = missing(a, false); if (m.length) return err('Choose a ' + m.join(', ') + ' first.');
                return post('approve_pending', a.id, { resource_id: a.resource_id || '' }, true, true);
            }
            if (na.k === 'checkin') {
                var m2 = missing(a, true); if (m2.length) return err('Choose a ' + m2.join(', ') + ' first.');
                // Nothing to collect (paid, or covered by the down payment): just check in.
                if (b.due <= 0 && !sibsOwe(a).length) return post('checkin_appointment', a.id, { pay_choice: 'later' }, false, true);
                if (S.panel !== 'checkin') { S.panel = 'checkin'; S.grp = false; return renderDrawer(); }
                if (S.payNow && !S.method) return err('Choose a payment method, or pick Pay later.');
                if (S.payNow && owing()) {
                    if (S.method === 'charge' && !oweTo()) return err('Type the company or hotel to charge it to.');
                    return post('checkin_appointment', a.id, { pay_choice: 'later', owe_method: S.method, owe_to: S.method === 'charge' ? oweTo() : '' }, false, true);
                }
                if (S.payNow && discNeedsValue(S)) return err(S.disc === 'voucher' ? 'Type the voucher amount.' : 'Type the celebration %.');
                if (S.payNow && sibsOwe(a).length) return payGuestThen(a, function () { return post('checkin_appointment', a.id, { pay_choice: 'later' }, false, true); });
                if (!S.payNow && sibs(a).length) return post('checkin_appointment', a.id, { pay_choice: 'later' }, false, true);
                return post('checkin_appointment', a.id, { pay_choice: S.payNow ? 'now' : 'later', pay_method: S.method || 'cash', discount_type: S.payNow && !b.paid ? S.disc : 'none', voucher_type: S.vt === 'percent' ? 'percent' : 'fixed', voucher_value: S.payNow ? (parseFloat(S.dv) || 0) : 0, voucher_label: S.disc === 'voucher' ? voucherLabel(S.vs, S.vl) : '', voucher_scope: S.vs || 'all', discount_people: a.people > 1 ? Math.min(S.dp || 1, a.people) : 0 }, false, true);
            }
            if (na.k === 'start') {
                var m3 = missing(a, true); if (m3.length) return err('Choose a ' + m3.join(', ') + ' first.');
                return post('checkin_appointment', a.id, { pay_choice: 'later' }, false, true);
            }
            if (na.k === 'complete' && !isLastOpen(a)) {
                // Not the guest's last service: complete it without payment
                // (unless already paid) and start the next one at its time.
                if (S.panel !== 'complete') { S.panel = 'complete'; S.grp = false; return renderDrawer(); }
                var nx2 = nextOf(a);
                // Back to the board after; the next service shows In session on the card.
                return post('complete', a.id, { complete_pay_method: b.due > 0 ? 'later' : 'cash', complete_unpaid_billto: '', complete_disc_type: 'none', complete_voucher_type: 'cash', complete_voucher_value: 0, voucher_label: '', celebration_discount: 0, advance_payment: 0 }, false, true)
                    .then(function () { if (nx2 && !missing(nx2, true).length) return post('checkin_appointment', nx2.id, { pay_choice: 'later' }, false, true); });
            }
            if (na.k === 'complete') {
                var oweAll = b.due + sibsOwe(a).reduce(function (t, x) { return t + x.bill.due; }, 0);
                if (oweAll > 0 && S.panel !== 'complete') { S.panel = 'complete'; S.grp = false; return renderDrawer(); }
                if (oweAll > 0 && !S.method) return err('Choose how the customer paid.');
                if (b.due > 0 && !b.paid && discNeedsValue(S)) return err(S.disc === 'voucher' ? 'Type the voucher amount.' : 'Type the celebration %.');
                if (S.method === 'charge' && !oweTo()) return err('Type the company or hotel to charge it to.');
                if (!owing() && sibsOwe(a).length) return payGuestThen(a, function () {
                    return post('complete', a.id, { complete_pay_method: S.method || 'cash', complete_unpaid_billto: '', complete_disc_type: 'none', complete_voucher_type: 'cash', complete_voucher_value: 0, voucher_label: '', celebration_discount: 0, advance_payment: 0 }, false, true);
                });
                return post('complete', a.id, {
                    // Nothing left to collect: recorded under the down payment's method.
                    complete_pay_method: S.method || (b.advance > 0 && b.advance_method ? b.advance_method : 'cash'), complete_unpaid_billto: S.method === 'charge' ? oweTo() : '',
                    complete_disc_type: b.paid ? 'none' : S.disc, discount_people: a.people > 1 ? Math.min(S.dp || 1, a.people) : 0, complete_voucher_type: S.vt === 'percent' ? 'percent' : 'cash', complete_voucher_value: b.paid ? 0 : (parseFloat(S.dv) || 0), voucher_label: !b.paid && S.disc === 'voucher' ? voucherLabel(S.vs, S.vl) : '', voucher_scope: S.vs || 'all',
                    celebration_discount: 0, advance_payment: 0
                }, false, true);
            }
        };
        var rso = $('dkRsOpen'); if (rso) rso.onclick = function () { S.resched = !S.resched; S.cancelling = false; renderDrawer(); };
        var rsx = $('dkRsX'); if (rsx) rsx.onclick = function () { S.resched = false; renderDrawer(); };
        var rss = $('dkRsSave'); if (rss) rss.onclick = function () {
            if (D.cashier && !/^\d{4}$/.test($('dkPin').value)) return err('Enter your 4-digit PIN.');
            S.resched = false; post('reschedule', a.id, { new_date: $('dkRd').value, new_time: $('dkRt').value });
        };
        var cxo = $('dkCxOpen'); if (cxo) cxo.onclick = function () { S.cancelling = true; S.resched = false; renderDrawer(); };
        var cxx = $('dkCxX'); if (cxx) cxx.onclick = function () { S.cancelling = false; renderDrawer(); };
        var cxs = $('dkCxSave'); if (cxs) cxs.onclick = function () {
            if (D.cashier && !/^\d{4}$/.test($('dkPin').value)) return err('Enter your 4-digit PIN.');
            S.cancelling = false;
            if (a.status === 'pending') post('decline', a.id, {});
            else post('cancel', a.id, { cancel_reason: ($('dkCr') || {}).value || '' });
        };
        var undo = $('dkUndo'); if (undo) undo.onclick = function () { post('revert_complete', a.id, {}); };
        var io = $('dkInflOpen'); if (io) io.onclick = function () { S.infl = true; S.panel = null; S.grp = false; renderDrawer(); };
        var ix = $('dkInflX'); if (ix) ix.onclick = function () { S.infl = false; renderDrawer(); };
        var isv = $('dkInflSave'); if (isv) isv.onclick = function () {
            if (D.cashier && !/^\d{4}$/.test($('dkPin').value)) return err('Enter your 4-digit PIN.');
            S.infl = false; post('set_rate_type', a.id, { rate_type: 'influencer' });
        };
        var ioff = $('dkInflOff'); if (ioff) ioff.onclick = function () {
            if (D.cashier && !/^\d{4}$/.test($('dkPin').value)) return err('Enter your 4-digit PIN.');
            post('set_rate_type', a.id, { rate_type: 'regular' });
        };
        $('dkDrawer').querySelectorAll('[data-sib]').forEach(function (r) {
            r.onclick = function () { openDrawer(+r.dataset.sib); };
            r.onkeydown = function (e) { if (e.key === 'Enter') openDrawer(+r.dataset.sib); };
        });
        var gok = $('dkGcOk'); if (gok) gok.onclick = function () {
            if (D.cashier && !/^\d{4}$/.test($('dkPin').value)) return err('Enter your 4-digit PIN.');
            var amt = parseFloat($('dkGcAmt').value) || 0;
            if (amt <= 0) return err('Enter the amount received.');
            post('verify_manual_payment', a.id, { mp_id: a.bill.gcash.id, amount_received: amt });
        };
        var grj = $('dkGcRej'); if (grj) grj.onclick = function () { S.gcRej = true; renderDrawer(); };
        var grx = $('dkGcRejX'); if (grx) grx.onclick = function () { S.gcRej = false; renderDrawer(); };
        var grs = $('dkGcRejSave'); if (grs) grs.onclick = function () {
            if (D.cashier && !/^\d{4}$/.test($('dkPin').value)) return err('Enter your 4-digit PIN.');
            var why = ($('dkGcWhy').value || '').trim();
            if (!why) return err('Say why the payment is rejected.');
            S.gcRej = false; post('reject_manual_payment', a.id, { mp_id: a.bill.gcash.id, reject_reason: why });
        };
        var gpo = $('dkGrpOpen'); if (gpo) gpo.onclick = function () { S.grp = !S.grp; if (S.grp) S.panel = null; renderDrawer(); };
    }

    // ── Pay for group (same action as the classic view) ───────────────────
    function loadGroup(a) {
        fetch('appointments.php?ajax=group_bill&group=' + encodeURIComponent(a.group), { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                var box = $('dkGrp'); if (!box) return;
                var G = (data.guests || []).map(function (g) { g.on = true; g.disc = 'none'; g.dv = ''; g.vt = 'fixed'; g.vl = ''; return g; });
                var method = null;
                function gElig(g) { return g.disc === 'voucher' ? (g.elig || {})[g.vs || 'all'] : g.eligible; }
                function total() { return G.reduce(function (t, g) { return g.on ? t + Math.max(0, g.subtotal - discAmt(g.subtotal, g, gElig(g)) - (g.advance || 0)) : t; }, 0); }
                function draw() {
                    if (!G.length) { box.innerHTML = '<p class="dk-hint">Everyone in this group has already paid.</p>'; return; }
                    box.innerHTML = G.map(function (g, i) {
                        return '<div><label class="dk-lbl"><input type="checkbox" data-gi="' + i + '"' + (g.on ? ' checked' : '') + '> ' + esc(g.name) + ' · ' + peso(g.subtotal) + (g.advance > 0 ? ' · advance −' + peso(g.advance) : '') + (g.disc !== 'none' && g.disc !== 'celebration' && gElig(g) < g.subtotal - 0.005 ? ' · discount on ' + peso(gElig(g)) + (g.disc === 'voucher' ? ' (' + esc(VSCOPES[g.vs || 'all']) + ')' : ' (no Daytime, nails, lash)') : '') + '</label><div class="dk-bar">' +
                            DISC.map(function (d) { return '<button type="button" class="dk-chip sm' + (g.disc === d[0] ? ' sel' : '') + '" data-gd="' + i + ',' + d[0] + '">' + d[1] + '</button>'; }).join('') + '</div>' +
                            (g.disc === 'voucher' || g.disc === 'celebration' ? '<div class="dk-bar" style="margin-top:0.3rem;"><input type="number" min="0" data-gv="' + i + '" value="' + esc(g.dv) + '" placeholder="' + (g.disc === 'celebration' ? 'Celebration %' : (g.vt === 'percent' ? 'Voucher %' : 'Voucher ₱')) + '" style="max-width:130px;">' +
                                (g.disc === 'voucher' ? '<button type="button" class="dk-chip sm' + (g.vt !== 'percent' ? ' sel' : '') + '" data-gvt="' + i + ',fixed">₱ off</button><button type="button" class="dk-chip sm' + (g.vt === 'percent' ? ' sel' : '') + '" data-gvt="' + i + ',percent">% off</button>' +
                                    '<input type="text" maxlength="60" data-gvl="' + i + '" value="' + esc(g.vl) + '" placeholder="Voucher no. (optional)" style="flex:1 1 160px;min-width:0;" aria-label="Voucher number">' : '') + '</div>' +
                                (g.disc === 'voucher' ? '<div class="dk-bar" style="margin-top:0.3rem;">' + Object.keys(VSCOPES).map(function (k) { return '<button type="button" class="dk-chip sm' + ((g.vs || 'all') === k ? ' sel' : '') + '" data-gvs="' + i + ',' + k + '">' + esc(VSCOPES[k]) + '</button>'; }).join('') + '</div>' : '') : '') +
                            '</div>';
                    }).join('') +
                    '<div class="dk-bar">' + PAYS.map(function (p) { return '<button type="button" class="dk-chip sm' + (method === p[0] ? ' sel' : '') + '" data-gm="' + p[0] + '">' + p[1] + '</button>'; }).join('') + '</div>' +
                    '<button type="button" class="dk-btn ok" id="dkGrpPay">Record ' + peso(total()) + ' for the group</button>';
                    box.querySelectorAll('[data-gi]').forEach(function (c) { c.onchange = function () { G[+c.dataset.gi].on = c.checked; draw(); }; });
                    box.querySelectorAll('[data-gd]').forEach(function (c) { c.onclick = function () { var p = c.dataset.gd.split(','); G[+p[0]].disc = p[1]; G[+p[0]].dv = ''; draw(); }; });
                    box.querySelectorAll('[data-gvt]').forEach(function (c) { c.onclick = function () { var p = c.dataset.gvt.split(','); G[+p[0]].vt = p[1]; draw(); }; });
                    box.querySelectorAll('[data-gv]').forEach(function (c) { c.oninput = function () { G[+c.dataset.gv].dv = c.value; $('dkGrpPay').textContent = 'Record ' + peso(total()) + ' for the group'; }; });
                    box.querySelectorAll('[data-gm]').forEach(function (c) { c.onclick = function () { method = c.dataset.gm; draw(); }; });
                    box.querySelectorAll('[data-gvl]').forEach(function (c) { c.oninput = function () { G[+c.dataset.gvl].vl = c.value; }; });
                    box.querySelectorAll('[data-gvs]').forEach(function (c) { c.onclick = function () { var p = c.dataset.gvs.split(','); G[+p[0]].vs = p[1]; draw(); }; });
                    $('dkGrpPay').onclick = function () {
                        var map = {}, need = null;
                        G.forEach(function (g) { if (!g.on) return; if (discNeedsValue(g)) need = g.name; map[g.name] = { type: g.disc, value: parseFloat(g.dv) || 0, vtype: g.vt, label: g.disc === 'voucher' ? voucherLabel(g.vs, g.vl) : '', scope: g.vs || 'all' }; });
                        if (need) return ($('dkErr').textContent = 'Type the discount amount for ' + need + '.');
                        if (!Object.keys(map).length) return ($('dkErr').textContent = 'Tick at least one guest.');
                        if (!method) return ($('dkErr').textContent = 'Choose a payment method.');
                        if (D.cashier && !/^\d{4}$/.test($('dkPin').value)) return ($('dkErr').textContent = 'Enter your 4-digit PIN.');
                        S.grp = false;
                        post('pay_group', a.id, { booking_group: a.group, guest_discounts: JSON.stringify(map), pay_method: method });
                    };
                }
                draw();
            });
    }

    // Dashboard: open a booking from the Live Resource Grid. A customer with
    // several services from one booking opens on the service that's on now
    // (or next), with the others listed in the same panel.
    window.openApptPanel = function (id) {
        function go() {
            var a = byId(id); if (!a) return toast('That booking is no longer open. Refresh the page.', true);
            var v = visitOf(a).filter(function (x) { return x.status !== 'completed'; });
            var cur = v.filter(function (x) { return x.status === 'approved'; })[0] || v[0] || a;
            openDrawer(cur.id);
        }
        return load().then(go);
    };
    <?php if (!$DESK_MODAL && !empty($message)): ?>toast(<?php echo json_encode($message); ?>, <?php echo json_encode(($message_type ?? '') === 'danger'); ?>);<?php endif; ?>
    // Loaded on the Dashboard too (not just the standalone board) so
    // #dkPendingLane has something to show without waiting for a click.
    load();
    setInterval(function () { if (!S.open && !document.hidden) load(); }, 60000);
})();
</script>
