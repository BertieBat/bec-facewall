<?php
/**
 * Poster authorization. WordPress login alone is not club membership.
 */
defined('ABSPATH') || exit;

function facewall_can_download_poster() {
    if (function_exists('current_user_can') && current_user_can('manage_options')) {
        return true;
    }
    if (!function_exists('get_current_user_id') || !function_exists('civicrm_initialize')) {
        return false;
    }
    $user_id = (int) get_current_user_id();
    if ($user_id <= 0) {
        return false;
    }
    try {
        civicrm_initialize();
        // Resolve the current WordPress account in CiviCRM's current domain,
        // not an email address, request parameter or stale session contact.
        $contact_id = (int) CRM_Core_BAO_UFMatch::getContactId($user_id);
        if ($contact_id <= 0) {
            return false;
        }
        global $wpdb;
        // Same current BEC membership boundary as the public current grid
        // (types 1–7, statuses 1–3). Exclude tests, deleted and deceased contacts.
        $eligible = $wpdb->get_var($wpdb->prepare(
            'SELECT 1 FROM civicrm_membership AS mem
             INNER JOIN civicrm_contact AS c ON c.id = mem.contact_id
             WHERE c.id = %d AND c.is_deleted = 0 AND c.is_deceased = 0
               AND mem.membership_type_id BETWEEN 1 AND 7
               AND mem.status_id BETWEEN 1 AND 3 AND mem.is_test = 0
             LIMIT 1',
            $contact_id
        ));
        return (string) $eligible === '1';
    } catch (Throwable $error) {
        // Unavailable or misconfigured CiviCRM must never grant access.
        return false;
    }
}
