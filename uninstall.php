<?php
/**
 * Uninstall cleanup. The readme promises that removing the plugin removes
 * everything it stored, and this is that promise kept: the settings, the
 * stray-tag flag, the capture log, the burst-cap and cached form list
 * transients, and the daily schedule. The CRM choices saved on products are removed too. There is nothing else; the plugin creates no tables.
 *
 * Both prefixes are cleaned on purpose: versions before 1.5.0 stored under
 * a three character prefix, and a site that uninstalls without ever
 * running the 1.5.0 migration deserves the same clean house.
 *
 * Runs only on DELETE, never on deactivate, which is exactly the split the
 * settings deserve: a site owner switching themes for a week keeps their
 * account link; one removing the plugin gets a clean house.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

foreach (['myvita', 'mva'] as $myvita_old_prefix) {
    delete_option($myvita_old_prefix . '_tracking');
    delete_option($myvita_old_prefix . '_stray_tag');
    delete_option($myvita_old_prefix . '_tracking_log');
    $myvita_next = wp_next_scheduled($myvita_old_prefix . '_daily_check');
    if ($myvita_next) {
        wp_unschedule_event($myvita_next, $myvita_old_prefix . '_daily_check');
    }
}
delete_transient('myvita_optin_burst');
delete_transient('myvita_forms');
delete_transient('myvita_field_keys');
delete_option('myvita_resend_seen');
wp_unschedule_hook('myvita_resend_check');
delete_option('myvita_trips_hash');
wp_unschedule_hook('myvita_trips_push');
wp_unschedule_hook('myvita_trips_hourly');

// The CRM product and tags chosen on products and variations.
foreach (['_myvita_crm_type', '_myvita_crm_product', '_myvita_crm_plan', '_myvita_crm_tags'] as $myvita_meta_key) {
    delete_post_meta_by_key($myvita_meta_key);
}
