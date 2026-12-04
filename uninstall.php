<?php
/**
 * Plugin uninstall cleanup.
 *
 * Data is removed only when the administrator explicitly enabled the
 * uninstall cleanup setting before deleting the plugin.
 *
 * @package Application_Review_Manager
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// Authentication credentials are ephemeral, not retained application content.
wp_clear_scheduled_hook('tcarm_cleanup_applicant_access');
wp_unschedule_hook('tcarm_send_applicant_verification');
$tcarm_auth_names = $wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like('tcarm_auth_') . '%'));
if ($wpdb->last_error !== '' || !is_array($tcarm_auth_names)) {
    add_option('tcarm_attachment_uninstall_incomplete', '1', '', false);
    return;
}
foreach ($tcarm_auth_names as $tcarm_auth_name) {
    if (!is_string($tcarm_auth_name) || strpos($tcarm_auth_name, 'tcarm_auth_') !== 0) {
        add_option('tcarm_attachment_uninstall_incomplete', '1', '', false);
        return;
    }
}
foreach ($tcarm_auth_names as $tcarm_auth_name) {
    delete_option($tcarm_auth_name);
}

$tcarm_settings = get_option('tcarm_settings', array());
if (!is_array($tcarm_settings) || empty($tcarm_settings['delete_data_on_uninstall']) || (string) $tcarm_settings['delete_data_on_uninstall'] !== '1') {
    return;
}

// Load the same ownership/cleanup implementation; do not duplicate path-deletion rules.
require_once __DIR__ . '/shinseiflow-application-review.php';
if (!TCARM_Plugin::instance()->cleanup_attachments_for_uninstall()) {
    // Retain unfinished cleanup evidence and the key. WordPress may still remove plugin files.
    add_option('tcarm_attachment_uninstall_incomplete', '1', '', false);
    return;
}

$tcarm_preserved_settings = array();
// Retained applications need their server-owned attachment provenance records.
$tcarm_upload_names = $wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $wpdb->esc_like('tcarm_upload_record_') . '%', $wpdb->esc_like('tcarm_upload_pending_') . '%'));
if ($wpdb->last_error !== '' || !is_array($tcarm_upload_names)) {
    add_option('tcarm_attachment_uninstall_incomplete', '1', '', false);
    return;
}
$tcarm_attachment_names = $wpdb->get_col($wpdb->prepare('SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like('tcarm_attachment_') . '%'));
if ($wpdb->last_error !== '' || !is_array($tcarm_attachment_names)) {
    add_option('tcarm_attachment_uninstall_incomplete', '1', '', false);
    return;
}
// Confirm both inventories before removing any ownership or recovery records.
foreach ($tcarm_upload_names as $tcarm_upload_name) {
    if (!is_string($tcarm_upload_name) || (strpos($tcarm_upload_name, 'tcarm_upload_record_') !== 0 && strpos($tcarm_upload_name, 'tcarm_upload_pending_') !== 0)) { return; }
}
foreach ($tcarm_attachment_names as $tcarm_attachment_name) {
    if (!is_string($tcarm_attachment_name) || strpos($tcarm_attachment_name, 'tcarm_attachment_') !== 0) { return; }
}
foreach ($tcarm_upload_names as $tcarm_upload_name) { delete_option($tcarm_upload_name); }
foreach ($tcarm_attachment_names as $tcarm_attachment_name) { delete_option($tcarm_attachment_name); }
foreach ($tcarm_settings as $tcarm_setting_key => $tcarm_setting_value) {
    if (strpos($tcarm_setting_key, 'email_subject_') === 0 || strpos($tcarm_setting_key, 'email_body_') === 0) {
        $tcarm_preserved_settings[$tcarm_setting_key] = $tcarm_setting_value;
    }
}

if (!empty($tcarm_preserved_settings)) {
    update_option('tcarm_settings', $tcarm_preserved_settings, false);
} else {
    delete_option('tcarm_settings');
}

foreach (array(
    'tcarm_form_fields',
    'tcarm_form_sections',
    'tcarm_translation_strings',
    'tcarm_category_color_rules',
    'tcarm_db_version',
) as $tcarm_option_name) {
    delete_option($tcarm_option_name);
}

foreach (array(
    'tcarm_lookup_token_',
    'tcarm_last_errors_',
    'tcarm_edit_errors_',
    'tcarm_admin_edit_errors_',
    'tcarm_turnstile_verified_',
    'tcarm_rl_',
) as $tcarm_transient_prefix) {
    $tcarm_transient_like = $wpdb->esc_like('_transient_' . $tcarm_transient_prefix) . '%';
    $tcarm_timeout_like   = $wpdb->esc_like('_transient_timeout_' . $tcarm_transient_prefix) . '%';

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Optional uninstall cleanup removes plugin-owned transient records only when data deletion is enabled.
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $tcarm_transient_like,
            $tcarm_timeout_like
        )
    );
}

foreach (array(
    $wpdb->prefix . 'tcarm_applications',
    $wpdb->prefix . 'tcarm_blocked_submissions',
) as $tcarm_table_name) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Optional uninstall cleanup removes plugin-owned custom tables only when data deletion is enabled.
    $wpdb->query('DROP TABLE IF EXISTS `' . esc_sql($tcarm_table_name) . '`');
}
