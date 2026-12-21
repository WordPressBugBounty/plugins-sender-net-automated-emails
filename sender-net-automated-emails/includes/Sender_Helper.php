<?php

if (!defined('ABSPATH')) {
    exit;
}

class Sender_Helper
{
    /**
     * What the SDK's trackVisitors call needs. Sender's /visitor no longer returns a subscriber id it finds by
     * email (that told anyone whether an email is subscribed), so pass the id this site already got from the API.
     */
    public static function trackVisitorData($email, $subscriberId = null)
    {
        $data = ['email' => $email];

        if (empty($subscriberId)) {
            require_once __DIR__ . '/Model/Sender_User.php';
            $senderUser = (new Sender_User())->findBy('email', $email);
            $subscriberId = $senderUser ? $senderUser->sender_subscriber_id : null;
        }

        if (!empty($subscriberId)) {
            $data['subscriber_id'] = (string) $subscriberId;
        }

        return $data;
    }

    public static function submittedNewsletterConsent(string $field = 'sender_newsletter', string $changedField = 'sender_newsletter_changed'): ?bool
    {
        if (!isset($_POST[$field]) || !is_scalar($_POST[$field])) {
            return null;
        }
        if ((string) $_POST[$field] === '1') {
            return true;
        }
        // Classic checkout always posts a hidden zero, even for an untouched box.
        return isset($_POST[$changedField]) && is_scalar($_POST[$changedField]) && (string) $_POST[$changedField] === '1'
            ? false : null;
    }

    #Used for email_marketing_consent
    const SUBSCRIBED = 'subscribed';
    const UNSUBSCRIBED = 'unsubscribed';
    const NOT_SUBSCRIBED = 'not_subscribed';
    const EMAIL_MARKETING_META_KEY = 'email_marketing_consent';

    #Used for updating channel status directly
    const UPDATE_STATUS_ACTIVE = 'ACTIVE';
    const UPDATE_STATUS_UNSUBSCRIBED = 'UNSUBSCRIBED';
    const UPDATE_STATUS_NON_SUBSCRIBED = 'NON-SUBSCRIBED';

    #Wocoomerce order statuses
    const ORDER_ON_HOLD = 'wc-on-hold';
    const ORDER_PENDING_PAYMENT = 'wc-pending';
    const ORDER_COMPLETED = 'wc-completed';
    const ORDER_PAID = 'wc-processing';

    #Used for updating sender carts
    const CONVERTED_CART = '2';
    const UNPAID_CART = '3';

    #POST_META
    CONST SENDER_CART_META = 'sender_remote_id';

    const SENDER_CART_DATA = '_sender_cart_data';
    const SENDER_CART_TRACK_PENDING = '_sender_cart_track_pending';

    const ORDER_NOT_PAID_STATUSES = [
        self::ORDER_ON_HOLD,
        self::ORDER_PENDING_PAYMENT
    ];

    const TRANSIENT_LOG_IN = 'sender_user_logged_in';
    const TRANSIENT_LOG_OUT = 'sender_user_logged_out';
    const TRANSIENT_RECOVER_CART = 'sender_recovered_cart';
    const TRANSIENT_SYNC_FINISHED = 'sender_sync_finished';
    const TRANSIENT_SYNC_IN_PROGRESS = 'sender_sync_in_progress';
    const TRANSIENT_PREPARE_CONVERT = 'sender_prepare_convert';
    const TRANSIENT_SENDER_X_RATE = 'sender_api_rate_limited';

    const SENDER_JS_FILE_NAME = 'sender-wordpress-plugin';
    const TRANSIENT_SENDER_THANK_YOU = 'sender_thankyou_seen_';

    const SYNC_STATE_OPTION = 'sender_sync_state';
    const SYNC_WORKER_DEBUG_OPTION = 'sender_sync_worker_debug';
    const SYNC_SCHEDULE_DEBUG_OPTION = 'sender_sync_schedule_debug';
    const SYNC_CANCELLATION_TIMEOUT = 15 * MINUTE_IN_SECONDS;

    public static function getSyncState(): array
    {
        $state = maybe_unserialize(self::getSyncStateValue());
        if (is_array($state) && !empty($state['status'])) {
            return $state;
        }

        // Compatibility with exports started before this update.
        return [
            'status' => get_transient(self::TRANSIENT_SYNC_IN_PROGRESS) ? 'running'
                : ((get_option(self::TRANSIENT_SYNC_FINISHED, false) || get_transient(self::TRANSIENT_SYNC_FINISHED)) ? 'completed' : 'unknown'),
            'stage' => '',
        ];
    }

    private static function getSyncStateValue()
    {
        global $wpdb;
        // Read the worker's latest state, including on sites with persistent object caches.
        $query = $wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            self::SYNC_STATE_OPTION
        );
        $previous = $wpdb->get_var($query);
        $state = maybe_unserialize($previous);
        if (!is_array($state)) return $previous;
        $stored = $state;
        if (($state['status'] ?? '') === 'cancelling' && self::hasExpiredCancellation($state)) {
            // A terminated worker cannot acknowledge cancellation after its grace period.
            $state['status'] = 'cancelled';
            $state['updated_at'] = current_time('mysql');
            $state['recovered_at_utc'] = gmdate('Y-m-d H:i:s');
        }
        // Also clear data left by a worker that finished before this update.
        $state = self::discardFinishedBatch($state);
        if ($state === $stored) return $previous;
        if (self::replaceSyncState($previous, $state)) {
            return maybe_serialize($state);
        }

        // A concurrent request changed the job. Return its state, never our stale copy.
        return $wpdb->get_var($query);
    }

    private static function hasExpiredCancellation(array $state): bool
    {
        $requestedAt = self::getSyncCancellationRequestedAt($state);
        return $requestedAt !== null && $requestedAt > 0 && time() - $requestedAt >= self::SYNC_CANCELLATION_TIMEOUT;
    }

    private static function discardFinishedBatch(array $state): array
    {
        if (($state['format'] ?? null) === 2 && in_array($state['status'] ?? '', ['completed', 'failed', 'cancelled'], true)) {
            $state['pending_batch'] = null;
            if (is_string($state['cursor'] ?? null)) $state['cursor'] = null;
            $state['attempt_id'] = null;
            $state['lease_until'] = 0;
        }
        return $state;
    }

    /** Resolve the cancellation time without recovering or writing sync state. */
    public static function getSyncCancellationRequestedAt(array $state): ?int
    {
        if (isset($state['cancel_requested_at'])) {
            $requestedAt = $state['cancel_requested_at'];
            if (!is_int($requestedAt) && !(is_string($requestedAt) && ctype_digit($requestedAt))) {
                return null;
            }
            return (int) $requestedAt > 0 ? (int) $requestedAt : null;
        }

        // Legacy dates are site-local; explicit null follows this worker fallback too.
        $updatedAt = self::validateSyncDate($state['updated_at'] ?? null);
        return $updatedAt !== null ? (int) get_gmt_from_date($updatedAt, 'U') : null;
    }

    public static function validateSyncDate($value): ?string
    {
        if (!is_string($value) || strpos($value, "\0") !== false) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d H:i:s') === $value ? $value : null;
    }

    public static function queueSyncJob($delay, $existingOnly = false)
    {
        $previous = self::getSyncStateValue();
        $state = maybe_unserialize($previous);
        if ($existingOnly && (!is_array($state) || ($state['status'] ?? '') !== 'queued')) {
            return false;
        }
        if (is_array($state) && in_array($state['status'] ?? '', ['running', 'cancelling'], true)) {
            return false;
        }
        if (is_array($state) && ($state['status'] ?? '') === 'queued') {
            return $state;
        }
        $state = [
            'status' => 'queued',
            'job_id' => wp_generate_uuid4(),
            'stage' => '',
            'not_before' => time() + max(0, (int) $delay),
            'updated_at' => current_time('mysql'),
        ];
        if ($previous === null) {
            return add_option(self::SYNC_STATE_OPTION, $state, '', false) ? $state : false;
        }
        return self::replaceSyncState($previous, $state) ? $state : false;
    }

    private static function replaceSyncState($previous, array $state): bool
    {
        global $wpdb;
        // Compare the exact stored bytes without sending a second copy of a pending batch.
        $changed = $wpdb->query(self::syncStateUpdateSql($state, hash('sha256', $previous)));
        if ($changed !== 1) {
            return false;
        }
        wp_cache_delete(self::SYNC_STATE_OPTION, 'options');
        return true;
    }

    private static function syncStateUpdateSql(array $state, string $previousHash): string
    {
        global $wpdb;
        return $wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND SHA2(BINARY option_value, 256) = %s",
            maybe_serialize($state), self::SYNC_STATE_OPTION, $previousHash
        );
    }

    /** Measure the escaped database write before rejecting a single large record. */
    public static function syncStateWriteBytes(array $state): int
    {
        global $wpdb;
        $sql = self::syncStateUpdateSql($state, hash('sha256', ''));
        if (method_exists($wpdb, 'remove_placeholder_escape')) $sql = $wpdb->remove_placeholder_escape($sql);
        return strlen($sql);
    }

    /** Atomically change one job without trusting the WordPress option cache. */
    public static function changeSyncJob(string $jobId, callable $change)
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $previous = self::getSyncStateValue();
            $state = maybe_unserialize($previous);
            if (!is_array($state) || ($state['job_id'] ?? null) !== $jobId) return false;
            $next = $change($state);
            if (!is_array($next)) return false;
            $next = self::discardFinishedBatch($next);
            if (maybe_serialize($next) === $previous || self::replaceSyncState($previous, $next)) return $next;
        }
        throw new RuntimeException('Unable to persist shop sync progress.');
    }

    public static function claimSyncJob(&$reason = null, array $initialState = [])
    {
        $previous = self::getSyncStateValue();
        $state = maybe_unserialize($previous);
        if (!is_array($state) || ($state['status'] ?? '') !== 'queued') {
            $reason = 'state_not_queued';
            return false;
        }
        if (($state['not_before'] ?? 0) > time()) {
            $reason = 'not_due_yet';
            return false;
        }

        $state += $initialState;
        $state['job_id'] = $state['job_id'] ?? wp_generate_uuid4();
        $state['status'] = 'running';
        $state['stage'] = 'starting';
        $state['updated_at'] = current_time('mysql');
        // Compare-and-swap: cron, multiple tabs, and AJAX must not start the same job twice.
        $claimed = self::replaceSyncState($previous, $state);
        global $wpdb;
        $reason = $claimed ? 'claimed' : ($wpdb->last_error ? 'database_error' : 'state_changed');
        return $claimed ? $state : false;
    }

    public static function cancelSyncJob($jobId): bool
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $previous = self::getSyncStateValue();
            $state = maybe_unserialize($previous);
            if (!is_array($state) || ($state['job_id'] ?? '') !== $jobId) {
                return false;
            }
            if (in_array($state['status'], ['cancelled', 'cancelling'], true)) {
                return true;
            }
            if (!in_array($state['status'], ['queued', 'running'], true)) {
                return false;
            }
            if (($state['format'] ?? null) === 2 && class_exists('Sender_Shop_Export')) {
                require_once __DIR__ . '/Sender_Shop_Sync_Support.php';
                $state['action_before_cancel'] = Sender_Shop_Sync_Support::batchAction($state);
            }
            if ($state['status'] === 'queued') {
                // Clear before releasing the queued state, so a new sync's event
                // cannot be removed by a late cancellation request.
                wp_clear_scheduled_hook('sender_export_shop_data_cron');
            }
            $betweenBatches = ($state['format'] ?? null) === 2 && empty($state['attempt_id']);
            $state['status'] = $state['status'] === 'queued' || $betweenBatches ? 'cancelled' : 'cancelling';
            $state['cancel_requested_at'] = time();
            $state['updated_at'] = current_time('mysql');
            $state = self::discardFinishedBatch($state);
            if (self::replaceSyncState($previous, $state)) {
                if ($state['status'] === 'cancelled' && class_exists('Sender_Shop_Export')) {
                    Sender_Shop_Export::clearScheduled($state);
                }
                return true;
            }
        }
        return false;
    }

    public static function updateClaimedSyncJob(array $workerState): array
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $previous = self::getSyncStateValue();
            $state = maybe_unserialize($previous);
            if (!is_array($state) || ($state['job_id'] ?? null) !== ($workerState['job_id'] ?? null)
                || !in_array($state['status'], ['running', 'cancelling'], true)) {
                throw new \RuntimeException('Sync worker no longer owns this job.', 499);
            }
            if ($state['status'] === 'cancelling') {
                if (!in_array($workerState['status'], ['failed', 'cancelled'], true)) {
                    throw new \RuntimeException('Sync cancellation requested.', 499);
                }
                $workerState['status'] = 'cancelled';
            }
            // Identical same-second heartbeats need no database write.
            if (maybe_serialize($workerState) === $previous || self::replaceSyncState($previous, $workerState)) {
                return $workerState;
            }
        }
        throw new \RuntimeException('Unable to persist sync progress.');
    }

    public static function nextSyncEvent(array $state, &$source = null)
    {
        if (($state['format'] ?? null) === 2 && class_exists('Sender_Shop_Export')) {
            return Sender_Shop_Export::nextScheduled($state, $source);
        }
        $scheduled = wp_next_scheduled('sender_export_shop_data_cron');
        $source = $scheduled ? 'wp_cron_starter' : null;
        return $scheduled;
    }

    public static function getSyncDiagnostics(array $state): array
    {
        $now = time();
        $scheduled = self::nextSyncEvent($state);
        $lock = get_transient('doing_cron');
        return [
            'checked_at_utc' => gmdate('Y-m-d H:i:s', $now),
            'eligible_at_utc' => isset($state['not_before']) ? gmdate('Y-m-d H:i:s', $state['not_before']) : null,
            'scheduled_at_utc' => is_int($scheduled) ? gmdate('Y-m-d H:i:s', $scheduled) : null,
            'overdue_seconds' => is_int($scheduled) ? max(0, $now - $scheduled) : null,
            'wp_cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'alternate_wp_cron' => defined('ALTERNATE_WP_CRON') && ALTERNATE_WP_CRON,
            'cron_lock_age_seconds' => is_numeric($lock) ? max(0, (int) floor(microtime(true) - (float) $lock)) : null,
            'cron_lock_timeout_seconds' => defined('WP_CRON_LOCK_TIMEOUT') ? WP_CRON_LOCK_TIMEOUT : 60,
            // This is the last callback attempt, possibly from an earlier sync.
            'last_worker_attempt' => get_option(self::SYNC_WORKER_DEBUG_OPTION, null),
            'last_schedule_attempt' => get_option(self::SYNC_SCHEDULE_DEBUG_OPTION, null),
        ];
    }

    public static function isSyncRunning(): bool
    {
        return in_array(self::getSyncState()['status'], ['queued', 'running', 'cancelling'], true);
    }

    public static function handleChannelStatus($sender_newsletter = null)
    {
        if (is_array($sender_newsletter) && isset($sender_newsletter['state'])) {
            return $sender_newsletter['state'] === self::SUBSCRIBED ? 1 : 0;
        } else {
            return (int)$sender_newsletter === 1 ? self::SUBSCRIBED : ((int)$sender_newsletter === 0 ? self::UNSUBSCRIBED : self::NOT_SUBSCRIBED);
        }
    }

    public static function generateEmailMarketingConsent($status = null)
    {
        if (!$status) {
            $status = self::handleChannelStatus($status);
        }

        return [
            'state' => $status,
            'opt_in_level' => 'single_opt_in',
            'consent_updated_at' => current_time('Y-m-d H:i:s'),
        ];
    }

    public static function shouldChangeChannelStatus($objectId, $type)
    {
        if ($type === 'user') {
            $emailConsent = get_user_meta($objectId, self::EMAIL_MARKETING_META_KEY, true);
        } elseif ($type === 'order') {
            $emailConsent = get_post_meta($objectId, self::EMAIL_MARKETING_META_KEY, true);
        }

        if (isset($emailConsent['state']) && $emailConsent['state'] === self::SUBSCRIBED) {
            return true;
        }

        #Check for old sender_newsletter if email_marketing_consent is not found
        if ($type === 'user') {
            $oldSenderNewsletter = (int)get_user_meta($objectId, 'sender_newsletter', true);
            if ($oldSenderNewsletter === 1) {
                return true;
            }
        }

        if ($type === 'order') {
            $oldSenderNewsletter = (int)get_post_meta($objectId, 'sender_newsletter', true);
            if ($oldSenderNewsletter === 1) {
                return true;
            }
        }

        return false;
    }

    public static function senderIsWooEnabled()
    {
        include_once(ABSPATH . 'wp-admin/includes/plugin.php');
        return is_plugin_active('woocommerce/woocommerce.php');
    }

    public static function columnExists($table, $column)
    {
        global $wpdb;
        return (bool) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s",
                $table,
                $column
            )
        );
    }

    public static function normalizeIpToIpv4( string $ip ): string
    {
        if (strpos($ip, '::ffff:') === 0) {
            $maybeIpv4 = substr($ip, 7);
            if (filter_var($maybeIpv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $maybeIpv4;
            }
        }

        return $ip;
    }

    public static function getProductImageUrl(WC_Product $product, $size='woocommerce_thumbnail'): string {
        $img_id = $product->get_image_id();

        if(empty($img_id) && $product->is_type('variation')){
            $parent = wc_get_product($product->get_parent_id());
            if($parent){
                $img_id = $parent->get_image_id();
            }
        }

        if(empty($img_id)){
            $gallery_ids = $product->get_gallery_image_ids();
            if(empty($gallery_ids) && $product->is_type('variation')){
                $parent = isset($parent) ? $parent : wc_get_product($product->get_parent_id());
                if($parent){
                    $gallery_ids = $parent->get_gallery_image_ids();
                }
            }
            if(!empty($gallery_ids)){
                $img_id = $gallery_ids[0];
            }
        }

        if(!empty($img_id)){
            $src = wp_get_attachment_image_src($img_id, $size);
            if(is_array($src) && !empty($src[0])){
                return (string)$src[0];
            }
            $raw = wp_get_attachment_url($img_id);
            if($raw){
                return (string)$raw;
            }
        }

        if(function_exists('wc_placeholder_img_src')){
            return (string)wc_placeholder_img_src($size);
        }

        return '';
    }

    public static function getProductShortText(WC_Product $product, int $maxLen = 300) : string {
        $text = $product->get_short_description();
        if (!is_string($text) || $text === '' ) {
            $text = $product->get_description();
        }

        if ((!is_string($text) || $text === '') && $product->is_type('variation')) {
            $parent = wc_get_product($product->get_parent_id());
            if ( $parent ) {
                $text = $parent->get_short_description();
                if (!is_string($text) || $text === '') {
                    $text = $parent->get_description();
                }
            }
        }

        if (!is_string($text)) {
            $text = '';
        }

        $text = strip_shortcodes($text);
        $text = wp_strip_all_tags($text, true);
        $text = html_entity_decode($text,ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $text = trim(preg_replace('/\s+/', ' ', $text));

        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($text, 'UTF-8') > $maxLen) {
                $text = mb_substr($text, 0, $maxLen, 'UTF-8') . '…';
            }
        } else {
            if (strlen($text) > $maxLen) {
                $text = substr($text, 0, $maxLen) . '…';
            }
        }

        return $text;
    }


}
