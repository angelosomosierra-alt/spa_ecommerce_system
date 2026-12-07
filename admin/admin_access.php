<?php
/**
 * admin_access.php
 * Single source of truth for admin page roles and access enforcement.
 *
 * Usage in every protected admin page, right after require_once '../config.php':
 *   require_once __DIR__ . '/admin_access.php';
 *   enforce_page_access();
 *
 * admin_header.php also requires this file so admin_nav_items() is always available.
 */

/**
 * Full role map — matches the sidebar in admin_header.php plus sub-pages.
 * Key  : PHP file name without .php extension (basename of __FILE__).
 * Value: admin_role values that are permitted on that page.
 */
function admin_page_roles(): array {
    return [
        // ── Main nav (all roles present in the sidebar) ───────────────────────
        'index'                 => ['owner','it','hr','marketing','accounting','cashier'],
        'services'              => ['owner','it','hr','marketing','accounting'],
        'products'              => ['owner','it','hr','marketing','accounting'],
        'inventory'             => ['owner','it','hr','marketing','accounting'],
        'categories'            => ['owner','it','hr','marketing','accounting'],
        'resources'             => ['owner','it','hr','marketing','accounting'],
        'users'                 => ['owner','it','hr','marketing','accounting'],
        'staff'                 => ['owner','it','hr','marketing','accounting'],
        'appointments'          => ['owner','it','hr','marketing','accounting','cashier'],
        'orders'                => ['owner','it','hr','marketing','accounting','cashier'],
        'therapists'            => ['owner','it','hr','marketing','accounting','cashier'],
        'analytics'             => ['owner','it','hr','marketing','accounting'],
        'walkin'                => ['owner','it','hr','cashier','marketing','accounting'],
        'partners'              => ['owner','it','hr','marketing','accounting'],
        'vouchers'              => ['owner','it','hr','marketing','accounting'],
        'discounts'             => ['owner','it','hr','marketing','accounting'],
        'daily_report'          => ['owner','it','hr','marketing','accounting','cashier'],
        'activity'              => ['owner','it','hr','marketing','accounting'],
        'payment_log'           => ['owner','it','accounting'],
        'help'                  => ['owner','it','hr','marketing','accounting','cashier'],
        'drawer_turnover'       => ['owner','it','hr','marketing','accounting','cashier'],
        // ── Sub-pages (no sidebar entry) ─────────────────────────────────────
        'assign_therapist'      => ['owner','it','hr','marketing','accounting','cashier'],
        'feedback'              => ['owner','it','hr','marketing','accounting'],
        'export_sales'          => ['owner','it','hr','marketing','accounting'],
        'receptionist_settings' => ['owner'],
        'fix_double_encoded_text' => ['owner','it'],
    ];
}

/**
 * Return the full nav definition, filtered for display by the caller.
 * Replaces the hardcoded $all_nav array in admin_header.php.
 */
function admin_nav_items(): array {
    return [
        ['file' => 'index',        'label' => 'Dashboard',    'roles' => ['owner','it','hr','marketing','accounting','cashier']],
        ['file' => 'services',     'label' => 'Services',     'roles' => ['owner','it','hr','marketing','accounting']],
        ['file' => 'products',     'label' => 'Products',     'roles' => ['owner','it','hr','marketing','accounting']],
        ['file' => 'inventory',    'label' => 'Inventory',    'roles' => ['owner','it','hr','marketing','accounting']],
        ['file' => 'categories',   'label' => 'Categories',   'roles' => ['owner','it','hr','marketing','accounting']],
        ['file' => 'resources',    'label' => 'Resources',    'roles' => ['owner','it','hr','marketing','accounting']],
        ['file' => 'users',        'label' => 'Users',        'roles' => ['owner','it','hr','marketing','accounting']],
        ['file' => 'staff',        'label' => 'Staff',        'roles' => ['owner','it','hr','marketing','accounting']],
        ['file' => 'appointments', 'label' => 'Appointments', 'roles' => ['owner','it','hr','marketing','accounting','cashier']],
        ['file' => 'orders',       'label' => 'Orders',       'roles' => ['owner','it','hr','marketing','accounting','cashier']],
        ['file' => 'therapists',   'label' => 'Therapists',   'roles' => ['owner','it','hr','marketing','accounting','cashier']],
        ['file' => 'analytics',    'label' => 'Analytics',    'roles' => ['owner','it','hr','marketing','accounting']],
        // Walk-in is no longer in the menu: Book Now (Dashboard) and the calendar
        // cover it. The page itself still works for old links and its PayMongo returns.
        ['file' => 'partners',     'label' => 'Partners',     'roles' => ['owner','it','hr','marketing','accounting']],
        ['file' => 'discounts',    'label' => 'Discounts',    'roles' => ['owner','it','hr','marketing','accounting']],
        ['file' => 'daily_report', 'label' => 'Daily Report', 'roles' => ['owner','it','hr','marketing','accounting','cashier']],
        ['file' => 'activity',    'label' => 'Activity Log', 'roles' => ['owner','it','hr','marketing','accounting']],
        ['file' => 'payment_log', 'label' => 'Payment Log',  'roles' => ['owner','it','accounting']],
        ['file' => 'help',        'label' => 'Help / Guide', 'roles' => ['owner','it','hr','marketing','accounting','cashier']],
    ];
}

/**
 * Returns the list of admin_role values that $creator_role is permitted to create.
 * 'owner' is intentionally absent from every list — no UI path should create owners.
 */
function creatable_roles(string $creator_role): array {
    if ($creator_role === 'owner') return ['cashier', 'marketing', 'it', 'hr', 'accounting'];
    return []; // only owner may create accounts
}

/**
 * Abort with a redirect if the current admin's role is not in the allowed list
 * for this page. Unknown pages default to owner-only.
 *
 * Must be called after config.php has been loaded (session is started there).
 */
function enforce_page_access(): void {
    if (!is_logged_in() || !is_admin()) {
        header('Location: ' . BASE_URL . 'admin/admin_login.php');
        exit();
    }

    $page    = basename($_SERVER['SCRIPT_FILENAME'], '.php');
    $role    = current_admin_role();
    $allowed = admin_page_roles()[$page] ?? ['owner'];

    if (!in_array($role, $allowed, true)) {
        header('Location: ' . BASE_URL . 'admin/appointments.php?access_denied=1');
        exit();
    }

    // Unknown role, and the receptionist's one-device session + login hours (config.php).
    admin_session_checks();
}
