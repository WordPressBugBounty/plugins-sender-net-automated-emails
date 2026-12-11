<?php
if (!defined('ABSPATH')) {
    exit;
}
?>
<section class="sender-registration-consent" aria-labelledby="sender-registration-consent-title">
    <h2 id="sender-registration-consent-title" class="sender-panel-title"><?php esc_html_e('Paid Memberships Pro (PMPro) registration consent', 'sender-net-automated-emails'); ?></h2>
    <p><?php esc_html_e('Sender reads the newsletter checkbox already on your PMPro form without adding a second one.', 'sender-net-automated-emails'); ?></p>
    <?php
    $requirements = [
        __('Enable store tracking', 'sender-net-automated-emails') => (bool) get_option('sender_allow_tracking'),
        __('Sync registered users with Sender', 'sender-net-automated-emails') => (bool) get_option('sender_subscribe_label'),
    ];
    ?>
    <h3><?php esc_html_e('Required settings', 'sender-net-automated-emails'); ?></h3>
    <ul class="sender-pmpro-requirements">
        <?php foreach ($requirements as $label => $enabled) { ?>
            <li>
                <span aria-hidden="true" class="dashicons <?php echo $enabled ? 'dashicons-yes' : 'dashicons-no-alt'; ?>"></span>
                <?php echo esc_html($label); ?> &mdash;
                <strong><?php echo $enabled ? esc_html__('On', 'sender-net-automated-emails') : esc_html__('Off', 'sender-net-automated-emails'); ?></strong>
            </li>
        <?php } ?>
    </ul>
    <?php if (in_array(false, $requirements, true)) { ?>
        <p class="notice notice-warning inline">
            <?php esc_html_e('PMPro newsletter signup is paused until both settings are on.', 'sender-net-automated-emails'); ?>
            <a class="sender-link" href="#sender-settings-panel"><?php esc_html_e('Settings', 'sender-net-automated-emails'); ?></a>
        </p>
    <?php } ?>
    <?php settings_errors('sender_pmpro_registration_consent'); ?>
    <div id="sender-pmpro-rows">
        <?php $index = 0; foreach ($mappings ?: [0 => ''] as $levelId => $field) { ?>
            <div class="sender-pmpro-row">
                <label class="sender-form-label">
                    <?php esc_html_e('Membership level', 'sender-net-automated-emails'); ?>
                    <select class="sender-br-5 sender-pmpro-level" name="sender_pmpro_registration_consent[rows][<?php echo (int) $index; ?>][level]">
                        <option value="0"><?php esc_html_e('Select an option', 'sender-net-automated-emails'); ?></option>
                        <?php if ($levelId && !isset($levels[$levelId])) { ?>
                            <option selected value="<?php echo esc_attr($levelId); ?>">#<?php echo esc_html($levelId); ?></option>
                        <?php } ?>
                        <?php foreach ($levels as $level) { ?>
                            <option value="<?php echo esc_attr($level->id); ?>" <?php selected($levelId, $level->id); ?>><?php echo esc_html($level->name . ' (#' . $level->id . ')'); ?></option>
                        <?php } ?>
                    </select>
                </label>
                <label class="sender-form-label">
                    <?php esc_html_e('Checkbox field name', 'sender-net-automated-emails'); ?>
                    <input type="text" class="sender-input sender-text-input sender-br-5" aria-describedby="sender-pmpro-field-help"
                           maxlength="128" dir="ltr" placeholder="email_consent" value="<?php echo esc_attr($field); ?>"
                           name="sender_pmpro_registration_consent[rows][<?php echo (int) $index; ?>][field]">
                </label>
                <button type="button" class="button-link sender-pmpro-remove"><?php esc_html_e('Remove', 'sender-net-automated-emails'); ?></button>
            </div>
        <?php ++$index; } ?>
    </div>
    <input type="hidden" name="sender_pmpro_registration_consent[complete]" value="1">
    <button type="button" id="sender-pmpro-add" class="sender-secondary-button sender-br-5"><?php esc_html_e('Add another level', 'sender-net-automated-emails'); ?></button>
    <p id="sender-pmpro-field-help"><?php esc_html_e('Enter the checkbox’s HTML name, for example email_consent. Your site developer can help you find it.', 'sender-net-automated-emails'); ?></p>
    <p><?php esc_html_e('When PMPro creates the account and confirms membership in the same request, a checked value of 1 or on opts the new member into newsletter emails. A missing or unchecked box leaves consent unchanged.', 'sender-net-automated-emails'); ?></p>
    <p><?php esc_html_e('If the checkbox is required, its label should clearly say that members are signing up for the newsletter.', 'sender-net-automated-emails'); ?></p>
</section>

<script>
    (function () {
        const rows = document.getElementById('sender-pmpro-rows');
        const add = document.getElementById('sender-pmpro-add');
        let nextIndex = rows.children.length;

        add.addEventListener('click', function () {
            const row = rows.firstElementChild.cloneNode(true);
            row.querySelectorAll('select, input').forEach(function (control) {
                control.name = control.name.replace(/\[\d+\]/, '[' + nextIndex + ']');
            });
            nextIndex++;
            row.querySelector('select').value = '0';
            row.querySelector('input').value = '';
            rows.appendChild(row);
            row.querySelector('select').focus();
        });
        rows.addEventListener('click', function (event) {
            if (!event.target.classList.contains('sender-pmpro-remove')) {
                return;
            }
            const row = event.target.closest('.sender-pmpro-row');
            if (rows.children.length === 1) {
                row.querySelector('select').value = '0';
                row.querySelector('input').value = '';
                row.querySelector('select').focus();
            } else {
                row.remove();
                add.focus();
            }
        });
    }());
</script>
