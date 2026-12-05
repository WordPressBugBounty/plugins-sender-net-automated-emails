<?php

if (!defined('ABSPATH')) {
    exit;
}

class Sender_Network_Installer
{
    private const NETWORK_SETUP_HOOK = 'sender_install_network_tables';
    private const SITE_RETRY_HOOK = 'sender_retry_network_site_tables';
    private const NETWORK_SETUP_CURSOR = 'sender_network_setup_after_site';
    private const NETWORK_SETUP_BATCH_SIZE = 50;

    private $plugin;

    public function __construct(Sender_Automated_Emails $plugin)
    {
        $this->plugin = $plugin;
        add_action('activated_plugin', [$this, 'activate'], 10, 2);
        add_action('wp_initialize_site', [$this, 'initializeSite'], 20);
        register_deactivation_hook($plugin->senderBaseFile, [$this, 'deactivate']);
        add_filter('cron_schedules', function ($schedules) {
            $schedules[self::NETWORK_SETUP_HOOK] = ['interval' => MINUTE_IN_SECONDS, 'display' => 'Sender network setup'];
            return $schedules;
        });
        add_action(self::NETWORK_SETUP_HOOK, [$this, 'installNetworkBatch']);
        add_action(self::SITE_RETRY_HOOK, [$this, 'retrySiteTables'], 10, 3);
        if (is_main_site()) {
            add_action('init', [$this, 'scheduleNetworkSetup']);
        }
    }

    // Core has saved active_sitewide_plugins by the time activated_plugin fires.
    public function activate($plugin, $networkWide): void
    {
        if (!$networkWide || $plugin !== plugin_basename($this->plugin->senderBaseFile)) {
            return;
        }
        $siteIds = $this->networkSiteIdsAfter(0);
        if ($siteIds !== null && count($siteIds) <= self::NETWORK_SETUP_BATCH_SIZE) {
            foreach ($siteIds as $siteId) {
                $this->installTablesForBlog($siteId, get_current_network_id());
            }
            return;
        }

        switch_to_blog((int) get_network()->site_id);
        try {
            update_option(self::NETWORK_SETUP_CURSOR, 0, false);
            $this->scheduleNetworkSetup();
        } finally {
            restore_current_blog();
        }
        $this->plugin->installSiteTables();
    }

    public function initializeSite($site): void
    {
        if ($this->isNetworkActive((int) $site->network_id)) {
            $this->installTablesForBlog($site->blog_id, (int) $site->network_id);
        }
    }

    private function isNetworkActive(int $networkId): bool
    {
        $active = get_network_option($networkId, 'active_sitewide_plugins', []);
        return isset($active[plugin_basename($this->plugin->senderBaseFile)]);
    }

    public function scheduleSiteRetry(int $retryAfter): void
    {
        $site = get_site();
        if (!$site || !$this->isNetworkActive((int) $site->network_id)) {
            return;
        }
        $network = get_network($site->network_id);
        if (!$network) {
            return;
        }
        switch_to_blog((int) $network->site_id);
        try {
            // Include the failure deadline so a stale event cannot consume a newer retry.
            wp_schedule_single_event($retryAfter, self::SITE_RETRY_HOOK, [(int) $site->blog_id, $retryAfter]);
        } finally {
            restore_current_blog();
        }
    }

    public function retrySiteTables(int $siteId, int $retryAfter, bool $finalLookup = false): void
    {
        $networkId = get_current_network_id();
        if (!is_main_site() || !$this->isNetworkActive($networkId)) {
            return;
        }
        $siteChecked = $this->installTablesForBlog($siteId, $networkId, $retryAfter);
        if (!$siteChecked && !$finalLookup) {
            // Cron consumed this event before the site lookup failed. Allow one more lookup.
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, self::SITE_RETRY_HOOK, [$siteId, $retryAfter, true]);
        }
    }

    public function deactivate($networkWide): void
    {
        if (!$networkWide) {
            return;
        }
        switch_to_blog((int) get_network()->site_id);
        try {
            $this->finishNetworkSetup();
            if (function_exists('wp_unschedule_hook')) {
                wp_unschedule_hook(self::SITE_RETRY_HOOK);
            } else {
                // WordPress 4.7 and 4.8 require each event's original arguments.
                foreach (_get_cron_array() ?: [] as $timestamp => $hooks) {
                    foreach ($hooks[self::SITE_RETRY_HOOK] ?? [] as $event) {
                        wp_unschedule_event($timestamp, self::SITE_RETRY_HOOK, $event['args']);
                    }
                }
            }
        } finally {
            restore_current_blog();
        }
    }

    // Fetch one extra ID to detect another page. Site IDs stay stable when a subsite is deleted.
    private function networkSiteIdsAfter(int $after): ?array
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT blog_id FROM {$wpdb->blogs} WHERE site_id = %d AND deleted = 0 AND blog_id > %d ORDER BY blog_id LIMIT %d",
            get_current_network_id(), $after, self::NETWORK_SETUP_BATCH_SIZE + 1
        ));
        return $wpdb->last_error === '' ? $ids : null;
    }

    public function scheduleNetworkSetup(): void
    {
        $networkAdmin = is_network_admin();
        if (!$networkAdmin && get_option(self::NETWORK_SETUP_CURSOR, false) === false) {
            return;
        }
        if (wp_next_scheduled(self::NETWORK_SETUP_HOOK)) {
            return;
        }
        // An overlapping request can cache a miss after activation saves the cursor.
        if ($networkAdmin && $this->readNetworkSetupCursor() === null) {
            return;
        }
        wp_schedule_event(time() + MINUTE_IN_SECONDS, self::NETWORK_SETUP_HOOK, self::NETWORK_SETUP_HOOK);
    }

    private function readNetworkSetupCursor(): ?string
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::NETWORK_SETUP_CURSOR
        ));
    }

    private function finishNetworkSetup($expectedCursor = null): void
    {
        global $wpdb;
        if ($expectedCursor === null) {
            delete_option(self::NETWORK_SETUP_CURSOR);
        } else {
            // A worker finishing an old activation must leave a newer activation's progress intact.
            $removed = $wpdb->delete($wpdb->options, [
                'option_name' => self::NETWORK_SETUP_CURSOR,
                'option_value' => (string) $expectedCursor,
            ]);
            wp_cache_delete(self::NETWORK_SETUP_CURSOR, 'options');
            if ($removed !== 1) {
                return;
            }
        }
        wp_clear_scheduled_hook(self::NETWORK_SETUP_HOOK);
    }

    public function installNetworkBatch(): void
    {
        global $wpdb;
        if (!is_main_site()) {
            return;
        }
        // Read the durable checkpoint directly, as we do when advancing it. A failed read must leave cron armed.
        $after = $this->readNetworkSetupCursor();
        if ($wpdb->last_error !== '') {
            return;
        }
        if ($after === null) {
            wp_clear_scheduled_hook(self::NETWORK_SETUP_HOOK);
            return;
        }
        $networkId = get_current_network_id();
        $active = get_network_option($networkId, 'active_sitewide_plugins', null);
        if (!is_array($active)) {
            // WordPress can cache a failed network-option lookup as missing. Retry on the next tick.
            wp_cache_delete($networkId . ':notoptions', 'site-options');
            return;
        }
        if (!isset($active[plugin_basename($this->plugin->senderBaseFile)])) {
            $this->finishNetworkSetup($after);
            return;
        }

        $ids = $this->networkSiteIdsAfter((int) $after);
        if ($ids === null) {
            return; // The recurring event will retry the same page.
        }
        $started = microtime(true);
        foreach (array_slice($ids, 0, self::NETWORK_SETUP_BATCH_SIZE) as $siteId) {
            if (!$this->installTablesForBlog($siteId, $networkId)) {
                return; // Retry the site lookup before advancing past this site.
            }
            // A slow cron worker can overlap another worker or a deactivation. Never rewind or recreate its cursor.
            $advanced = $wpdb->update($wpdb->options, ['option_value' => (string) $siteId],
                ['option_name' => self::NETWORK_SETUP_CURSOR, 'option_value' => (string) $after]);
            wp_cache_delete(self::NETWORK_SETUP_CURSOR, 'options');
            if ($advanced !== 1) {
                return;
            }
            $after = $siteId;
            if (microtime(true) - $started >= 5) {
                return;
            }
        }
        if (count($ids) <= self::NETWORK_SETUP_BATCH_SIZE) {
            $this->finishNetworkSetup($after);
        }
    }

    private function installTablesForBlog($siteId, int $networkId, ?int $retryAfter = null): bool
    {
        global $wpdb;
        switch_to_blog($siteId);
        try {
            // switch_to_blog() accepts IDs that have since been deleted or moved to another network.
            $member = $wpdb->get_var($wpdb->prepare(
                "SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id = %d AND site_id = %d AND deleted = 0",
                $siteId, $networkId
            ));
            if ($wpdb->last_error !== '') {
                return false;
            }
            if ($member === null) {
                return true; // Confirmed absent: skip this ID and continue with the rest of the batch.
            }
            // WordPress uses the site's posts table to detect initialization. Its site row can appear first.
            $postsTable = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($wpdb->posts)));
            if ($postsTable === null) {
                // Initialization provisions a new site later. A failed lookup must leave the batch cursor in place.
                return $wpdb->last_error === '';
            }
            $pendingRetry = (int) get_option('sender_schema_retry_after');
            if ($retryAfter === null && doing_action(self::NETWORK_SETUP_HOOK)
                && $pendingRetry > time() && !Sender_Automated_Emails::schemaRetriesPaused()) {
                // A site created during activation may reach the sweep inside its first cooldown.
                $this->scheduleSiteRetry($pendingRetry);
            } elseif ($retryAfter === null) {
                $this->plugin->installSiteTables();
            } elseif ($pendingRetry === $retryAfter) {
                $this->plugin->maybeUpgradeSiteTables();
            }
            return true;
        } finally {
            restore_current_blog();
        }
    }
}
