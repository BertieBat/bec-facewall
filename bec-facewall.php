<?php
/*
   Plugin Name: BEC FaceWall
   Plugin URI: https://github.com/BertieBat/bec-facewall 
   description: Displays a custom grid facewall of active members from a CiviCRM database on Wordpress
   Version: 1.1.21
   Author: Henry Bennett
   Author URI: https://github.com/speleo
   
*/

defined( 'ABSPATH' ) || exit;

/**
 * Keep FaceWall's top-level admin item, but open Diagnostics rather than
 * generating an expensive member grid in wp-admin.
 *
 * Diagnostics, Photo Repair and Shortcodes register their own submenus.
 * Posters has one administrator-only submenu for all supported formats.
 */
function facewall_menu() {
    add_menu_page(
        'BEC FaceWall', 'BEC FaceWall', 'manage_options', 'facewall_plugin',
        'facewall_maintenance_diagnostics_page', plugins_url('img/facewall.png', __FILE__)
    );
}
add_action('admin_menu', 'facewall_menu');

function facewall_register_posters_menu() {
    add_submenu_page('facewall_plugin', 'FaceWall Posters', 'Posters',
        'manage_options', 'facewall_posters', 'facewall_admin_posters_page');
}
add_action('admin_menu', 'facewall_register_posters_menu', 20);

/**
 * WordPress inserts the parent page as an extra "FaceWall" submenu when the
 * first child is registered. Remove only that duplicate after all modules
 * have registered; retain Diagnostics, Photo Repair, Shortcodes and Posters.
 * The parent slug is kept for existing bookmarks and plugin compatibility.
 */
function facewall_remove_redundant_admin_submenu() {
    remove_submenu_page('facewall_plugin', 'facewall_plugin');
}
add_action('admin_menu', 'facewall_remove_redundant_admin_submenu', 999);

require_once __DIR__ . '/includes/maintenance.php';
require_once __DIR__ . '/includes/diagnostics.php';
require_once __DIR__ . '/includes/photo-repair.php';
require_once __DIR__ . '/includes/shortcodes.php';

/** WordPress runs the transactional pipeline from the registered cron event. */
function modify_database_table_cron_job() {
    return facewall_maintenance_run();
}
add_action( 'facewall_cron', 'modify_database_table_cron_job' );

function shortcode_init(){
	add_shortcode('facewall','facewall_render_shortcode');
	add_shortcode('facewall_posters', 'facewall_posters_shortcode');
}
add_action('init', 'shortcode_init');


/**
 * WordPress shortcode entry point. Routing and public documentation use
 * the same restricted registry (includes/shortcodes.php).
 */
function facewall_action($atts = [], $content = null, $tag = '') {
    return facewall_dispatch_shortcode($atts, $tag);
}

require_once __DIR__ . '/current_list.php';
//include "officer_list.php";
require_once __DIR__ . '/officer_grid_year.php';
require_once __DIR__ . '/membership_list.php';
require_once __DIR__ . '/poster.php';
require_once __DIR__ . '/membership_fees.php';


//-----------------------------------------------------------------------------
// to get the output to the front end we use "return" to substitute the shortcode

//-----------------------------------------------------------------------------
// to get the output from the admin backend we need to echo

function admin_current_list(){
	$scope = 'current';
	$fw_title = 'Current members of the BEC';
	$fw_mem_status = '< 4';
	$fw_mem_type = '<9';
	echo display_facewall_normal($fw_title, $fw_mem_status, $fw_mem_type);
}

/**
 * Display a protected download link. Stream the PDF from admin-post.php before
 * any wp-admin HTML headers are sent, with a nonce to prevent CSRF.
 */
function facewall_poster_download_url($sheet_size) {
    return wp_nonce_url(
        add_query_arg([
            'action' => 'facewall_download_poster',
            'size' => $sheet_size,
        ], admin_url('admin-post.php')),
        'facewall_download_poster'
    );
}

/**
 * The shortcode contains user-specific nonce URLs. Avoid shared caching.
 * The template hook runs before headers on ordinary shortcode pages; the
 * shortcode also marks its response for page builders and other placements.
 */
function facewall_posters_no_cache() {
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    if (!headers_sent()) {
        nocache_headers();
    }
}

function facewall_posters_page_no_cache() {
    if (!is_singular()) {
        return;
    }
    $post = get_queried_object();
    if ($post instanceof WP_Post && has_shortcode($post->post_content, 'facewall_posters')) {
        facewall_posters_no_cache();
    }
}
add_action('template_redirect', 'facewall_posters_page_no_cache');

/**
 * Decorative, schematic poster thumbnail: no member photographs, requests,
 * images from the database or additional PDF generation.
 */
function facewall_poster_preview($has_crop_marks) {
    $html = '<div class="facewall-poster-preview" aria-hidden="true">'
        . '<span class="facewall-preview-title"></span>'
        . '<div class="facewall-preview-grid">' . str_repeat('<span></span>', 112) . '</div>';
    if ($has_crop_marks) {
        foreach (['tl', 'tr', 'bl', 'br'] as $corner) {
            $html .= '<span class="facewall-preview-crop facewall-preview-crop-' . $corner . '"></span>';
        }
    }
    return $html . '</div>';
}

function facewall_posters_shortcode() {
    facewall_posters_no_cache();
    if (!facewall_can_download_poster()) {
        return '<p>Poster downloads are available to current BEC members and administrators. '
            . 'Please sign in with your linked BEC account.</p>';
    }

    $html = '<div class="facewall-display facewall-posters">'
        . '<p class="facewall-poster-intro">Download a landscape membership poster. RA and SRA formats include crop marks for trimming.</p>'
        . '<div class="facewall-poster-panel">';
    $formats = facewall_poster_formats();
    foreach (['A0', 'A1'] as $family) {
        $html .= '<h2 class="facewall-poster-section-title">' . esc_html($family) . ' posters</h2><div class="facewall-poster-grid">';
        foreach ($formats as $size => $format) {
            if ($format['trim'] !== $family) {
                continue;
            }
            $html .= '<div class="facewall-poster-card">' . facewall_poster_preview($size !== $family)
                . '<h3 class="facewall-poster-format">' . esc_html($size) . '</h3>'
                . '<p class="facewall-poster-dimensions">'
                . esc_html($format['height'] . ' × ' . $format['width'] . ' mm') . '</p>'
                . '<p class="facewall-poster-trim">'
                . esc_html($size === $family ? 'Standard paper' : 'With crop marks')
                . '</p><a class="facewall-poster-download" href="' . esc_url(facewall_poster_download_url($size))
                . '" aria-label="Download ' . esc_html($size) . ' PDF">'
                . '<span class="facewall-poster-download-icon" aria-hidden="true"></span>Download PDF</a></div>';
        }
        $html .= '</div>';
    }
    return $html . '</div></div>';
}

function facewall_admin_posters_page() {
    if (!current_user_can('manage_options')) {
        wp_die('You do not have permission to download this poster.');
    }
    echo '<div class="wrap"><h1>FaceWall Posters</h1>'
        . '<p>Download a landscape PDF of consenting FaceWall members. '
        . 'RA and SRA sheets include crop marks for trimming to A0 or A1.</p>'
        . '<table class="widefat striped" style="max-width:720px"><thead><tr>'
        . '<th scope="col">Format</th><th scope="col">Sheet size (mm)</th>'
        . '<th scope="col">Trim size</th><th scope="col">Download</th></tr></thead><tbody>';
    foreach (facewall_poster_formats() as $size => $format) {
        echo '<tr><th scope="row">' . esc_html($size) . '</th><td>'
            . esc_html($format['height'] . ' × ' . $format['width']) . '</td><td>'
            . esc_html($size === $format['trim'] ? 'None' : $format['trim'])
            . '</td><td><a class="button" href="' . esc_url(facewall_poster_download_url($size))
            . '">Download ' . esc_html($size) . ' PDF</a></td></tr>';
    }
    echo '</tbody></table></div>';
}

function facewall_admin_poster_page($sheet_size) {
    if (!current_user_can('manage_options')) {
        wp_die('You do not have permission to download this poster.');
    }
    if (!facewall_poster_format_is_supported($sheet_size)) {
        wp_die('Invalid FaceWall poster size.');
    }
    $download_url = facewall_poster_download_url($sheet_size);
    echo '<div class="wrap"><h1>FaceWall ' . esc_html($sheet_size)
        . ' poster</h1><p>Downloads include only consenting FaceWall members.</p>'
        . '<p><a class="button button-primary" href="' . esc_url($download_url)
        . '">Download PDF poster</a></p></div>';
}

function admin_poster() {
    facewall_admin_poster_page('A1');
}
function admin_poster_RA1() {
    facewall_admin_poster_page('RA1');
}
function admin_poster_SRA1() {
    facewall_admin_poster_page('SRA1');
}

function facewall_handle_poster_download() {
    if (!facewall_can_download_poster()) {
        wp_die('You do not have permission to download this poster.');
    }
    check_admin_referer('facewall_download_poster');
    $size = isset($_GET['size']) && is_string($_GET['size'])
        ? strtoupper(wp_unslash($_GET['size'])) : '';
    if (!facewall_poster_format_is_supported($size)) {
        wp_die('Invalid FaceWall poster size.');
    }
    facewall_generate_poster_pdf('', $size);
    exit;
}
add_action('admin_post_facewall_download_poster', 'facewall_handle_poster_download');

