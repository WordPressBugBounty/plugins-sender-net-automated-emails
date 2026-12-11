<?php

if (!defined('ABSPATH')) {
    exit;
}

class Sender_Registration_Consent_Sync
{
    const ACTION = 'sender_deliver_registration_opt_in';
    const GROUP = 'sender-registration-consent';

    public static function pendingMetaKey(): string
    {
        global $wpdb;
        return $wpdb->get_blog_prefix() . 'sender_pending_registration_opt_in';
    }

    public static function hasPendingOptIn($userId): bool
    {
        $pending = get_user_meta($userId, self::pendingMetaKey(), true);
        return (!is_array($pending) || empty($pending['opt_out']))
            && self::matchesDecision($userId, $pending, true);
    }

    public static function hasPendingOptOut($userId): bool
    {
        $pending = get_user_meta($userId, self::pendingMetaKey(), true);
        return is_array($pending) && !empty($pending['opt_out']) && self::matchesDecision($userId, $pending, false);
    }

    private static function matchesDecision($userId, $pending, bool $subscribe): bool
    {
        $signature = is_array($pending) ? $pending['signature'] : $pending;
        return is_string($signature) && $signature !== '' && $signature === self::signature(get_userdata($userId), $subscribe);
    }

    public static function canStartExplicitOptIn($userId): bool
    {
        if (!self::hasPendingOptIn($userId)) {
            return true;
        }

        $pending = get_user_meta($userId, self::pendingMetaKey(), true);
        if (!is_array($pending) || $pending['lease_until'] > time()) {
            return false;
        }

        // Failed cleanup can leave a row after the last worker has finished. Only a
        // new checked box may replace it, and only if nobody is delivering it.
        $args = [(int) $userId, $pending['signature'], $pending['attempts']];
        foreach ([$args, array_merge($args, [true])] as $jobArgs) {
            if (wp_next_scheduled(self::ACTION, $jobArgs)) {
                return false;
            }
            if (function_exists('as_next_scheduled_action') && self::isActionSchedulerReady()) {
                try {
                    if (as_next_scheduled_action(self::ACTION, $jobArgs, self::GROUP)) {
                        return false;
                    }
                } catch (Exception $e) {
                    // The existing delivery may still be running.
                    return false;
                }
            }
        }
        return self::replacePending($userId, $pending, null) === true;
    }

    public static function sendOptIn($userId): void
    {
        self::start($userId, true);
    }

    public static function sendOptOut($userId): void
    {
        self::start($userId, false);
    }

    private static function start($userId, bool $subscribe): void
    {
        $signature = self::signature(get_userdata($userId), $subscribe);
        if ($signature === '') {
            return;
        }
        $pending = ['signature' => $signature, 'attempts' => 0, 'frontend_used' => false, 'lease_until' => 0];
        $previous = get_user_meta($userId, self::pendingMetaKey(), true);
        if (!$subscribe) {
            $pending['opt_out'] = true;
            if (is_array($previous) && empty($previous['opt_out']) && $previous['lease_until'] > time()) {
                // An earlier POST may already be on the wire. Apply the unsubscribe
                // after it returns, or after its lease expires if that request stops.
                $pending['after_opt_in'] = $previous['signature'];
                $pending['lease_until'] = $previous['lease_until'];
            }
        }
        update_user_meta($userId, self::pendingMetaKey(), $pending);
        if (isset($pending['after_opt_in'])) {
            self::scheduleRetry($userId, $signature, 0);
        }
        if (is_array($previous) && $previous['signature'] !== $signature) {
            self::cancelRetry($userId, $previous['signature'], $previous['attempts']);
            self::cancelRetry($userId, $previous['signature'], $previous['attempts'], true);
        }
        if (isset($pending['after_opt_in'])) {
            return;
        }
        self::attempt($userId, $signature, 0, true);
    }

    public static function retryOnVisit($userId): void
    {
        $pending = get_user_meta($userId, self::pendingMetaKey(), true);
        if (!is_array($pending) || $pending['frontend_used'] || ($pending['attempts'] < 1 && empty($pending['after_opt_in']))) {
            return;
        }
        self::attempt($userId, $pending['signature'], $pending['attempts'], true);
    }

    // Bind queued consent to the address, connected account, and saved decision.
    // A changed address or a later opt-out invalidates even an already queued retry.
    private static function signature($user, bool $subscribe = true): string
    {
        if (!$user) {
            return '';
        }
        $consent = get_user_meta($user->ID, Sender_Helper::EMAIL_MARKETING_META_KEY, true);
        if (($consent['state'] ?? '') !== ($subscribe ? Sender_Helper::SUBSCRIBED : Sender_Helper::UNSUBSCRIBED)) {
            return '';
        }
        return wp_hash(serialize([
            strtolower($user->user_email),
            get_option('sender_api_key'),
            get_option('sender_store_register'),
            $consent,
        ]));
    }

    public static function isActionSchedulerReady(): bool
    {
        // Older WooCommerce versions initialize the store without firing action_scheduler_init.
        return is_callable(['ActionScheduler', 'is_initialized']) && ActionScheduler::is_initialized();
    }

    private static function scheduleRetry($userId, $signature, $attempt, bool $retryClaim = false): bool
    {
        $args = [(int) $userId, $signature, $attempt];
        if ($retryClaim) {
            // Different arguments let this one-shot recovery outlive the currently running job.
            $args[] = true;
        }
        $due = time() + MINUTE_IN_SECONDS * ($retryClaim ? 1 : 2 ** max(0, $attempt - 1));
        if (function_exists('as_schedule_single_action') && self::isActionSchedulerReady()) {
            try {
                if (as_next_scheduled_action(self::ACTION, $args, self::GROUP)
                    || as_schedule_single_action($due, self::ACTION, $args, self::GROUP)) {
                    return true;
                }
            } catch (Exception $e) {
                // A failed scheduler store must still allow WP-Cron and immediate signup delivery.
                error_log('[Sender Plugin] Action Scheduler could not queue the registration email opt-in.');
            }
        }
        if (!wp_next_scheduled(self::ACTION, $args)) {
            wp_schedule_single_event($due, self::ACTION, $args);
        }
        return (bool) wp_next_scheduled(self::ACTION, $args);
    }

    public static function deliver($userId, $signature, $attempt, bool $retryClaim = false): void
    {
        self::attempt($userId, $signature, $attempt, false, $retryClaim);
    }

    private static function attempt($userId, $signature, $attempt, bool $foreground, bool $retryClaim = false): void
    {
        $pending = get_user_meta($userId, self::pendingMetaKey(), true);
        // Jobs queued by an earlier build stored just the consent signature.
        $state = is_array($pending) ? $pending : [
            'signature' => $pending, 'attempts' => $attempt, 'frontend_used' => false, 'lease_until' => 0,
        ];
        $pageRetry = $foreground && ($attempt > 0 || isset($state['after_opt_in']));
        if (!$signature || $signature !== $state['signature'] || $attempt !== $state['attempts']
            || $state['lease_until'] > time() || ($pageRetry && $state['frontend_used'])) {
            return;
        }
        if ($attempt >= 5) {
            self::replacePending($userId, $pending, null);
            return;
        }

        // Reserve the attempt and spend the one page retry before issuing HTTP.
        $claimed = $state;
        $claimed['attempts']++;
        $claimed['frontend_used'] = $state['frontend_used'] || $pageRetry;
        $claimed['lease_until'] = time() + MINUTE_IN_SECONDS;
        $reserved = self::replacePending($userId, $pending, $claimed);
        if ($reserved === false) {
            return;
        }
        if ($reserved === null) {
            if ($retryClaim) {
                // The single delayed database retry was also exhausted.
                self::replacePending($userId, $pending, null);
            } elseif (!self::scheduleRetry($userId, $signature, $attempt, true)) {
                error_log('[Sender Plugin] Could not schedule recovery for the registration opt-in claim.');
            }
            return;
        }

        $user = get_userdata($userId);
        if (!get_option('sender_allow_tracking') || !get_option('sender_subscribe_label')
            || !get_option('sender_api_key') || get_option('sender_account_disconnected')
            || !Sender_Helper::senderIsWooEnabled() || $signature !== self::signature($user, empty($state['opt_out']))) {
            if (self::replacePending($userId, $claimed, null) && $pageRetry) {
                // A frontend visit can retire the decision before its queued worker runs.
                self::cancelRetry($userId, $signature, $attempt);
                self::cancelRetry($userId, $signature, $attempt, true);
            }
            return;
        }

        $count = $claimed['attempts'];
        // The job resumes from the reserved count if this request stops during HTTP.
        // At the send limit it only clears the expired claim.
        $scheduled = self::scheduleRetry($userId, $signature, $count);
        if ($pageRetry) {
            self::cancelRetry($userId, $signature, $attempt);
        }
        $claimIsCurrent = static function () use ($userId, $claimed): bool {
            // Another request may have changed consent while the account lookup was in flight.
            wp_cache_delete($userId, 'user_meta');
            return get_user_meta($userId, self::pendingMetaKey(), true) === $claimed
                && self::signature(get_userdata($userId), empty($claimed['opt_out'])) === $claimed['signature'];
        };
        $delivered = (new Sender_API())->sendRegistrationEmailConsent($user, empty($claimed['opt_out']), $foreground, $claimIsCurrent);
        if (empty($claimed['opt_out']) && self::resumeWaitingOptOut($userId, $signature, $foreground)) {
            self::cancelRetry($userId, $signature, $count);
            return;
        }
        if ($delivered !== false || $count >= 5) {
            $cleared = self::replacePending($userId, $claimed, null);
            if ($cleared && $scheduled) {
                self::cancelRetry($userId, $signature, $count);
            }
            if ($delivered === false) {
                wc_get_logger()->warning('Registration email consent delivery failed.', ['source' => self::GROUP]);
            }
            return;
        }

        if (!$scheduled) {
            $scheduled = self::scheduleRetry($userId, $signature, $count);
        }
        $next = $claimed;
        $next['lease_until'] = 0;
        // A failed enqueue still leaves the unused frontend fallback available.
        self::replacePending($userId, $claimed, $scheduled || !$next['frontend_used'] ? $next : null);
    }

    private static function resumeWaitingOptOut($userId, $optInSignature, bool $foreground): bool
    {
        wp_cache_delete($userId, 'user_meta');
        $pending = get_user_meta($userId, self::pendingMetaKey(), true);
        if (($pending['after_opt_in'] ?? '') !== $optInSignature || $pending['attempts'] !== 0) {
            return false;
        }
        $ready = $pending;
        unset($ready['after_opt_in']);
        $ready['lease_until'] = 0;
        if (!self::replacePending($userId, $pending, $ready)) {
            return false;
        }
        self::attempt($userId, $ready['signature'], 0, $foreground);
        // Keep the recovery job until attempt() has reserved or delivered the opt-out.
        self::cancelRetry($userId, $ready['signature'], 0);
        return true;
    }

    private static function cancelRetry($userId, $signature, $attempt, bool $retryClaim = false): void
    {
        $args = [(int) $userId, $signature, $attempt];
        if ($retryClaim) {
            $args[] = true;
        }
        if (function_exists('as_unschedule_all_actions') && self::isActionSchedulerReady()) {
            try {
                as_unschedule_all_actions(self::ACTION, $args, self::GROUP);
            } catch (Exception $e) {
                // An uncancelled job checks the pending claim before sending.
                error_log('[Sender Plugin] Action Scheduler could not cancel the registration email opt-in job.');
            }
        }
        wp_clear_scheduled_hook(self::ACTION, $args);
    }

    // Match the exact previously read row in SQL. A stale page or worker cannot
    // recreate a completed job, overwrite a newer choice, or acquire the same attempt.
    private static function replacePending($userId, $previous, ?array $next): ?bool
    {
        global $wpdb;
        $where = [
            'user_id' => (int) $userId,
            'meta_key' => self::pendingMetaKey(),
            'meta_value' => maybe_serialize($previous),
        ];
        // A zero-row result belongs to another claimant. Retry only a database error,
        // once, with the same expected value so the retry cannot overwrite a winner.
        for ($write = 0; $write < 2; $write++) {
            $changed = $next === null
                ? $wpdb->delete($wpdb->usermeta, $where)
                : $wpdb->update($wpdb->usermeta, ['meta_value' => maybe_serialize($next)], $where);
            if ($changed !== false) {
                break;
            }
        }
        wp_cache_delete($userId, 'user_meta');
        if ($changed === false) {
            error_log('[Sender Plugin] Could not persist registration email opt-in state.');
            return null;
        }
        return (bool) $changed;
    }
}
