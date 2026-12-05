<?php

if (!defined('ABSPATH')) {
    exit;
}

class Sender_Repository
{
    // Intentionally survives uninstall: Sender may still retain carts with these IDs.
    const NEXT_CART_ID_OPTION = 'sender_next_cart_id';

    public function rememberNextCartId()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'sender_automated_emails_carts';
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($wpdb->last_error !== '') {
            return false;
        }
        if (!$exists) {
            return true;
        }
        // SHOW TABLE STATUS can return a cached counter on MySQL 8.
        $definition = $wpdb->get_row("SHOW CREATE TABLE `{$table}`", ARRAY_N);
        if (!$definition || strpos($definition[1], 'AUTO_INCREMENT') === false) {
            return false;
        }
        $next = preg_match('/\bAUTO_INCREMENT=(\d+)/', $definition[1], $matches) ? (int) $matches[1] : 1;
        $saved = $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')
             ON DUPLICATE KEY UPDATE option_value = GREATEST(CAST(option_value AS UNSIGNED), CAST(VALUES(option_value) AS UNSIGNED)), autoload = 'no'",
            self::NEXT_CART_ID_OPTION, (string) $next
        ));
        wp_cache_delete(self::NEXT_CART_ID_OPTION, 'options');
        wp_cache_delete('notoptions', 'options');
        return $saved !== false;
    }

    // Original single-site installer, including cleanup of obsolete columns.
    public function senderCreateTables()
    {
        global $wpdb;
        if (!$this->ensureSiteTables()) {
            return false;
        }

        $carts = $wpdb->prefix . 'sender_automated_emails_carts';
        foreach (['user_type', 'session'] as $column) {
            if (Sender_Helper::columnExists($carts, $column)) {
                $wpdb->query("ALTER TABLE $carts DROP COLUMN $column");
            }
        }
        $users = $wpdb->prefix . 'sender_automated_emails_users';
        if (Sender_Helper::columnExists($users, 'visitor_id')) {
            $wpdb->query("ALTER TABLE $users DROP COLUMN visitor_id");
        }
        return true;
    }

    public function ensureSiteTables()
    {
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

        global $wpdb;

        $wcap_collate = '';

        if ($wpdb->has_cap('collation')) {
            $wcap_collate = $wpdb->get_charset_collate();
        }

        $sender_carts = $wpdb->prefix . 'sender_automated_emails_carts';
        $nextCartId = max(1, (int) get_option(self::NEXT_CART_ID_OPTION, 1));

        $cartsSql = "CREATE TABLE IF NOT EXISTS $sender_carts (
                             `id` int(11) NOT NULL AUTO_INCREMENT,
                             `user_id` int(11) NOT NULL,
                             `cart_data` text COLLATE utf8_unicode_ci NOT NULL,
                             `cart_recovered` int(11) NOT NULL,
                             `cart_status` int(11) NOT NULL,
                             `created` int(11) NOT NULL,
                             `updated` int(11) NOT NULL,
                             PRIMARY KEY (`id`)
                             ) $wcap_collate AUTO_INCREMENT=$nextCartId";

        if ($wpdb->query($cartsSql) === false) {
            return false;
        }

        // A new users table could reuse owner IDs still referenced by surviving carts.
        if ($this->needsCartOwnerRestore() !== false) {
            return false;
        }

        $sender_users = $wpdb->prefix . "sender_automated_emails_users";
        $usersSql = "CREATE TABLE IF NOT EXISTS $sender_users (
            `id` int(15) NOT NULL AUTO_INCREMENT,
            `first_name` text,
            `last_name` text,
            `email` text,
            `created` int(11) NOT NULL,
            `updated` int(11) NOT NULL,
            `wp_user_id` int(11),
            `sender_newsletter` TINYINT(1),
            `sender_subscriber_id` varchar(50),
            PRIMARY KEY (`id`)
            ) $wcap_collate";

        if ($wpdb->query($usersSql) === false) {
            return false;
        }

        return $this->ensureUserColumns();
    }

    /** Null means setup could not verify whether creating the users table is safe. */
    public function needsCartOwnerRestore(): ?bool
    {
        global $wpdb;
        $users = $wpdb->prefix . 'sender_automated_emails_users';
        $carts = $wpdb->prefix . 'sender_automated_emails_carts';
        $table = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($users)));
        if ($wpdb->last_error !== '') {
            return null;
        }
        if ($table !== null) {
            return false;
        }

        // The settings warning can also be displayed when creation of the carts table failed.
        $previous = $wpdb->suppress_errors();
        try {
            $hasOwners = $wpdb->get_var("SELECT EXISTS(SELECT 1 FROM `$carts` WHERE user_id > 0)");
            if ($wpdb->last_error !== '' || $hasOwners === null) {
                return null;
            }
            return (bool) $hasOwners;
        } finally {
            $wpdb->suppress_errors($previous);
        }
    }

    public function upgradeSiteTables()
    {
        global $wpdb;
        // Activation can be skipped. Only create tables if one is missing.
        $count = $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN (%s, %s)',
            $wpdb->prefix . 'sender_automated_emails_carts',
            $wpdb->prefix . 'sender_automated_emails_users'
        ));
        return (int) $count === 2 ? $this->ensureUserColumns() : $this->ensureSiteTables();
    }

    public function addSenderSubscriberId()
    {
        return $this->ensureUserColumn('sender_subscriber_id', 'VARCHAR(50)');
    }

    private function ensureUserColumns()
    {
        return $this->ensureUserColumn('wp_user_id', 'int(11)')
            && $this->ensureUserColumn('sender_newsletter', 'TINYINT(1)')
            && $this->addSenderSubscriberId();
    }

    private function ensureUserColumn($column, $type)
    {
        global $wpdb;

        $table = $wpdb->prefix . "sender_automated_emails_users";

        if (!Sender_Helper::columnExists($table, $column)) {
            $wpdb->query("ALTER TABLE $table ADD COLUMN $column $type");
            return Sender_Helper::columnExists($table, $column);
        }

        return true;
    }
}
