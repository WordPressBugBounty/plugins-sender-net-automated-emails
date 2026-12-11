<?php

if (!defined('ABSPATH')) {
    exit;
}

class Sender_PMPro
{
    const CONSENT_OPTION = 'sender_pmpro_registration_consent';

    private $sender;
    private $newRegistrationUserId;

    public function __construct(Sender_Automated_Emails $sender)
    {
        $this->sender = $sender;
        add_action('user_register', [$this, 'rememberNewUser']);
        add_action('pmpro_after_checkout', [$this, 'afterCheckout'], 20, 2);
    }

    public function rememberNewUser($userId): void
    {
        $this->newRegistrationUserId = (int) $userId;
    }

    public function afterCheckout($userId, $order): void
    {
        if (!$this->newRegistrationUserId || $this->newRegistrationUserId !== (int) $userId
            || (int) ($order->user_id ?? 0) !== (int) $userId
            || Sender_Helper::submittedNewsletterConsent() !== null) {
            return;
        }

        $field = self::mappings()[(int) ($order->membership_id ?? 0)] ?? null;
        if (!is_string($field) || $field === ''
            || !in_array($_POST[$field] ?? null, ['1', 'on'], true)) {
            return;
        }

        $this->sender->queueRegistrationSync($userId, true);
    }

    private static function mappings(): array
    {
        $saved = get_option(self::CONSENT_OPTION, []);
        if (!is_array($saved)) {
            return [];
        }
        // Earlier versions stored a single level and field.
        if (isset($saved['level'], $saved['field'])) {
            return [(int) $saved['level'] => $saved['field']];
        }
        return $saved;
    }

    public static function saveMapping($mapping): void
    {
        if (!function_exists('pmpro_getAllLevels') || !is_array($mapping)) {
            return;
        }
        if (array_key_exists('level', $mapping)) {
            // The old form can only display one mapping.
            if (count(self::mappings()) > 1) {
                add_settings_error(self::CONSENT_OPTION, 'outdated_mapping_form',
                    __('Multiple membership levels are configured. Reload this page before editing their checkbox mappings.', 'sender-net-automated-emails'));
                return;
            }
            if (in_array($mapping['level'], [0, '0'], true)) {
                update_option(self::CONSENT_OPTION, []);
                return;
            }
            $rows = [$mapping];
        } elseif (($mapping['complete'] ?? '') === '1' && isset($mapping['rows']) && is_array($mapping['rows'])) {
            $rows = $mapping['rows'];
        } else {
            return;
        }

        $levels = pmpro_getAllLevels();
        $mappings = [];
        foreach ($rows as $row) {
            $level = $row['level'] ?? null;
            $field = $row['field'] ?? null;
            if ($level === '0' && $field === '') {
                continue;
            }
            if ((!is_int($level) && !is_string($level)) || !ctype_digit((string) $level)
                || !isset($levels[(int) $level]) || !is_string($field)
                || !preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,127}$/D', $field)) {
                add_settings_error(self::CONSENT_OPTION, 'invalid_mapping',
                    __('Choose an available membership level and enter a valid checkbox field name.', 'sender-net-automated-emails'));
                return;
            }
            if (isset($mappings[(int) $level])) {
                add_settings_error(self::CONSENT_OPTION, 'duplicate_level',
                    __('Choose each membership level only once.', 'sender-net-automated-emails'));
                return;
            }
            $mappings[(int) $level] = $field;
        }
        update_option(self::CONSENT_OPTION, $mappings);
    }

    public static function renderSettings(): void
    {
        if (function_exists('pmpro_getAllLevels')) {
            $levels = pmpro_getAllLevels();
            $mappings = self::mappings();
            require __DIR__ . '/../../templates/registration-consent.php';
        }
    }
}
