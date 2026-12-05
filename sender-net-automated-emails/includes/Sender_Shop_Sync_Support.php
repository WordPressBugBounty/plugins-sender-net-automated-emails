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

    private static function storeType(): string
    {
        if (!class_exists('ActionScheduler', false)) return '';
        $store = ActionScheduler::store();
        // Inherited hybrid lookups can migrate legacy actions during inspection.
        if ($store instanceof ActionScheduler_HybridStore) return ActionScheduler_HybridStore::class;
        if ($store instanceof ActionScheduler_wpPostStore) return ActionScheduler_wpPostStore::class;
        if ($store instanceof ActionScheduler_DBStore) return ActionScheduler_DBStore::class;
        return get_class($store);
    }

    /** Read this job's exact batch, including rows already completed or cancelled. */
    public static function batchAction(array $state): ?array
    {
        try {
            return self::readBatchAction($state);
        } catch (Throwable $e) {
            // An optional scheduler observation can be unavailable during cancellation or status inspection.
            return null;
        }
    }

    private static function readBatchAction(array $state): ?array
    {
        global $wpdb;
        $id = self::identifier($state['job_id'] ?? null);
        if ($id === null || !isset($state['work_seq']) || ($state['format'] ?? null) !== 2
            || !class_exists('Sender_Shop_Export')) return null;
        $sequence = (int) $state['work_seq'];
        $type = self::storeType();
        $args = wp_json_encode([$id, $sequence]);
        $sources = [];
        if (in_array($type, [ActionScheduler_DBStore::class, ActionScheduler_HybridStore::class], true)
            && isset($wpdb->actionscheduler_actions, $wpdb->actionscheduler_groups)) {
            $sources['tables'] = $wpdb->prepare(
                "SELECT a.action_id, BINARY a.status AS status, a.claim_id <> 0 AS claimed, a.claim_id,
                        a.attempts, a.last_attempt_gmt, a.scheduled_date_gmt, 0 AS legacy
                 FROM {$wpdb->actionscheduler_actions} a
                 JOIN {$wpdb->actionscheduler_groups} g ON g.group_id = a.group_id
                 WHERE a.hook = %s AND g.slug = %s AND a.args = BINARY %s",
                Sender_Shop_Export::ACTION, Sender_Shop_Export::GROUP, $args
            );
        }
        if (in_array($type, [ActionScheduler_wpPostStore::class, ActionScheduler_HybridStore::class], true)) {
            // The hybrid API can migrate rows. The legacy runner also updates post status outside the post cache.
            $sources['legacy'] = $wpdb->prepare(
                "SELECT p.ID AS action_id,
                        CASE p.post_status WHEN 'publish' THEN 'complete' WHEN 'trash' THEN 'canceled' ELSE p.post_status END AS status,
                        p.post_password <> '' AS claimed, NULL AS claim_id, p.menu_order AS attempts,
                        CASE WHEN p.menu_order > 0 OR p.post_password <> '' THEN p.post_modified_gmt END AS last_attempt_gmt,
                        p.post_date_gmt AS scheduled_date_gmt, 1 AS legacy
                 FROM {$wpdb->posts} p
                 JOIN {$wpdb->term_relationships} r ON r.object_id = p.ID
                 JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id
                 JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
                 WHERE p.post_type = 'scheduled-action' AND tt.taxonomy = 'action-group'
                   AND t.slug = %s AND p.post_title = %s AND p.post_content = BINARY %s",
                Sender_Shop_Export::GROUP, Sender_Shop_Export::ACTION, $args
            );
        }
        if (!$sources) return null;
        $previous = $wpdb->suppress_errors();
        try {
            $row = self::firstBatchRow(implode(' UNION ALL ', $sources));
            // Registered scheduler tables can still be missing during migration.
            if ($wpdb->last_error !== '' && isset($sources['tables'], $sources['legacy'])) {
                $row = self::firstBatchRow($sources['legacy']);
            }
            if (!$row) return null;

            // A missing claims table cannot invalidate a batch observed in the actions table.
            $row['claim_record_exists'] = null;
            if ($row['claim_id'] !== null && isset($wpdb->actionscheduler_claims)) {
                $row['claim_record_exists'] = $wpdb->get_var($wpdb->prepare(
                    "SELECT EXISTS(SELECT 1 FROM {$wpdb->actionscheduler_claims} WHERE claim_id = %d)",
                    $row['claim_id']
                ));
            }
            unset($row['claim_id']);
        } finally {
            $wpdb->suppress_errors($previous);
        }
        return $row + ['job_id' => $id, 'work_seq' => $sequence, 'observed_at_utc' => gmdate('Y-m-d H:i:s')];
    }

    private static function firstBatchRow(string $candidates)
    {
        global $wpdb;
        return $wpdb->get_row("SELECT * FROM ($candidates) AS batches
            ORDER BY CASE status WHEN 'in-progress' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END,
                     CASE WHEN status = 'pending' THEN scheduled_date_gmt END, legacy ASC, action_id DESC LIMIT 1", ARRAY_A);
    }

    private static function pendingActionTimestamp(string $storeClass, int $actionId, ?string $queueDate): ?int
    {
        global $wpdb;
        if (!class_exists($storeClass) || Sender_Helper::validateSyncDate($queueDate) === null) return null;
        // The row holds the effective UTC pickup time; even undated actions can have a row date.
        $pickup = strtotime($queueDate . ' UTC');
        if ($pickup === false) return null;
        if ($storeClass === ActionScheduler_DBStore::class) {
            // fetch_action() logs invalid schedules. Read only the saved schedule for this batch.
            $raw = $wpdb->get_var($wpdb->prepare(
                "SELECT schedule FROM {$wpdb->actionscheduler_actions} WHERE action_id = %d", $actionId
            ));
            // Read Action Scheduler's dated schedules without running object wakeup hooks.
            $saved = is_string($raw) ? @unserialize($raw, ['allowed_classes' => false]) : null;
            if (!($saved instanceof __PHP_Incomplete_Class)) return null;
            $fields = (array) $saved;
            $class = $fields['__PHP_Incomplete_Class_Name'];
            if (!in_array($class, [ActionScheduler_SimpleSchedule::class, ActionScheduler_IntervalSchedule::class, ActionScheduler_CronSchedule::class], true)) return null;
            $timestamp = $fields["\0*\0scheduled_timestamp"] ?? null;
            if ($timestamp === null && $class === ActionScheduler_SimpleSchedule::class) {
                $timestamp = $fields["\0ActionScheduler_SimpleSchedule\0timestamp"] ?? null;
            }
            return is_int($timestamp) ? $pickup : null;
        }
        if ($storeClass !== ActionScheduler_wpPostStore::class
            || get_post_type($actionId) !== ActionScheduler_wpPostStore::POST_TYPE) return null;
        $schedule = get_post_meta($actionId, ActionScheduler_wpPostStore::SCHEDULE_META_KEY, true);
        $date = $schedule instanceof ActionScheduler_Schedule ? $schedule->get_date() : null;
        return $date instanceof DateTimeInterface ? $pickup : null;
    }

    private static function actionDetails($row): ?array
    {
        if (!is_array($row) || !isset($row['action_id'], $row['work_seq'], $row['claimed'], $row['attempts'])) return null;
        return [
            'job_id' => self::identifier($row['job_id'] ?? null),
            'work_seq' => (int) $row['work_seq'],
            'action_id' => (int) $row['action_id'],
            'status' => self::identifier($row['status'] ?? null),
            // The queue can assign a pickup time even to an undated or unrecognized schedule.
            'queue_pickup_at_utc' => ($row['status'] ?? null) === 'pending'
                ? Sender_Helper::validateSyncDate($row['scheduled_date_gmt'] ?? null) : null,
            'claimed' => (bool) $row['claimed'],
            // Legacy post storage carries its claim on the action and has no separate claim record.
            'claim_record_exists' => isset($row['claim_record_exists']) ? (bool) $row['claim_record_exists'] : null,
            'attempts' => (int) $row['attempts'],
            'last_attempt_at_utc' => Sender_Helper::validateSyncDate($row['last_attempt_gmt'] ?? null),
            'observed_at_utc' => Sender_Helper::validateSyncDate($row['observed_at_utc'] ?? null),
        ];
    }

    private static function latestCompletion(string $type): ?string
    {
        global $wpdb;
        $latest = null;
        // The native table store stamps last_attempt_gmt again on completion.
        if (in_array($type, [ActionScheduler_DBStore::class, ActionScheduler_HybridStore::class], true) && isset($wpdb->actionscheduler_actions)) {
            $previous = $wpdb->suppress_errors();
            try {
                $latest = Sender_Helper::validateSyncDate($wpdb->get_var(
                    "SELECT MAX(last_attempt_gmt) FROM {$wpdb->actionscheduler_actions} WHERE status = 'complete'"
                ));
            } finally {
                $wpdb->suppress_errors($previous);
            }
        }
        if (in_array($type, [ActionScheduler_wpPostStore::class, ActionScheduler_HybridStore::class], true)) {
            // Later edits to completed legacy actions can move this timestamp forward.
            $legacy = Sender_Helper::validateSyncDate($wpdb->get_var(
                "SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_type = 'scheduled-action' AND post_status = 'publish'"
            ));
            if ($legacy !== null && ($latest === null || $legacy > $latest)) {
                $latest = $legacy;
            }
        }
        return $latest;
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
        $type = self::storeType();
        $action = self::batchAction($state);
        if (in_array($type, [ActionScheduler_DBStore::class, ActionScheduler_HybridStore::class, ActionScheduler_wpPostStore::class], true)
            && ($state['format'] ?? null) === 2 && class_exists('Sender_Shop_Export')) {
            $observedBatch = ($action['status'] ?? null) === 'in-progress';
            if (($action['status'] ?? null) === 'pending') {
                $storeClass = empty($action['legacy']) ? ActionScheduler_DBStore::class : ActionScheduler_wpPostStore::class;
                $observedBatch = self::pendingActionTimestamp(
                    $storeClass, (int) $action['action_id'], $action['scheduled_date_gmt']
                ) ?? true;
            }
            $scheduled = Sender_Shop_Export::nextScheduled($state, $source, $observedBatch);
        } else {
            $scheduled = Sender_Helper::nextSyncEvent($state, $source);
        }
        // This is WooCommerce's next scheduled cron tick. The host controls when it actually runs.
        $runnerDue = wp_next_scheduled('action_scheduler_run_queue', ['WP Cron']);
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
                'sender_action' => self::actionDetails($action),
                'sender_action_before_cancel' => self::actionDetails($state['action_before_cancel'] ?? null),
                'latest_queue_completion_at_utc' => self::latestCompletion($type),
                'overdue_seconds' => is_int($scheduled) && empty($state['attempt_id']) ? max(0, time() - $scheduled) : null,
                'automatic_cron_disabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
                'last_worker_entered_at_utc' => Sender_Helper::validateSyncDate($worker['entered_at_utc'] ?? null),
                'last_worker_claim_result' => self::identifier($worker['claim_result'] ?? null),
                'last_worker_job_id' => self::identifier($worker['job_id'] ?? null),
                'last_worker_work_seq' => isset($worker['work_seq']) ? (int) $worker['work_seq'] : null,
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
        $data = ['work_seq' => isset($state['work_seq']) ? (int) $state['work_seq'] : null];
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
