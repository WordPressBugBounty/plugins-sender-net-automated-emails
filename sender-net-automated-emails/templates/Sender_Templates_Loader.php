<?php

if (!defined('ABSPATH')) {
    exit;
}

class Sender_Templates_Loader
{
    public $sender;

    public function __construct($sender)
    {
        $this->sender = $sender;

        add_action('wp_ajax_checkSyncStatus', [$this, 'checkSyncStatus']);
        add_action('wp_ajax_sender_cancel_shop_sync', [$this, 'cancelShopSync']);
        add_action('wp_ajax_sender_resume_cart_update', [$this, 'resumeCartUpdate']);
        add_action('admin_post_sender_sync_log', [$this, 'downloadSyncLog']);
        add_action('admin_menu', [&$this, 'senderInitSidebar'], 2, 2);
        add_action('admin_post_sender_debug_download', [$this, 'downloadDebugFile']);
        add_action('admin_post_sender_support_download', [$this, 'downloadSupportBundle']);
    }

    function senderInitSidebar()
    {
        add_action('admin_post_submit-sender-settings', 'senderSubmitForm');
        add_menu_page('Sender Automated Emails Marketing', 'Sender.net', 'manage_options', 'sender-settings', [&$this, 'senderAddSidebar'], plugin_dir_url($this->sender->senderBaseFile) . 'assets/images/settings.png');
    }

    function senderHandleFormPost()
    {
        check_admin_referer( 'sender_admin_referer' );

        $changes = [];
        foreach ($_POST as $name => $value) {

            if (strpos($name, 'hidden_checkbox') !== false && !isset($_POST[str_replace('_hidden_checkbox', '', $name)])) {
                $changes[str_replace('_hidden_checkbox', '', $name)] = false;
            } else {
                $changes[$name] = $value;
            }
        }

        // Build the map from the role and group controls only.
        unset($changes['sender_role_group_map']);
        $map = [];

        if (!empty($_POST['sender_role_group_map_roles']) && !empty($_POST['sender_role_group_map_groups'])) {
            $roles = (array) $_POST['sender_role_group_map_roles'];
            $groups = (array) $_POST['sender_role_group_map_groups'];

            foreach ($roles as $i => $roleSlug) {
                $roleSlug = sanitize_text_field($roleSlug);
                $groupId  = sanitize_text_field($groups[$i] ?? '');
                if (!empty($roleSlug) && $groupId !== '0' && $groupId !== '') {
                    $map[$roleSlug] = $groupId;
                }
            }
        }

        // The WooCommerce form always posts the toggle’s hidden 0, even with tracking off.
        // The Privacy panel omits the mapping controls and preserves the saved map.
        if (isset($_POST['sender_enable_role_group_mapping']) || isset($_POST['sender_role_group_map_roles'])) {
            $changes['sender_role_group_map'] = $map;
        }

        $this->sender->updateSettings($changes);
    }

    function senderAddSidebar()
    {
        if ($_POST) {
            $this->senderHandleFormPost();
        }

        $this->sender->checkApiKey();

        $apiKey = get_option('sender_api_key');
        $wooEnabled = $this->sender->senderIsWooEnabled();

        if ($apiKey && !get_option('sender_account_disconnected')) {
            $groups = $this->sender->senderApi->senderGetGroups();
            if ($groups) {
                $groupsDataSenderOption = $this->extractGroupsData($groups);
                if (!empty($groupsDataSenderOption)) {
                    update_option('sender_groups_data', $groupsDataSenderOption);
                }
            }

            if (!get_option('sender_store_register')) {
                $this->sender->senderHandleAddStore();
            }
        }

        $this->checkDb();

        require_once('settings.php');
    }

    private function extractGroupsData($groups)
    {
        $groupsDataSenderOption = [];

        foreach ($groups as $group) {
            $groupsDataSenderOption[$group->id] = $group->title;
        }

        return $groupsDataSenderOption;
    }

    private function checkDb()
    {
        if (get_transient('sender_db_verified')) {
            return;
        }

        global $wpdb;

        $table = $wpdb->prefix . 'sender_automated_emails_users';
        $column = 'sender_subscriber_id';

        if (!Sender_Helper::columnExists($table, $column)) {
            require_once(__DIR__ . '/../includes/Sender_Repository.php');
            $success = (new Sender_Repository())->addSenderSubscriberId();

            if ($success) {
                set_transient('sender_db_verified', true, DAY_IN_SECONDS);
                wp_safe_redirect(admin_url('admin.php?page=sender-settings'));
                return;
            }
            return;
        }

        set_transient('sender_db_verified', true, DAY_IN_SECONDS);
    }

    public function checkSyncStatus() {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(null, 403);
            return;
        }
        $state = Sender_Helper::getSyncState();
        $response = [
            'tracking_enabled' => (bool) get_option('sender_allow_tracking'),
            'is_running' => in_array($state['status'], ['queued', 'running', 'cancelling'], true),
            'job_id' => $state['job_id'] ?? '',
            'is_finished' => $state['status'] === 'completed',
            'status' => $state['status'],
            'cart_update' => class_exists('Sender_Cart_Recovery_Sync') ? Sender_Cart_Recovery_Sync::getStatus() : null,
            'stage' => $state['stage'] ?? '',
            'updated_at' => $state['updated_at'] ?? null,
            'synced_at' => $state['status'] === 'completed'
                ? ($state['synced_at'] ?? get_option('sender_synced_data_date', ''))
                : get_option('sender_synced_data_date', ''),
        ];
        if ($state['status'] === 'queued') {
            $response['sync_debug'] = Sender_Helper::getSyncDiagnostics($state);
        }
        wp_send_json_success($response);
    }

    public function cancelShopSync()
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(null, 403);
            return;
        }
        check_ajax_referer('sender_cancel_shop_sync', 'nonce');
        $jobId = isset($_POST['job_id']) && is_string($_POST['job_id']) ? sanitize_text_field(wp_unslash($_POST['job_id'])) : '';
        if (!Sender_Helper::cancelSyncJob($jobId)) {
            wp_send_json_error(null, 409);
            return;
        }
        $this->checkSyncStatus();
    }

    public function resumeCartUpdate()
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(null, 403);
            return;
        }
        check_ajax_referer('sender_resume_cart_update', 'nonce');
        if (!class_exists('Sender_Cart_Recovery_Sync')
            || !(new Sender_Cart_Recovery_Sync($this->sender->senderApi))->resume()) {
            wp_send_json_error(null, 409);
            return;
        }
        wp_send_json_success(Sender_Cart_Recovery_Sync::getStatus());
    }

    public function downloadSyncLog()
    {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.', '', ['response' => 403]);
        }
        check_admin_referer('sender_sync_log');
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="export-log.txt"');
        echo $this->getSyncLog();
        exit;
    }

    private function getSyncLog()
    {
        $state = Sender_Helper::getSyncState();
        $log = 'Sync status: ' . $state['status'] . "\n";
        $log .= 'Downloaded at (UTC): ' . gmdate('Y-m-d H:i:s') . "\n";
        if ($state['status'] === 'queued' || ($state['status'] === 'cancelled' && empty($state['stage']))) {
            $log .= wp_json_encode(Sender_Helper::getSyncDiagnostics($state), JSON_PRETTY_PRINT) . "\n";
            $log .= "This job has not started. Any log below is from the previous export.\n";
        }
        $path = plugin_dir_path(__FILE__) . '../export-log.txt';
        return $log . (is_readable($path)
            ? "\nLatest export log:\n" . file_get_contents($path)
            : "No export log is available yet.\n");
    }

    public function downloadSupportBundle()
    {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.', '', ['response' => 403]);
        }
        check_admin_referer('sender_support_download');
        require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
        $path = wp_tempnam('sender-support.zip');
        $contents = false;
        if ($path) {
            try {
                $archive = new PclZip($path);
                $files = [
                    [PCLZIP_ATT_FILE_NAME => 'sender-debug-info.txt', PCLZIP_ATT_FILE_CONTENT => $this->getDebugInfo()],
                    [PCLZIP_ATT_FILE_NAME => 'export-log.txt', PCLZIP_ATT_FILE_CONTENT => $this->getSyncLog()],
                ];
                $created = $archive->create($files, PCLZIP_OPT_NO_COMPRESSION);
                unset($archive, $files);
                if ($created) {
                    $contents = @file_get_contents($path);
                }
            } catch (\Throwable $error) {
                $contents = false;
            } finally {
                wp_delete_file($path);
            }
        }
        if (!is_string($contents) || $contents === '') {
            wp_die(esc_html__('Unable to create the support file. Please try again.', 'sender-net-automated-emails'), '', ['response' => 500]);
        }
        // Buffered notices must not be prepended to an otherwise valid ZIP.
        while (ob_get_level() > 0 && @ob_end_clean()) {
        }
        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="sender-support.zip"');
        echo $contents;
        exit;
    }

    public function downloadDebugFile()
    {
        if (!current_user_can('manage_options')) {
            wp_die('Access denied.', '', ['response' => 403]);
        }
        check_admin_referer('sender_debug_download');
        nocache_headers();
        header("Content-Type: text/plain");
        header("Content-Disposition: attachment; filename=sender-debug-info.txt");

        echo $this->getDebugInfo();
        exit;
    }

    private function getDebugInfo()
    {
        $info = [];

        $info['timestamp']          = current_time('mysql');
        $info['wp_version']         = get_bloginfo('version');
        $info['php_version']        = phpversion();
        $info['server']             = $_SERVER['SERVER_SOFTWARE'] ?? '';

        $info['plugin_version'] = SENDER_PLUGIN_VERSION;
        $retryAfter = (int) get_option('sender_schema_retry_after');
        if ($retryAfter > 0) {
            $info['database_setup'] = [
                'status' => 'pending',
                'retry_after_utc' => gmdate('Y-m-d H:i:s', $retryAfter),
            ];
            if (Sender_Automated_Emails::schemaRetriesPaused()) {
                $info['database_setup']['status'] = 'awaiting_admin_retry';
            }
        }

        $theme = wp_get_theme();
        $info['active_theme'] = [
            'name'    => $theme->get('Name'),
            'version' => $theme->get('Version'),
        ];

        $info['active_plugins'] = get_option('active_plugins');

        if (class_exists('WooCommerce')) {
            $info['woocommerce_version'] = WC()->version;
        }
        if (class_exists('Sender_Shop_Sync_Support')) {
            $snapshot = Sender_Shop_Sync_Support::status();
            if (!is_wp_error($snapshot)) $info['shop_sync'] = $snapshot->get_data();
        } elseif (class_exists('Sender_Helper')) {
            require_once __DIR__ . '/../includes/Sender_Shop_Sync_Support.php';
            $snapshot = Sender_Shop_Sync_Support::status();
            if (!is_wp_error($snapshot)) $info['shop_sync'] = $snapshot->get_data();
        }

        $info['settings'] = [];
        foreach ($this->sender->getAvailableSettings() as $key => $default) {
            if ($key === 'sender_api_key') {
                continue;
            }

            $val = get_option($key, $default);
            $info['settings'][$key] = maybe_unserialize($val);
        }

        if (class_exists('Sender_Cart_Recovery_Sync')) {
            $state = get_option(Sender_Cart_Recovery_Sync::STATE);
            $info['cart_recovery_update'] = Sender_Cart_Recovery_Sync::getStatus();
            $info['cart_recovery_update']['progress'] = is_array($state)
                ? array_intersect_key($state, array_flip(['store', 'source', 'after', 'last', 'done', 'sent', 'failed', 'last_error'])) : [];
            foreach (['created_at', 'last_attempt_at', 'completed_at'] as $key) {
                $info['cart_recovery_update'][$key . '_utc'] = !empty($state[$key])
                    ? gmdate('Y-m-d H:i:s', $state[$key]) : 'Not recorded';
            }
            $next = wp_next_scheduled(Sender_Cart_Recovery_Sync::ACTION);
            $info['cart_recovery_update']['next_run_utc'] = $next ? gmdate('Y-m-d H:i:s', $next) : 'Not scheduled';
            $info['cart_recovery_update']['completion_meaning'] = 'All eligible batches accepted by Sender; backend updates run asynchronously.';
        } else {
            $info['cart_recovery_update'] = ['status' => 'unavailable'];
        }

        return print_r($info, true);
    }

    public static function databaseSetupWarning(): string
    {
        $manual = Sender_Automated_Emails::schemaRetriesPaused()
            ? __('Automatic database setup retries have paused. After fixing the database issue, reopen Sender settings after five minutes to retry.', 'sender-net-automated-emails') : '';
        if ((new Sender_Repository())->needsCartOwnerRestore()) {
            return trim(__('Existing carts reference missing owners. Restore the Sender users table from a matching backup of this site.', 'sender-net-automated-emails') . ' ' . $manual);
        }
        if ($manual !== '') return $manual;
        return __('Sender could not finish setting up its database tables. It will retry automatically. If this message persists, contact your hosting provider or Sender support.', 'sender-net-automated-emails');
    }

}
