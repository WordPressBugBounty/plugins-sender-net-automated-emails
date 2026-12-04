<?php

if (!defined('ABSPATH')) {
    exit;
}

/** Authenticated support operations share the normal sync's job ownership rules. */
class Sender_Shop_Sync_Support
{
    private static function snapshot()
    {
        global $wpdb;
        // getSyncState() recovers expired cancellations. Inspection must not do that.
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            Sender_Helper::SYNC_STATE_OPTION
        ));
        if ($wpdb->last_error !== '') {
            return new WP_Error('sync_state_unavailable', 'Could not read shop sync state.', ['status' => 503]);
        }
        $state = maybe_unserialize($value);
        return is_array($state) ? $state : [];
    }

    private static function identifier($value)
    {
        return is_string($value) && preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/', $value) ? $value : null;
    }

    public static function status()
    {
        $state = self::snapshot();
        if (is_wp_error($state)) return $state;
        $statuses = ['queued', 'running', 'cancelling', 'cancelled', 'failed', 'completed'];
        $status = in_array($state['status'] ?? null, $statuses, true) ? $state['status'] : 'unknown';
        $stages = ['', 'starting', 'customers', 'orders', 'products'];
        $updated = Sender_Helper::validateSyncDate($state['updated_at'] ?? null);
        $updatedEpoch = $updated ? (int) get_gmt_from_date($updated, 'U') : null;
        // Report eligibility for recovery; inspection does not recover the job.
        // Preserve unknown diagnostic time for an explicitly null modern field.
        $cancelledAt = array_key_exists('cancel_requested_at', $state) && $state['cancel_requested_at'] === null
            ? null : Sender_Helper::getSyncCancellationRequestedAt($state);
        $scheduled = Sender_Helper::nextSyncEvent($state, $source);
        // This is WooCommerce's next scheduled cron tick. The host controls when it actually runs.
        $runnerDue = $source === 'action_scheduler_batch'
            ? wp_next_scheduled('action_scheduler_run_queue', ['WP Cron']) : false;
        $worker = get_option(Sender_Helper::SYNC_WORKER_DEBUG_OPTION, []);
        $schedule = get_option(Sender_Helper::SYNC_SCHEDULE_DEBUG_OPTION, []);
        $worker = is_array($worker) ? $worker : [];
        $schedule = is_array($schedule) ? $schedule : [];
        return new WP_REST_Response([
            'checked_at_utc' => gmdate('Y-m-d H:i:s'),
            'plugin_version' => defined('SENDER_PLUGIN_VERSION') ? SENDER_PLUGIN_VERSION : null,
            'tracking_enabled' => (bool) get_option('sender_allow_tracking'),
            'cart_recovery_update' => class_exists('Sender_Cart_Recovery_Sync') ? Sender_Cart_Recovery_Sync::getStatus() : null,
            'job' => [
                'id' => self::identifier($state['job_id'] ?? null),
                'status' => $status,
                'stage' => in_array($state['stage'] ?? null, $stages, true) ? $state['stage'] : null,
                'updated_at_site' => $updated,
                'idle_seconds' => $updatedEpoch ? max(0, time() - $updatedEpoch) : null,
                'cancellation_retry_after_seconds' => $status === 'cancelling' && $cancelledAt
                    ? max(0, $cancelledAt + Sender_Helper::SYNC_CANCELLATION_TIMEOUT - time()) : null,
                // Explicitly select metadata: never return pending customer/order payloads or email cursors.
                'progress' => self::progress($state),
            ],
            'scheduler' => [
                'scheduled_at_utc' => is_int($scheduled) ? gmdate('Y-m-d H:i:s', $scheduled) : null,
                'scheduled_via' => $source,
                'action_scheduler_cron_due_at_utc' => $runnerDue ? gmdate('Y-m-d H:i:s', $runnerDue) : null,
                'overdue_seconds' => is_int($scheduled) && empty($state['attempt_id']) ? max(0, time() - $scheduled) : null,
                'automatic_cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
                'last_worker_entered_at_utc' => Sender_Helper::validateSyncDate($worker['entered_at_utc'] ?? null),
                'last_worker_claim_result' => self::identifier($worker['claim_result'] ?? null),
                'last_schedule_attempt_at_utc' => Sender_Helper::validateSyncDate($schedule['attempted_at_utc'] ?? null),
                'last_schedule_result' => in_array($schedule['result'] ?? null, ['accepted', 'failed'], true)
                    ? $schedule['result'] : null,
                'last_schedule_error_code' => self::identifier($schedule['error_code'] ?? null),
            ],
        ], 200);
    }

    public static function resumeCartRecoveryUpdate($api)
    {
        if (!class_exists('Sender_Cart_Recovery_Sync')) {
            return new WP_Error('cart_recovery_unavailable', 'Cart recovery updates are unavailable.', ['status' => 409]);
        }

        $update = Sender_Cart_Recovery_Sync::getStatus();
        $queued = $update['can_resume'] && (new Sender_Cart_Recovery_Sync($api))->resume();
        $response = self::status();
        if (is_wp_error($response)) {
            return $response;
        }

        $update = $response->get_data()['cart_recovery_update'];
        if ($update['status'] === 'paused') {
            return new WP_Error('cart_recovery_unavailable', 'Connect the WooCommerce store first.', ['status' => 409]);
        }
        if ($queued) {
            $response->set_status(202);
        } elseif ($update['can_resume']) {
            return new WP_Error('cart_recovery_retry_failed', 'WordPress could not schedule the cart recovery update.', ['status' => 503]);
        }
        return $response;
    }

    private static function progress(array $state): array
    {
        $data = [];
        foreach (['phase', 'operation', 'last_error'] as $key) {
            $value = $state[$key] ?? null;
            $data[$key] = is_string($value) && preg_match('/\A[a-z0-9_]{1,64}\z/', $value) ? $value : null;
        }
        foreach (['batches_accepted', 'customers_accepted', 'orders_accepted', 'failures', 'recoveries'] as $key) {
            $data[$key] = isset($state[$key]) && is_numeric($state[$key]) ? max(0, (int) $state[$key]) : 0;
        }
        $response = is_array($state['last_response'] ?? null) ? $state['last_response'] : [];
        $data['last_http_status'] = isset($response['http_status']) && is_int($response['http_status'])
            ? $response['http_status'] : null;
        $data['last_response_at_utc'] = Sender_Helper::validateSyncDate($response['at_utc'] ?? null);
        return $data;
    }

    public static function cancel(array $data)
    {
        $id = self::identifier($data['job_id'] ?? null);
        if ($id === null) {
            return new WP_Error('invalid_sync_job', 'A valid job_id from get-shop-sync-status is required.', ['status' => 400]);
        }
        $state = self::snapshot();
        if (is_wp_error($state)) return $state;
        if (($state['job_id'] ?? null) !== $id) {
            return new WP_Error('sync_job_changed', 'The shop sync job changed. Read its status again.', ['status' => 409]);
        }
        if (!Sender_Helper::cancelSyncJob($id)) {
            return new WP_Error('sync_not_cancelled', 'This shop sync job cannot be cancelled. Read its status again.', ['status' => 409]);
        }
        $response = self::status();
        if (!is_wp_error($response)) {
            if ($response->get_data()['job']['id'] !== $id) {
                return new WP_Error('sync_job_changed', 'The shop sync job changed. Read its status again.', ['status' => 409]);
            }
            $response->set_status($response->get_data()['job']['status'] === 'cancelling' ? 202 : 200);
        }
        return $response;
    }
}
