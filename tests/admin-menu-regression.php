<?php
/**
 * FaceWall WordPress admin navigation regression.
 * Simulates WordPress' implicit parent-submenu creation.
 * Run with: php tests/admin-menu-regression.php
 */
error_reporting(E_ALL);
define('ABSPATH', __DIR__ . '/../');

$GLOBALS['test_actions'] = [];
$GLOBALS['test_parent_pages'] = [];
$GLOBALS['test_submenus'] = [];

function add_action($hook, $callback, $priority = 10, $accepted_args = 1) {
    $GLOBALS['test_actions'][$hook][] = [
        'callback' => $callback,
        'priority' => (int) $priority,
    ];
}
function plugins_url($path = '', $base = '') {
    return 'https://example.test/wp-content/plugins/' . basename(dirname($base)) . '/' . ltrim($path, '/');
}
function add_menu_page($title, $menu_title, $capability, $slug, $callback, $icon = '') {
    $GLOBALS['test_parent_pages'][$slug] = compact('title', 'menu_title', 'capability', 'slug', 'callback', 'icon');
}
function add_submenu_page($parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback) {
    // Like WordPress, register an implicit parent submenu the first time a
    // distinct child page is added to a top-level menu.
    if (!isset($GLOBALS['test_submenus'][$parent_slug])) {
        $GLOBALS['test_submenus'][$parent_slug] = [];
    }
    if ($parent_slug !== $menu_slug && count($GLOBALS['test_submenus'][$parent_slug]) === 0) {
        $GLOBALS['test_submenus'][$parent_slug][] = [
            'title' => $GLOBALS['test_parent_pages'][$parent_slug]['menu_title'] ?? '',
            'slug' => $parent_slug,
            'callback' => $GLOBALS['test_parent_pages'][$parent_slug]['callback'] ?? '',
        ];
    }
    $GLOBALS['test_submenus'][$parent_slug][] = [
        'title' => $menu_title,
        'slug' => $menu_slug,
        'callback' => $callback,
        'capability' => $capability,
    ];
}
function remove_submenu_page($menu_slug, $submenu_slug) {
    foreach ($GLOBALS['test_submenus'][$menu_slug] ?? [] as $index => $item) {
        if ($item['slug'] === $submenu_slug) {
            unset($GLOBALS['test_submenus'][$menu_slug][$index]);
            return $item;
        }
    }
    return false;
}
$GLOBALS['test_admin'] = true;
$GLOBALS['test_nonce_valid'] = true;
$GLOBALS['test_user_id'] = 0;
$GLOBALS['test_contact_id'] = 0;
$GLOBALS['test_eligible'] = false;
$GLOBALS['test_civi_failure'] = false;
$GLOBALS['test_registered_shortcodes'] = [];
function add_shortcode($tag, $callback) { $GLOBALS['test_registered_shortcodes'][$tag] = $callback; }
function get_current_user_id() { return $GLOBALS['test_user_id']; }
function civicrm_initialize() {
    if ($GLOBALS['test_civi_failure']) { throw new RuntimeException('CiviCRM unavailable'); }
}
class CRM_Core_BAO_UFMatch {
    public static function getContactId($user_id) {
        if ($user_id !== $GLOBALS['test_user_id']) { throw new RuntimeException('Wrong WordPress account'); }
        return $GLOBALS['test_contact_id'];
    }
}
class FacewallPosterAccessTestDB {
    public $lookups = 0;
    public function prepare($sql, $contact) {
        if ($contact !== $GLOBALS['test_contact_id'] ||
            strpos($sql, 'mem.membership_type_id BETWEEN 1 AND 7') === false ||
            strpos($sql, 'mem.status_id BETWEEN 1 AND 3') === false ||
            strpos($sql, 'mem.is_test = 0') === false ||
            strpos($sql, 'c.is_deleted = 0') === false ||
            strpos($sql, 'c.is_deceased = 0') === false) {
            throw new LogicException('Incorrect eligibility query');
        }
        return $sql;
    }
    public function get_var($sql) {
        ++$this->lookups;
        return $GLOBALS['test_eligible'] ? '1' : null;
    }
}
$GLOBALS['wpdb'] = new FacewallPosterAccessTestDB();
function nocache_headers() {}
function current_user_can($cap) { return $GLOBALS['test_admin'] && $cap === 'manage_options'; }
function wp_die($message) { throw new RuntimeException($message); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
function esc_url($text) { return esc_html($text); }
function admin_url($path) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function wp_nonce_url($url, $action) {
    if ($action !== 'facewall_download_poster') { throw new RuntimeException('Unexpected nonce action'); }
    return $url . '&_wpnonce=test-nonce';
}
function check_admin_referer($action) {
    if ($action !== 'facewall_download_poster' || !$GLOBALS['test_nonce_valid']) {
        wp_die('Invalid nonce');
    }
}
function wp_unslash($value) { return stripslashes($value); }

function assert_admin_menu($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
}

require dirname(__DIR__) . '/bec-facewall.php';

assert_admin_menu(isset($GLOBALS['test_actions']['admin_menu']), 'Admin menu callbacks were not registered');
usort($GLOBALS['test_actions']['admin_menu'], static function ($a, $b) {
    return $a['priority'] <=> $b['priority'];
});
foreach ($GLOBALS['test_actions']['admin_menu'] as $item) {
    call_user_func($item['callback']);
}

$parent = $GLOBALS['test_parent_pages']['facewall_plugin'] ?? null;
assert_admin_menu(is_array($parent), 'The FaceWall top-level navigation was removed');
assert_admin_menu($parent['menu_title'] === 'BEC FaceWall', 'Renamed admin menu label is missing');
assert_admin_menu($parent['icon'] === 'https://example.test/wp-content/plugins/' . basename(dirname(__DIR__)) . '/img/facewall.png', 'Admin icon must resolve relative to the plugin directory');
assert_admin_menu($parent['capability'] === 'manage_options', 'FaceWall must remain administrator-only');
assert_admin_menu($parent['callback'] === 'facewall_maintenance_diagnostics_page',
    'Clicking the FaceWall heading must open Diagnostics, not the current member grid');
assert_admin_menu(function_exists($parent['callback']), 'The parent dashboard callback is unavailable');

$submenus = array_values($GLOBALS['test_submenus']['facewall_plugin'] ?? []);
$slugs = array_column($submenus, 'slug');
$titles = array_column($submenus, 'title');
assert_admin_menu($slugs === ['facewall_diagnostics', 'facewall_photo_repair', 'facewall_shortcodes', 'facewall_posters'],
    'Expected Diagnostics, Photo Repair, Shortcodes and Posters: ' . implode(', ', $slugs));
assert_admin_menu($titles === ['Diagnostics', 'Photo Repair', 'Shortcodes', 'Posters'],
    'The visible submenu labels are incorrect: ' . implode(', ', $titles));

foreach ($submenus as $item) {
    assert_admin_menu(($item['capability'] ?? '') === 'manage_options',
        'FaceWall child navigation must be restricted to administrators');
    assert_admin_menu(function_exists($item['callback']), 'Submenu callback is missing: ' . $item['slug']);
}

assert_admin_menu(!in_array('facewall_plugin', $slugs, true),
    'WordPress automatically generated a redundant FaceWall submenu');
foreach (['poster', 'poster_RA1', 'poster_SRA1'] as $removed) {
    assert_admin_menu(!in_array($removed, $slugs, true), 'Obsolete poster menu is still visible: ' . $removed);
}
// Native poster navigation must retain the protected download handler.
assert_admin_menu(isset($GLOBALS['test_actions']['admin_post_facewall_download_poster']),
    'Poster download endpoint was unexpectedly removed');
assert_admin_menu(function_exists('facewall_handle_poster_download'),
    'Existing protected poster download handler disappeared');

assert_admin_menu(!isset($GLOBALS['test_actions']['admin_post_nopriv_facewall_download_poster']),
    'Public poster endpoint must not be registered');
ob_start();
facewall_admin_posters_page();
$html = ob_get_clean();
foreach (['A0', 'RA0', 'SRA0', 'A1', 'RA1', 'SRA1'] as $size) {
    assert_admin_menu(strpos($html, 'size=' . $size . '&amp;_wpnonce=test-nonce') !== false &&
        strpos($html, 'Download ' . $size . ' PDF') !== false,
        'Missing nonce-protected download for ' . $size);
}
assert_admin_menu(substr_count($html, 'action=facewall_download_poster') === 6,
    'Expected exactly six protected poster links');

function assert_poster_rejected($callback, $expected) {
    try {
        $callback();
    } catch (RuntimeException $error) {
        assert_admin_menu($error->getMessage() === $expected, 'Unexpected error: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected poster request rejection: ' . $expected);
}
$_GET = ['size' => 'A0'];
$GLOBALS['test_admin'] = false;
assert_poster_rejected('facewall_admin_posters_page', 'You do not have permission to download this poster.');
assert_poster_rejected('facewall_handle_poster_download', 'You do not have permission to download this poster.');
$GLOBALS['test_admin'] = true;
$GLOBALS['test_nonce_valid'] = false;
assert_poster_rejected('facewall_handle_poster_download', 'Invalid nonce');
$GLOBALS['test_nonce_valid'] = true;
foreach (['A2', 'A0!', ['A0'], ''] as $invalid) {
    $_GET = ['size' => $invalid];
    assert_poster_rejected('facewall_handle_poster_download', 'Invalid FaceWall poster size.');
}
$_GET = [];
assert_poster_rejected('facewall_handle_poster_download', 'Invalid FaceWall poster size.');

// Frontend shortcode registration and protected rendering.
shortcode_init();
assert_admin_menu(($GLOBALS['test_registered_shortcodes']['facewall_posters'] ?? '') === 'facewall_posters_shortcode',
    'Frontend poster shortcode was not registered');
assert_admin_menu(isset($GLOBALS['test_actions']['template_redirect']), 'Cache guard was not registered');

function assert_frontend_links($expected) {
    ob_start();
    $html = facewall_posters_shortcode();
    $echoed = ob_get_clean();
    assert_admin_menu($echoed === '', 'Shortcode must return markup, not echo or generate PDFs');
    assert_admin_menu(substr_count($html, 'action=facewall_download_poster') === $expected,
        'Incorrect number of frontend download links');
    assert_admin_menu(substr_count($html, 'class="facewall-poster-preview"') === $expected,
        'Expected one decorative preview per authorized download');
    if ($expected === 6) {
        assert_admin_menu(substr_count($html, 'class="facewall-preview-crop ') === 16,
            'Only the four RA/SRA previews should include four crop marks each');
        assert_admin_menu(substr_count($html, 'class="facewall-poster-section-title"') === 2,
            'A0 and A1 section headings missing');
        assert_admin_menu(substr_count($html, 'aria-hidden="true"') === 12,
            'Decorative preview and download icons should be hidden from assistive technology');
        foreach (['A0','RA0','SRA0','A1','RA1','SRA1'] as $size) {
            assert_admin_menu(strpos($html, 'aria-label="Download ' . $size . ' PDF"') !== false,
                'Each download link needs a format-specific accessible label');
            assert_admin_menu(strpos($html, 'size=' . $size . '&amp;_wpnonce=test-nonce') !== false,
                'Missing protected frontend download: ' . $size);
        }
    }
}
assert_frontend_links(6); // administrator
assert_admin_menu(defined('DONOTCACHEPAGE') && DONOTCACHEPAGE, 'Shortcode did not disable shared caching');
$GLOBALS['test_admin'] = false;
$_GET = ['size' => 'A0'];
assert_frontend_links(0); // anonymous
assert_poster_rejected('facewall_handle_poster_download', 'You do not have permission to download this poster.');
assert_admin_menu($GLOBALS['wpdb']->lookups === 0, 'Anonymous request queried membership data');
$GLOBALS['test_user_id'] = 42;
assert_frontend_links(0); // logged in but unmapped
assert_poster_rejected('facewall_handle_poster_download', 'You do not have permission to download this poster.');
$GLOBALS['test_contact_id'] = 123;
assert_frontend_links(0); // linked non-member or expired member
assert_poster_rejected('facewall_handle_poster_download', 'You do not have permission to download this poster.');
$GLOBALS['test_eligible'] = true;
assert_frontend_links(6);
assert_poster_rejected('facewall_admin_posters_page', 'You do not have permission to download this poster.');
assert_poster_rejected(function () { create_poster('', 'A0'); }, 'You do not have permission to create FaceWall posters.');
$GLOBALS['test_nonce_valid'] = false;
assert_poster_rejected('facewall_handle_poster_download', 'Invalid nonce');
$GLOBALS['test_nonce_valid'] = true;
$_GET = ['size' => 'A2'];
assert_poster_rejected('facewall_handle_poster_download', 'Invalid FaceWall poster size.');
$_GET = ['size' => 'A0'];
// With no TCPDF present the allowed request reaches the renderer and stops there.
assert_poster_rejected('facewall_handle_poster_download', 'PDF generation is unavailable (TCPDF not loaded).');
$GLOBALS['test_civi_failure'] = true;
assert_frontend_links(0);
assert_poster_rejected('facewall_handle_poster_download', 'You do not have permission to download this poster.');

echo "FaceWall administrator menu and frontend poster access regression checks passed.\n";
