<?php

if (!defined('ABSPATH')) {
    exit;
}

// WooCommerce expires these rows alongside its own sessions. A replacement gets a
// new session_id, even when two requests queue the same choice in the same second.
class Sender_Profile_Sync
{
    private static function sessionTable(): ?string
    {
        global $wpdb;
        static $available = [];
        $table = $wpdb->prefix . 'woocommerce_sessions';
        // WooCommerce can be active before its tables exist on this site.
        if (!isset($available[$table])) {
            $available[$table] = $wpdb->get_var($wpdb->prepare(
                'SHOW TABLES LIKE %s', $wpdb->esc_like($table)
            )) !== null;
        }
        return $available[$table] ? $table : null;
    }

    public static function checkout($userId): void
    {
        self::queue('snd-cart-' . (int) $userId, null, 5 * MINUTE_IN_SECONDS, true);
    }

    public static function registration($userId, ?bool $choice, bool $replace = false): void
    {
        self::queue('snd-reg-' . (int) $userId, $choice, 15, $replace || $choice !== null);
    }

    private static function queue(string $key, ?bool $choice, int $ttl, bool $replace): void
    {
        global $wpdb;
        $table = self::sessionTable();
        if ($table === null) {
            return;
        }
        $row = ['session_key' => $key, 'session_value' => wp_json_encode(['newsletter' => $choice]),
            'session_expiry' => time() + $ttl];
        if ($replace) {
            $wpdb->replace($table, $row);
            return;
        }

        // An ordinary login may refresh an expired marker, but cannot overwrite a live choice.
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE session_key = %s AND session_expiry <= %d", $key, time()));
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (session_key, session_value, session_expiry) VALUES (%s, %s, %d)
             ON DUPLICATE KEY UPDATE session_key = VALUES(session_key)",
            $key, $row['session_value'], $row['session_expiry']
        ));
    }

    public static function clearRegistration($userId): void
    {
        global $wpdb;
        $table = self::sessionTable();
        if ($table !== null) {
            $wpdb->delete($table, ['session_key' => 'snd-reg-' . (int) $userId]);
        }
    }

    public static function claim($userId): ?array
    {
        global $wpdb;
        $table = self::sessionTable();
        if ($table === null) {
            return null;
        }
        $registration = 'snd-reg-' . (int) $userId;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT session_id, session_value FROM {$table}
             WHERE session_key IN (%s, %s) AND session_expiry > %d
             ORDER BY (session_key = %s) DESC",
            $registration, 'snd-cart-' . (int) $userId, time(), $registration
        ));
        if (!$rows) {
            return null;
        }

        // Consume both observed rows in one statement, only while the row supplying
        // the payload still exists. A replaced choice and any newer refresh survive.
        $first = (int) $rows[0]->session_id;
        $last = (int) end($rows)->session_id;
        $claimed = $wpdb->query($wpdb->prepare(
            "DELETE marker FROM {$table} AS marker JOIN {$table} AS observed
             ON observed.session_id = %d AND observed.session_expiry > %d
             WHERE marker.session_id IN (%d, %d)",
            $first, time(), $first, $last
        ));
        return $claimed ? json_decode($rows[0]->session_value, true) : null;
    }
}
