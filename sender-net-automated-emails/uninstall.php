<?php

if (!defined('WP_UNINSTALL_PLUGIN')) exit;
if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('Sender_API')) {
    require_once 'includes/Sender_API.php';
}

require_once __DIR__ . '/includes/Sender_Registration_Consent_Sync.php';
$availableSettings = [
    'sender_plugin_version',
    'sender_schema_site_id',
    'sender_schema_retry_after',
    'sender_schema_manual_retry',
    'sender_api_key',
    'sender_resource_key',
    'sender_allow_tracking',
    'sender_disable_campaign_attribution',
    'sender_disable_form_view_tracking',
    'sender_customers_list',
    'sender_registration_list',
    'sender_account_message',
    'sender_store_register',
    'sender_account_disconnected',
    'sender_account_title',
    'sender_account_plan_type',
    'sender_groups_data',
    'sender_forms_data',
    'sender_wocommerce_sync',
    'sender_synced_data_date',
    'sender_sync_finished',
    'sender_sync_state',
    'sender_sync_worker_debug',
    'sender_sync_schedule_debug',
    'sender_sync_cron_request',
    'sender_sync_cron_boot',
    'sender_subscribe_to_newsletter_string',
    'sender_subscribe_label',
    'sender_forms_data_last_update',
    'sender_cart_recovery_sync',
];

global $wpdb;

require_once __DIR__ . '/includes/Sender_Repository.php';
if (!(new Sender_Repository())->rememberNextCartId()) {
    wp_die(__('Could not preserve Sender cart IDs. Please retry deleting the plugin.', 'sender-net-automated-emails'));
}
wp_clear_scheduled_hook('sender_sync_cart_recovery_urls');
wp_clear_scheduled_hook('sender_export_shop_data_cron');
foreach (_get_cron_array() ?: [] as $timestamp => $hooks) {
    foreach (['sender_export_shop_data_batch', 'sender_export_shop_data_batch_cron', 'sender_recover_shop_export'] as $hook) {
        foreach ($hooks[$hook] ?? [] as $event) wp_unschedule_event($timestamp, $hook, $event['args']);
    }
}
if (function_exists('as_unschedule_all_actions') && did_action('action_scheduler_init')) {
    as_unschedule_all_actions('', [], 'sender-shop-export');
}

$senderApi = new Sender_API();
$senderApi->senderDeleteStore();

$tables = [
    "sender_automated_emails_carts",
    "sender_automated_emails_users"
];

foreach ($tables as $table) {
    $name = $wpdb->prefix . $table;
    $wpdb->query("DROP TABLE IF EXISTS {$name}");
}

foreach ($availableSettings as $setting) {
    delete_option($setting);
}

// Each site owns its registration consent mapping, pending decisions, and queues.
$clearRegistrationConsent = static function () {
    global $wpdb;
    $sessions = $wpdb->prefix . 'woocommerce_sessions';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($sessions))) !== null) {
        $wpdb->query("DELETE FROM {$sessions} WHERE session_key LIKE 'snd-reg-%' OR session_key LIKE 'snd-cart-%'");
    }
    delete_option('sender_pmpro_registration_consent');
    delete_metadata('user', 0, Sender_Registration_Consent_Sync::pendingMetaKey(), '', true);

    $hook = Sender_Registration_Consent_Sync::ACTION;
    if (function_exists('wp_unschedule_hook')) {
        wp_unschedule_hook($hook);
    } else {
        // WordPress 4.7 and 4.8 require the individual event arguments.
        foreach (_get_cron_array() ?: [] as $timestamp => $hooks) {
            foreach ($hooks[$hook] ?? [] as $event) {
                wp_unschedule_event($timestamp, $hook, $event['args']);
            }
        }
    }

    if (function_exists('as_unschedule_all_actions') && Sender_Registration_Consent_Sync::isActionSchedulerReady()) {
        $store = ActionScheduler::store();
        // Action Scheduler can be loaded on the network while this site has no queue tables.
        if (($store instanceof ActionScheduler_DBStore || $store instanceof ActionScheduler_HybridStore)
            && !(new ActionScheduler_StoreSchema())->tables_exist()) {
            return;
        }
        as_unschedule_all_actions('', [], Sender_Registration_Consent_Sync::GROUP);
    }
};
$clearRegistrationConsent();
if (is_multisite()) {
    $batchSize = 100;
    $offset = 0;
    do {
        $siteIds = get_sites([
            'network_id' => get_current_network_id(),
            'site__not_in' => [get_current_blog_id()],
            'fields' => 'ids',
            'orderby' => 'id',
            'order' => 'ASC',
            'number' => $batchSize,
            'offset' => $offset,
        ]);
        foreach ($siteIds as $siteId) {
            if (!function_exists('wp_is_site_initialized') || wp_is_site_initialized($siteId)) {
                switch_to_blog($siteId);
                try {
                    $clearRegistrationConsent();
                } finally {
                    restore_current_blog();
                }
            }
        }
        $offset += $batchSize;
    } while (count($siteIds) === $batchSize);
}

?>
