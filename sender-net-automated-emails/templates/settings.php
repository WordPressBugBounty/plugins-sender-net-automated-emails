<?php
    $groups = (array)get_option('sender_groups_data') ?: [];
    $mapping = (array)get_option('sender_role_group_map') ?: [];
    $mappingOn = (bool)get_option('sender_enable_role_group_mapping');
    $roles = get_editable_roles();
    $logDownloadUrl = wp_nonce_url(admin_url('admin-post.php?action=sender_sync_log'), 'sender_sync_log');
    $debugDownloadUrl = wp_nonce_url(admin_url('admin-post.php?action=sender_support_download'), 'sender_support_download');
    $syncState = Sender_Helper::getSyncState();
    $trackingEnabled = (bool) get_option('sender_allow_tracking');
    $cartUpdate = class_exists('Sender_Cart_Recovery_Sync') ? Sender_Cart_Recovery_Sync::getStatus()
        : ['status' => 'paused', 'done' => false, 'can_resume' => false, 'sent' => 0];
    $cartUpdateMessages = [
        'running' => __('A one-time store update is running in the background.', 'sender-net-automated-emails'),
        'attention' => __('The store update has not finished. You can resume it below.', 'sender-net-automated-emails'),
        'completed' => __('Cart link check completed.', 'sender-net-automated-emails'),
        'empty' => __('No saved cart updates needed.', 'sender-net-automated-emails'),
        'paused' => __('Connect your store to continue this update.', 'sender-net-automated-emails'),
        'failed' => __('Could not resume the update. Please try again.', 'sender-net-automated-emails'),
        'sent' => __('Cart updates sent: %s', 'sender-net-automated-emails'),
    ];
    $syncFailed = $syncState['status'] === 'failed';
    $syncCancelMessage = $syncState['status'] === 'cancelling'
        ? __('Cancelling sync. Waiting for the worker to stop before another sync can start.', 'sender-net-automated-emails')
        : ($syncState['status'] === 'cancelled' ? __('Sync cancelled. Data already sent to Sender has been kept.', 'sender-net-automated-emails') : '');
    $syncMessages = [
        'tracking_disabled' => __('Turn on store tracking in Settings to sync customers and orders.', 'sender-net-automated-emails'),
        'queued' => __('Sync is queued and waiting to start.', 'sender-net-automated-emails'),
        'starting' => __('Preparing your shop data for sync.', 'sender-net-automated-emails'),
        'customers' => __('Syncing customers with Sender.', 'sender-net-automated-emails'),
        'orders' => __('Syncing orders with Sender.', 'sender-net-automated-emails'),
        'failed' => __('Sync stopped before completion. Check the sync log and try again.', 'sender-net-automated-emails'),
        'completed' => __('Sync completed successfully.', 'sender-net-automated-emails'),
        'unknown' => __('Sync completion could not be confirmed.', 'sender-net-automated-emails'),
        'cancelling' => __('Cancelling sync. Waiting for the worker to stop before another sync can start.', 'sender-net-automated-emails'),
        'cancelled' => __('Sync cancelled. Data already sent to Sender has been kept.', 'sender-net-automated-emails'),
        'cancelFailed' => __('Could not request cancellation. Please try again.', 'sender-net-automated-emails'),
    ];
    $syncNoticeMessages = [
        'queued' => __('Sync is queued.', 'sender-net-automated-emails'),
        'running' => __('Sync is in progress.', 'sender-net-automated-emails'),
        'cancelling' => __('Sync is being cancelled.', 'sender-net-automated-emails'),
        'cancelled' => __('Sync was cancelled.', 'sender-net-automated-emails'),
        'failed' => __('Sync needs attention.', 'sender-net-automated-emails'),
        'completed' => __('Sync completed successfully.', 'sender-net-automated-emails'),
        'unknown' => __('Sync needs attention.', 'sender-net-automated-emails'),
    ];
?>

<link rel="preconnect" href="https://fonts.gstatic.com">
<link href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;500;700&display=swap" rel="stylesheet">
<div class="sender-container <?php if (!$apiKey || get_option('sender_account_disconnected')) {
    echo 'sender-single-column sender-d-flex';
} ?>">
    <div class="sender-flex-column">
        <?php if ((int) get_option('sender_schema_retry_after') > 0) : ?>
            <div class="notice notice-warning" id="sender-database-setup-notice">
                <p><?php echo esc_html(Sender_Templates_Loader::databaseSetupWarning()); ?></p>
            </div>
        <?php endif; ?>
        <?php if ($wooEnabled && $trackingEnabled && (Sender_Helper::isSyncRunning() || $syncFailed || $syncCancelMessage)) : ?>
            <div id="sender-sync-notice" class="notice <?php echo $syncFailed ? 'notice-error' : ($syncState['status'] === 'cancelled' ? 'notice-warning' : 'notice-info'); ?> is-dismissible">
                <p>
                    <strong class="sender-sync-notice-text"><?php echo esc_html($syncNoticeMessages[$syncState['status']] ?? $syncNoticeMessages['unknown']); ?></strong>
                    <a href="#sender-sync-panel"><?php esc_html_e('View sync status', 'sender-net-automated-emails'); ?></a>
                </p>
            </div>
        <?php endif; ?>

        <?php if (!$apiKey || get_option('sender_account_disconnected')) { ?>
            <form method="post" action=''
                  class="sender-box sender-br-5 sender-api-key sender-d-flex sender-flex-dir-column"
                  novalidate="novalidate">
                <div class="sender-login-image">
                    <img src="<?php echo plugin_dir_url(dirname(__FILE__)) . 'assets/images/logo.svg'; ?>"
                         class="sender-logo" alt="<?php esc_attr_e('Sender logo', 'sender-net-automated-emails'); ?>">
                </div>

                <div class="sender-flex-center-column sender-h-100 sender-d-flex sender-flex-dir-column">

                    <div class="sender-d-flex">
                        <label for="sender_api_key" class="sender-label sender-form-label">
                            <?php _e('Enter your API key', 'sender-net-automated-emails'); ?>
                        </label>
                    </div>
                    <input name="sender_api_key" type="text" id="sender_api_key"
                           placeholder="<?php esc_attr_e('Paste your API key here', 'sender-net-automated-emails'); ?>"
                           class="sender-input sender-text-input sender-mb-20 sender-br-5">
                    <input type="submit" name="submit" id="submit"
                           class="sender-cta-button sender-large sender-mb-20 sender-br-5"
                           value="<?php _e('Begin', 'sender-net-automated-emails'); ?>">

                    <?php wp_nonce_field('sender_admin_referer'); ?>

                    <div class="sender-api-text">
                        <?php _e('Click here', 'sender-net-automated-emails'); ?>
                        <a href="https://app.sender.net/settings/tokens" target="_blank" class="sender-link">
                            <?php _e('if you are not sure where to find it', 'sender-net-automated-emails'); ?>
                        </a>
                    </div>

                </div>
            </form>

        <?php } else { ?>
        <div class="sender-settings-layout sender-d-flex sender-flex-dir-column">
            <div class="sender-account-card sender-box sender-br-5">
                <div>
                    <div>
                        <img src="<?php echo plugin_dir_url(dirname(__FILE__)) . 'assets/images/logo.svg'; ?>"
                             class="sender-logo sender-small" alt="<?php esc_attr_e('Sender logo', 'sender-net-automated-emails'); ?>">
                    </div>

                </div>

                <div class="sender-logout sender-d-flex sender-justified-between">
                    <div class="sender-status-display sender-d-flex sender-mb-20 sender-p-relative">
                        <div class="sender-green-checkbox">
                            <span class="sender-checkbox-tick"></span>
                        </div>
                        <div class="sender-status-text sender-p-relative sender-default-text">
                            <?php
                            esc_html_e('Connected account', 'sender-net-automated-emails');
                            echo '<br><strong>' . esc_html(get_option('sender_account_title')) . '</strong>';
                            ?>
                        </div>
                    </div>

                    <div id="foobar" class="sender-btn-wrap sender-d-flex">
                        <div>
                            <input type="button" name="submit" id="sender-confirmation"
                                   class="sender-cta-button sender-medium sender-br-5"
                                   value="<?php esc_attr_e('Change user', 'sender-net-automated-emails'); ?>">
                        </div>
                        <div id="sender-modal-wrapper" class="sender-container" style="display: none">
                            <div id="sender-modal-confirmation">
                                <div id="sender-modal-header">
                                    <h3 class="sender-header"><?php _e("Confirm Delete", "sender-net-automated-emails"); ?></h3>
                                    <span class="sender-modal-action" id="sender-modal-close">x</span>
                                </div>
                                <div id="sender-modal-content"
                                     class="sender-label sender-select-label sender-form-label">
                                    <p><?php _e("This will disconnect the store from your Sender account.", "sender-net-automated-emails"); ?></p>
                                    <form id="sender-modal-form" method="post" action="">
                                        <div style="margin: 15px 0 25px;">
                                            <label class="sender-label" for="delete-subscribers-checkbox">
                                                <input class="sender-checkbox" type="checkbox"
                                                       id="delete-subscribers-checkbox" name="delete-subscribers">
                                                <span class="sender-visible-checkbox sender-visible-checkbox-modal"
                                                      style="background-image: url(<?php echo plugin_dir_url(dirname(__FILE__)) . 'assets/images/white_check.png'; ?>)">
                                                </span>
                                                <span><?php _e("Delete subscribers associated with this store", "sender-net-automated-emails"); ?></span>
                                            </label>
                                        </div>
                                        <div id="sender-modal-buttons">
                                            <button id="no-disconnected"
                                                    class="sender-cta-button sender-medium sender-br-5 sender-modal-action-btn sender-modal-action"><?php _e("No", "sender-net-automated-emails"); ?></button>
                                            <input name="sender_account_disconnected" type="hidden"
                                                   id="sender_account_disconnected" value="true">
                                            <input type="submit" name="submit"
                                                   class="sender-cta-button sender-medium sender-br-5 sender-modal-action-btn"
                                                   value="<?php _e("Yes", "sender-net-automated-emails"); ?>">
                                        </div>
                                        <?php wp_nonce_field('sender_admin_referer'); ?>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div id="sender-store-tools" class="sender-store-tools sender-box sender-br-5<?php echo $wooEnabled ? '' : ' sender-forms-standalone'; ?>">
                <div class="sender-tools-tabs" role="tablist" aria-label="<?php esc_attr_e('Sender settings', 'sender-net-automated-emails'); ?>">
                    <?php if ($wooEnabled) { ?>
                        <button type="button" id="sender-tab-settings" class="sender-tools-tab" role="tab" aria-selected="true" aria-controls="sender-settings-panel" tabindex="0"><?php esc_html_e('Settings', 'sender-net-automated-emails'); ?></button>
                        <button type="button" id="sender-tab-sync" class="sender-tools-tab" role="tab" aria-selected="false" aria-controls="sender-sync-panel" tabindex="-1"><?php esc_html_e('Sync', 'sender-net-automated-emails'); ?></button>
                    <?php } ?>
                    <button type="button" id="sender-tab-forms" class="sender-tools-tab" role="tab" aria-selected="<?php echo $wooEnabled ? 'false' : 'true'; ?>" aria-controls="sender-forms-panel" tabindex="<?php echo $wooEnabled ? '-1' : '0'; ?>"><?php esc_html_e('Forms', 'sender-net-automated-emails'); ?></button>
                    <button type="button" id="sender-tab-privacy" class="sender-tools-tab" role="tab" aria-selected="false" aria-controls="sender-privacy-panel" tabindex="-1"><?php esc_html_e('Advanced', 'sender-net-automated-emails'); ?></button>
                    <?php if ($wooEnabled) { ?>
                        <button type="button" id="sender-tab-debug" class="sender-tools-tab" role="tab" aria-selected="false" aria-controls="sender-debug-panel" tabindex="-1"><?php esc_html_e('Support', 'sender-net-automated-emails'); ?></button>
                    <?php } ?>
                </div>
                <?php if ($wooEnabled) { ?>
                    <form method="post" action="" id="sender-form-settings">
                        <div id="sender-settings-panel" class="sender-tools-panel" role="tabpanel" aria-labelledby="sender-tab-settings">
                            <h2 class="sender-panel-title"><?php esc_html_e('Store settings', 'sender-net-automated-emails'); ?></h2>
                            <div class="sender-preferences-grid">
                            <section id="sender-tracking-settings" class="sender-preferences-section" aria-labelledby="sender-tracking-title">
                            <h3 id="sender-tracking-title"><?php esc_html_e('Tracking and groups', 'sender-net-automated-emails'); ?></h3>
                            <!-- Enable tracking -->
                            <div class="sender-options sender-d-flex sender-flex-dir-column">
                                <div class="sender-option sender-d-flex sender-p-relative sender-mb-20">
                                    <input type="hidden" name="sender_allow_tracking" value="0">

                                    <label class="sender-label sender-checkbox-label sender-p-relative">
                                        <input class="sender-checkbox"
                                               type="checkbox"
                                               id="sender_allow_tracking"
                                               aria-describedby="sender-store-tracking-help"
                                               name="sender_allow_tracking"
                                               value="1"
                                                <?php checked(get_option('sender_allow_tracking'), 1); ?>>
                                        <span class="sender-visible-checkbox"
                                              style="background-image: url(<?php echo plugin_dir_url(dirname(__FILE__)) . 'assets/images/white_check.png'; ?>)"></span>
                                        <span><?php _e('Enable store tracking', 'sender-net-automated-emails'); ?></span>
                                    </label>
                                </div>

                                <p id="sender-store-tracking-help" class="sender-note sender-mb-20 sender-ml-10">
                                    <strong><?php esc_html_e('Tip:', 'sender-net-automated-emails'); ?></strong>
                                    <?php esc_html_e('Enabling store tracking lets Sender follow cart activity and checkout progress in WooCommerce. When Sender can identify a shopper, it automatically updates their cart and customer profile as they shop.', 'sender-net-automated-emails'); ?>
                                </p>

                                <!-- Purchase group -->
                                <div class="sender-option sender-mb-20">
                                    <div class="">
                                        <label class="sender-label sender-select-label sender-form-label"
                                               for="sender_customers_list"><?php _e("Save Customers who made a purchase to:", 'sender-net-automated-emails') ?>
                                        </label>
                                        <div class="sender-select-wrap sender-p-relative">
                                            <select form="sender-form-settings"
                                                    class="sender-woo-lists sender-br-5 select2-custom"
                                                    name="sender_customers_list" <?php if (!get_option('sender_allow_tracking')) {
                                                echo 'disabled';
                                            } ?> id="sender_customers_list"
                                                    value="<?= get_option('sender_customers_list') ?>">
                                                <option value="0"><?php _e("Select a list", 'sender-net-automated-emails') ?></option>
                                                <?php foreach ($groups as $groupId => $groupTitle): ?>
                                                    <option <?= get_option('sender_customers_list') == $groupId ? 'selected' : '' ?>
                                                            value="<?= $groupId ?>"><?= $groupTitle ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>
                                </div>

                                <!-- Registration group -->
                                <div id="sender-registration-list-wrap" class="sender-option sender-mb-20">
                                    <label class="sender-label sender-select-label sender-form-label"
                                           for="sender_registration_list"><?php _e("Save New registrations to:", 'sender-net-automated-emails'); ?>
                                    </label>
                                    <div class="sender-select-wrap sender-p-relative">
                                        <select form="sender-form-settings"
                                                name="sender_registration_list"
                                                class="sender-woo-lists sender-br-5 select2-custom"
                                                id="sender_registration_list"
                                                value="<?= get_option('sender_registration_list') ?>">
                                            <option value="0"><?php _e("Select a list", 'sender-net-automated-emails'); ?></option>
                                            <?php foreach ($groups as $groupId => $groupTitle): ?>
                                                <option <?= get_option('sender_registration_list') == $groupId ? 'selected' : '' ?>
                                                        value="<?= $groupId ?>"><?= $groupTitle ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <!-- Registration role => group -->
                                <div class="sender-option sender-d-flex sender-p-relative sender-mb-20 sender-mt-20">
                                    <input type="hidden" value="0" name="sender_enable_role_group_mapping">
                                    <label id="sender-role-group-toggle-label" for="sender_enable_role_group_mapping"
                                           class="sender-label sender-checkbox-label sender-p-relative">
                                        <input class="sender-checkbox" type="checkbox" id="sender_enable_role_group_mapping"
                                               name="sender_enable_role_group_mapping"
                                               value="1" <?php checked($mappingOn); ?>>
                                        <span class="sender-visible-checkbox"
                                              style="background-image: url(<?php echo plugin_dir_url(dirname(__FILE__)) . 'assets/images/white_check.png'; ?>)">
            </span>
                                        <span><?php _e('Assign registration group by user role', 'sender-net-automated-emails'); ?></span>
                                    </label>
                                </div>

                                <!-- Guidance note -->
                                <div class="sender-note sender-mb-20 sender-ml-10" style="font-size: 13px; line-height: 1.7; color: #555;">
                                    <strong><?php _e('Tip:', 'sender-net-automated-emails'); ?></strong>
                                    <?php _e('WordPress includes built-in roles like <em>Administrator</em>, <em>Editor</em>, and <em>Subscriber</em>.', 'sender-net-automated-emails'); ?>
                                    <?php _e('WooCommerce adds roles such as <em>Customer</em> and <em>Shop Manager</em>.', 'sender-net-automated-emails'); ?><br>
                                    <div style="margin-top: 8px;">
                                        <?php _e('When this option is enabled, new users will automatically be assigned to a Sender group based on their role.', 'sender-net-automated-emails'); ?>
                                    </div>
                                    <div style="margin-top: 8px;">
                                        <?php _e('These role-to-group mappings will also be used when exporting your store data to the Sender application.', 'sender-net-automated-emails'); ?>
                                    </div>
                                    <div style="margin-top: 8px; color: #666;">
                                        <?php _e('Note: Enabling role-based group mapping will disable the "Save New registrations to" option, since both options cannot be active at the same time.', 'sender-net-automated-emails'); ?>
                                    </div>
                                </div>


                                <div id="sender-role-group-repeater-wrap" class="sender-wide-control">
                                    <!-- Table-like header -->
                                    <div class="sender-role-group-header sender-d-flex sender-mb-20 sender-bold-text">
                                        <div style="width:45%;"><?php _e('User Role', 'sender-net-automated-emails'); ?></div>
                                        <div style="width:45%;"><?php _e('Sender Group', 'sender-net-automated-emails'); ?></div>
                                        <div style="width:10%;"></div>
                                    </div>

                                    <div id="sender-role-group-repeater">
                                        <?php
                                        $roles = get_editable_roles();
                                        $mapping = (array)get_option('sender_role_group_map') ?: [];

                                        if (!empty($mapping)):
                                            foreach ($mapping as $roleSlug => $groupId):
                                                ?>
                                                <div class="sender-role-group-row sender-d-flex sender-mb-20 sender-align-center">
                                                    <select name="sender_role_group_map_roles[]" class="sender-br-5 select2-custom sender-role-select" style="width:45%">
                                                        <option value="0"><?php _e('Select role', 'sender-net-automated-emails'); ?></option>
                                                        <?php foreach ($roles as $slug => $info): ?>
                                                            <option value="<?php echo esc_attr($slug); ?>" <?php selected($roleSlug, $slug); ?>>
                                                                <?php echo esc_html(translate_user_role($info['name'])); ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>

                                                    <select name="sender_role_group_map_groups[]" class="sender-br-5 select2-custom sender-group-select" style="width:45%">
                                                        <option value="0"><?php _e('Select group', 'sender-net-automated-emails'); ?></option>
                                                        <?php foreach ($groups as $groupIdKey => $groupTitle): ?>
                                                            <option value="<?php echo esc_attr($groupIdKey); ?>" <?php selected($groupId, $groupIdKey); ?>>
                                                                <?php echo esc_html($groupTitle); ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>

                                                    <button type="button" class="sender-remove-role-group sender-cta-button sender-small sender-br-5">
                                                        <?php _e('Remove', 'sender-net-automated-emails'); ?>
                                                    </button>
                                                </div>
                                            <?php
                                            endforeach;
                                        endif;
                                        ?>
                                        <p id="sender-role-group-empty" class="sender-note" <?php echo !empty($mapping) ? 'hidden' : ''; ?>>
                                            <?php esc_html_e('No role mappings.', 'sender-net-automated-emails'); ?>
                                        </p>
                                    </div>

                                    <button type="button" id="sender-add-role-group" aria-describedby="sender-role-group-help" class="sender-secondary-button sender-medium sender-br-5 sender-mt-20">
                                        <?php _e('Add Role Mapping', 'sender-net-automated-emails'); ?>
                                    </button>
                                    <p id="sender-role-group-help" class="sender-role-group-help" role="status" hidden>
                                        <?php esc_html_e('To add role mappings, enable “Assign registration group by user role” above.', 'sender-net-automated-emails'); ?>
                                    </p>
                                </div>
                            </div>

                            </section>
                            <section id="sender-newsletter-settings" class="sender-preferences-section" aria-labelledby="sender-newsletter-title">
                            <h3 id="sender-newsletter-title"><?php esc_html_e('Newsletter preferences', 'sender-net-automated-emails'); ?></h3>
                            <p><strong><?php _e('Requires store tracking.', 'sender-net-automated-emails') ?></strong></p>
                            <div class="sender-options sender-d-flex sender-flex-dir-column">

                            <div class="sender-option sender-d-flex sender-p-relative sender-mb-20">
                                <input type="hidden" value="0" name="sender_subscribe_label">
                                <label for="sender_subscribe_label"
                                       class="sender-label sender-checkbox-label sender-p-relative">
                                    <input class="sender-checkbox sender-label-subscribe" type="checkbox"
                                           id="sender_subscribe_label"
                                           value="1" name="sender_subscribe_label"
                                            <?php if (get_option('sender_subscribe_label')) {
                                                echo 'checked';
                                            } ?>>
                                    <span class="sender-visible-checkbox"
                                          style="background-image: url(<?php echo plugin_dir_url(dirname(__FILE__)) . 'assets/images/white_check.png'; ?>)"></span>
                                    <span><?php _e('Sync registered users with Sender', 'sender-net-automated-emails'); ?></span>
                                </label>
                            </div>

                            <!-- Guidance note for auto-subscribe -->
                            <div class="sender-note sender-mb-20 sender-ml-10" style="font-size: 13px; line-height: 1.7; color: #555;">
                                <strong><?php _e('Tip:', 'sender-net-automated-emails'); ?></strong>
                                <?php _e('Sender can sync contacts to your selected group when they register or log in, including through third-party forms.', 'sender-net-automated-emails'); ?>
                                <div style="margin-top: 8px;">
                                    <?php _e('Turning this on also shows Sender’s newsletter checkbox on WooCommerce checkout, registration, and account details forms.', 'sender-net-automated-emails'); ?>
                                </div>
                                <div style="margin-top: 8px;">
                                    <?php _e('Turning this off stops registration and login sync. Cart tracking can still add contacts for transactional email.', 'sender-net-automated-emails'); ?>
                                </div>
                            </div>


                            <!-- Pre-check subscription box option -->
                            <div class="sender-option sender-d-flex sender-p-relative sender-mb-20" id="sender-precheck-option">
                                <input type="hidden" value="0" name="sender_checkbox_newsletter_on_checkout">
                                <label for="sender_checkbox_newsletter_on_checkout"
                                       class="sender-label sender-checkbox-label sender-p-relative sender-mb-20">
                                    <input class="sender-checkbox sender-label-subscribe" type="checkbox"
                                           id="sender_checkbox_newsletter_on_checkout"
                                           value="1" name="sender_checkbox_newsletter_on_checkout"
                                            <?php if (get_option('sender_checkbox_newsletter_on_checkout')) {
                                                echo 'checked';
                                            } ?>>
                                    <span class="sender-visible-checkbox"
                                          style="background-image: url(<?php echo plugin_dir_url(dirname(__FILE__)) . 'assets/images/white_check.png'; ?>)"></span>
                                    <span><?php _e('Pre-check subscription box on checkout and registration', 'sender-net-automated-emails'); ?></span>
                                </label>
                                <small class="sender-note"><?php _e('Enable registration and login sync above.', 'sender-net-automated-emails'); ?></small>
                            </div>


                            <!-- Newsletter label text -->
                            <div class="sender-option sender-mb-20" id="sender-newsletter-label-section">
                                <div class="sender-subscriber-label-input">
                                    <label for="sender_subscribe_to_newsletter_string" class="sender-label sender-form-label">
                                        <?php _e('Subscription checkbox label text', 'sender-net-automated-emails'); ?>
                                    </label>

                                    <input maxlength="255" name="sender_subscribe_to_newsletter_string" type="text"
                                           class="sender-input sender-text-input sender-mb-10 sender-br-5 sender-label-subscribe"
                                           id="sender_subscribe_to_newsletter_string"
                                           placeholder="<?php esc_attr_e('e.g. Subscribe to our newsletter', 'sender-net-automated-emails'); ?>"
                                           value="<?php echo esc_attr(get_option('sender_subscribe_to_newsletter_string')); ?>">

                                    <div class="sender-note" style="font-size: 13px; line-height: 1.6; color: #555;">
                                        <?php _e('This text appears next to the subscription checkbox on checkout and registration pages. You can customize it to better match your brand voice.', 'sender-net-automated-emails'); ?>
                                    </div>

                                    </div>
                                </div>

                            </div>
                            </section>
                            </div>
                        </div>
                        <div class="sender-settings-save">
                            <input type="submit" name="submit" id="sender-save-settings" class="sender-cta-button sender-medium sender-br-5" value="<?php esc_attr_e('Save settings', 'sender-net-automated-emails'); ?>">
                            <?php wp_nonce_field('sender_admin_referer'); ?>
                        </div>
                    </form>
                <div id="sender-sync-panel" role="tabpanel" hidden aria-labelledby="sender-tab-sync" class="sender-tools-panel sender-sync-panel sender-flex-dir-column sender-d-flex">
                    <h2 id="sender-sync-title" class="sender-panel-title"><?php esc_html_e('Sync with Sender', 'sender-net-automated-emails'); ?></h2>
                    <form method="post" class="sender-flex-dir-column sender-d-flex sender-h-100" action=''
                          id="sender-export-data">
                        <div class="sender-mb-20">
                            <?php
                            $isSyncRunning = Sender_Helper::isSyncRunning();
                            $disableSubmit = $isSyncRunning || !$trackingEnabled ? 'disabled' : '';
                            $panelStatus = $trackingEnabled ? $syncState['status'] : 'tracking_disabled';
                            if ($panelStatus === 'unknown' && empty($syncState['job_id']) && !get_option('sender_synced_data_date')) {
                                $panelStatus = 'idle';
                            }
                            $noticeMessage = $panelStatus === 'running'
                                ? ($syncMessages[$syncState['stage'] ?? ''] ?? $syncMessages['starting'])
                                : ($syncMessages[$panelStatus] ?? __('Import all subscribers and orders from your WooCommerce store into your Sender account.', 'sender-net-automated-emails'));
                            ?>
                            <input name="sender_wocommerce_sync" type="hidden" id="sender_wocommerce_sync" value="0"
                                   class="sender-input sender-text-input sender-br-5">
                            <div id="sender-sync-status" class="sender-sync-status sender-default-text"
                                 data-status="<?php echo esc_attr($panelStatus); ?>" role="status" aria-live="polite" aria-atomic="true">
                                <strong class="sender-sync-status-title"><?php esc_html_e('Sync status', 'sender-net-automated-emails'); ?></strong>
                                <span id="sender-import-status"><?php echo esc_html($noticeMessage); ?></span>
                                <span class="sender-sync-auto-update"><?php esc_html_e('Status updates automatically, no refresh needed.', 'sender-net-automated-emails'); ?></span>
                            </div>
                            <div class="sender-sync-controls">
                                <div class="sender-sync-actions">
                                    <input type="submit" name="submit" id="sender-submit-sync"
                                           class="sender-cta-button sender-medium sender-br-5 sender-height-fit"
                                           value="<?php _e('Sync with Sender', 'sender-net-automated-emails') ?>" <?php echo $disableSubmit; ?>>
                                    <?php if ($isSyncRunning) : ?>
                                        <button type="button" id="sender-cancel-sync"
                                                class="sender-secondary-button sender-medium sender-br-5"
                                                <?php disabled($syncState['status'], 'cancelling'); ?>>
                                            <?php esc_html_e('Cancel sync', 'sender-net-automated-emails'); ?>
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <div class="sender-default-text" id="sender-import-text">
                                    <a target="_blank" class="sender-link sender-sync-store-link"
                                       href="https://app.sender.net/settings/connected-stores"><?php _e('See your store information', 'sender-net-automated-emails') ?></a>
                                    <span class="sender-sync-last-run"><?php _e('Last successful sync:', 'sender-net-automated-emails') ?> <strong
                                                id="sender-last-synced" style="display: block"><?php echo esc_html(get_option('sender_synced_data_date')); ?></strong></span>
                                </div>
                            </div>

                            <?php if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) : ?>
                                <div class="sender-mt-20" id="sender-cron-note">
                                    <p class="sender-sync-log-help"><?php esc_html_e('Automatic WordPress cron is disabled. Your store sync relies on your hosting provider’s scheduler. If you’re unsure whether it’s running, ask your host to check.', 'sender-net-automated-emails'); ?></p>
                                    <button type="button" class="sender-secondary-button sender-medium sender-br-5" id="sender-copy-host-message"
                                            data-copied="<?php esc_attr_e('Message copied.', 'sender-net-automated-emails'); ?>"
                                            data-manual="<?php esc_attr_e('Select and copy the message below.', 'sender-net-automated-emails'); ?>">
                                        <?php esc_html_e('Copy message for my host', 'sender-net-automated-emails'); ?>
                                    </button>
                                    <span role="status" id="sender-host-copy-status"></span>
                                    <textarea hidden readonly rows="3" class="widefat" id="sender-host-message"
                                              aria-label="<?php esc_attr_e('Message for my host', 'sender-net-automated-emails'); ?>"><?php echo esc_textarea(__('My site has automatic WordPress cron disabled. Could you check that your scheduler runs WordPress cron regularly so my Sender store sync can process pending jobs?', 'sender-net-automated-emails')); ?></textarea>
                                </div>
                            <?php endif; ?>

                            <div id="sender-download-log" class="sender-option sender-mb-20 sender-mt-20">
                                <p class="sender-sync-log-help"><?php esc_html_e('Download the sync log to check progress or troubleshoot issues.', 'sender-net-automated-emails'); ?></p>
                                <a href="<?php echo esc_url($logDownloadUrl); ?>"
                                   class="sender-secondary-button sender-medium sender-br-5" download>
                                    <?php _e('Download Sync Log', 'sender-net-automated-emails'); ?>
                                </a>
                            </div>
                            <?php if ($isSyncRunning) : ?>
                                <p id="sender-cancel-sync-help" class="sender-note"><?php esc_html_e('Cancellation stops remaining work. Data already sent to Sender is kept.', 'sender-net-automated-emails'); ?></p>
                            <?php endif; ?>

                        </div>
                        <?php wp_nonce_field('sender_admin_referer'); ?>
                    </form>

                <div id="sender-cart-update-panel" class="sender-cart-update-panel sender-store-update" <?php echo $cartUpdate['done'] ? 'hidden' : ''; ?>
                       aria-labelledby="sender-cart-update-title" data-status="<?php echo esc_attr($cartUpdate['status']); ?>">
                    <h3 id="sender-cart-update-title" class="sender-header"><?php esc_html_e('Store update', 'sender-net-automated-emails'); ?></h3>
                    <p class="sender-cart-update-description" <?php echo $cartUpdate['done'] ? 'hidden' : ''; ?>>
                        <?php esc_html_e('Keeps existing store data compatible with this plugin version.', 'sender-net-automated-emails'); ?>
                    </p>
                    <p id="sender-cart-update-message" role="status" aria-live="polite"><?php echo esc_html($cartUpdateMessages[
                        $cartUpdate['done'] && !empty($cartUpdate['sent_known']) && !$cartUpdate['sent'] ? 'empty' : $cartUpdate['status']
                    ]); ?></p>
                    <p id="sender-cart-update-progress" class="sender-note" <?php echo !$cartUpdate['sent'] || $cartUpdate['done'] ? 'hidden' : ''; ?>>
                        <?php echo esc_html(sprintf($cartUpdateMessages['sent'], number_format_i18n($cartUpdate['sent']))); ?>
                    </p>
                    <button type="button" id="sender-resume-cart-update" class="sender-secondary-button sender-medium sender-br-5"
                            <?php echo $cartUpdate['can_resume'] ? '' : 'hidden'; ?>>
                        <?php esc_html_e('Resume update', 'sender-net-automated-emails'); ?>
                    </button>
                </div>

                    <div class="sender-default-text sender-mb-20">
                        <a href="https://help.sender.net/knowledgebase/the-documentation-for-woocommerce-plugin/"
                           target="_blank" class="sender-link">
                            <?php _e('Click here', 'sender-net-automated-emails'); ?>
                        </a>
                        <?php _e('for documentation of WooCommerce plugin', 'sender-net-automated-emails'); ?>
                    </div>
                </div>
                <div id="sender-debug-panel" class="sender-tools-panel sender-debug-panel" role="tabpanel" aria-labelledby="sender-tab-debug" hidden>
                    <h2 class="sender-panel-title"><?php esc_html_e('Support', 'sender-net-automated-emails'); ?></h2>

                    <p class="sender-note" style="margin-bottom:12px;">
                        <?php esc_html_e('Contacting Sender support? Download and attach this ZIP with your configuration details, latest sync log, and store update status.', 'sender-net-automated-emails'); ?>
                    </p>

                    <a href="<?php echo esc_url($debugDownloadUrl); ?>"
                       class="sender-secondary-button sender-medium sender-br-5">
                        <?php esc_html_e('Download support file', 'sender-net-automated-emails'); ?>
                    </a>
                </div>
                <?php } ?>
                <section id="sender-forms-panel" class="sender-tools-panel" role="tabpanel" aria-labelledby="sender-tab-forms" <?php echo $wooEnabled ? 'hidden' : ''; ?>>
                    <?php require __DIR__ . '/forms-guide.php'; ?>
                    <a class="sender-link" href="#sender-privacy-panel"><?php esc_html_e('Form tracking settings', 'sender-net-automated-emails'); ?></a>
                </section>
                <section id="sender-privacy-panel" class="sender-tools-panel" role="tabpanel" aria-labelledby="sender-tab-privacy" hidden>
                    <h2 class="sender-panel-title"><?php esc_html_e('Privacy', 'sender-net-automated-emails'); ?></h2>
                    <form method="post" action="#sender-privacy-panel">
                        <?php require __DIR__ . '/campaign-attribution.php'; ?>
                        <?php if ($wooEnabled) { Sender_PMPro::renderSettings(); } ?>
                        <?php wp_nonce_field('sender_admin_referer'); ?>
                        <input type="submit" class="sender-cta-button sender-medium sender-br-5" value="<?php esc_attr_e('Save settings', 'sender-net-automated-emails'); ?>">
                    </form>
                </section>
            </div>
        </div>
        <?php } ?>
    </div>
</div>

<!--Select2 sender styling-->
<style>
    .select2 {
        font-size: 13px !important;
    }

    .select2-selection, .select2-selection__clear, .select2-selection__arrow {
        height: 40px !important;
    }

    .select2-selection__rendered {
        line-height: 40px !important;
        color: #000000 !important;
    }

    .select2-container--default .select2-results__option--highlighted.select2-results__option--selectable, .select2-results__option:hover, .select2-results__option:active, .select2-results__option:focus {
        background-color: #ff8d00 !important;
    }

    .select2-results__option {
        color: #0a0c0d;
    }

    .select2-search__field {
        border-color: transparent !important;
        box-shadow: 0 0 0 1px #8a8787 !important;
    }

    .select2-selection__arrow, .select2-selection__clear {
        font-size: 18px !important;
    }

    .select2-selection__arrow b {
        border-color: #000 transparent transparent transparent !important;
    }

    .select2-selection__clear {
        margin-right: 35px !important;
    }

    .select2-selection__arrow {
        margin-right: 5px !important;
    }

    .select2-selection__rendered {
        margin-left: 5px !important;
    }

    .sender-note {
        font-size: 14px;
        color: #666;
        margin-left: 10px;
        display: inline-block;
        vertical-align: middle;
    }

    .sender-role-group-header {
        font-weight: 600;
        color: #222;
        font-size: 14px;
        margin-top: 10px;
    }
    .sender-role-group-row select {
        min-width: 160px;
    }


</style>

<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
<link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet"/>

<script>
    const senderSettingsMessages = <?php echo wp_json_encode([
        'required' => __('This field cannot be empty.', 'sender-net-automated-emails'),
        'selectList' => __('Select a list', 'sender-net-automated-emails'),
        'selectOption' => __('Select an option', 'sender-net-automated-emails'),
        'selectRole' => __('Select role', 'sender-net-automated-emails'),
        'selectGroup' => __('Select group', 'sender-net-automated-emails'),
        'remove' => __('Remove', 'sender-net-automated-emails'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var checkboxEl = jQuery('#sender_allow_tracking');
    var checkboxLabel = jQuery('#sender_subscribe_label');

    jQuery('#sender-copy-host-message').on('click', async function () {
        const message = document.getElementById('sender-host-message');
        const status = document.getElementById('sender-host-copy-status');
        try {
            await navigator.clipboard.writeText(message.value);
            message.hidden = true;
            status.textContent = this.dataset.copied;
        } catch (error) {
            message.hidden = false;
            status.textContent = this.dataset.manual;
            message.focus();
            message.select();
        }
    });

    (function senderStoreToolsTabs() {
        const tabs = Array.from(document.querySelectorAll('#sender-store-tools [role="tab"]'));
        if (!tabs.length) return;
        const storeForm = document.getElementById('sender-form-settings');
        function activate(tab) {
            tabs.forEach(function (item) {
                const selected = item === tab;
                item.setAttribute('aria-selected', String(selected));
                item.tabIndex = selected ? 0 : -1;
                document.getElementById(item.getAttribute('aria-controls')).hidden = !selected;
            });
            if (storeForm) storeForm.hidden = tab.getAttribute('aria-controls') !== 'sender-settings-panel';
        }
        tabs.forEach(function (tab, index) {
            tab.addEventListener('click', function () {
                activate(tab);
                window.history.replaceState(null, '', '#' + tab.getAttribute('aria-controls'));
            });
            tab.addEventListener('keydown', function (event) {
                let target;
                if (event.key === 'ArrowRight') target = tabs[(index + 1) % tabs.length];
                if (event.key === 'ArrowLeft') target = tabs[(index + tabs.length - 1) % tabs.length];
                if (event.key === 'Home') target = tabs[0];
                if (event.key === 'End') target = tabs[tabs.length - 1];
                if (target) {
                    event.preventDefault();
                    target.click();
                    target.focus();
                }
            });
        });
        function showLinkedPanel() {
            const target = window.location.hash === '#sender-cart-update-panel' ? '#sender-sync-panel' : window.location.hash;
            const tab = tabs.find(function (item) { return '#' + item.getAttribute('aria-controls') === target; });
            if (tab) activate(tab);
        }
        showLinkedPanel();
        window.addEventListener('hashchange', showLinkedPanel);
        document.querySelectorAll('a[href="#sender-sync-panel"]').forEach(function (link) {
            link.addEventListener('click', function () { activate(document.getElementById('sender-tab-sync')); });
        });
    })();


    jQuery(document).ready(function () {
        if (checkboxEl[0] && !checkboxEl[0].checked) {
            jQuery('.sender-dropdown-wrap').addClass('sender-disabled');
            jQuery('.sender-subscriber-label-input').addClass('sender-disabled');
            jQuery('.sender-label-subscribe').prop('disabled', true);
        }

        var textField = jQuery('#sender_subscribe_to_newsletter_string');
        var submitBtn = jQuery('#submit-label-newsletter');

        textField.on('input', function () {
            if (textField.val().trim() === '') {
                submitBtn.prop('disabled', true);
                if (!textField.next('.sender-error-message').length) {
                    textField.after(jQuery('<div class="sender-error-message" style="color:#b41d1d!important;margin-bottom:10px;">').text(senderSettingsMessages.required));
                }
            } else {
                textField.next('.sender-error-message').remove();
                submitBtn.prop('disabled', false);
            }
        });
    });

    checkboxEl.on('change', function (ev) {
        jQuery('.sender-woo-lists').prop('disabled', !jQuery(ev.currentTarget).is(':checked'));
        jQuery('.sender-dropdown-wrap').toggleClass('sender-disabled', !jQuery(ev.currentTarget).is(':checked'));
        jQuery('.sender-subscriber-label-input').toggleClass('sender-disabled', !jQuery(ev.currentTarget).is(':checked'))
            .prop('disabled', !jQuery(ev.currentTarget).is(':checked'));
        jQuery('.sender-label-subscribe').toggleClass('sender-disabled', !jQuery(ev.currentTarget).is(':checked'))
            .prop('disabled', !jQuery(ev.currentTarget).is(':checked'));
        jQuery('#sender_enable_role_group_mapping').toggleClass('sender-disabled', !jQuery(ev.currentTarget).is(':checked'))
            .prop('disabled', !jQuery(ev.currentTarget).is(':checked'));

    });

    checkboxLabel.on('change', function (ev) {
        jQuery('.sender-subscriber-label-input').prop('disabled', !jQuery(ev.currentTarget).is(':checked'));
    });

    jQuery(document).ready(function ($) {
        $('#sender-confirmation').click(function (e) {
            e.preventDefault();
            showModal();
        });
    });

    function showModal() {
        var modal = document.getElementById("sender-modal-wrapper");
        if (!modal) return;

        var deleteCheckbox = modal.querySelector("#delete-subscribers-checkbox");
        if (deleteCheckbox) deleteCheckbox.checked = false;

        modal.style.display = "inline-block";

        setTimeout(function () {
            modal.classList.add("active");
        }, 100);

        var closeButton = modal.querySelector("#no-disconnected");
        var xButton = modal.querySelector("#sender-modal-close");

        function hideModal(e) {
            e.preventDefault();
            modal.classList.remove("active");
            setTimeout(function () {
                modal.style.display = "none";
            }, 300);
        }

        if (closeButton) {
            closeButton.addEventListener("click", hideModal);
        }

        if (xButton) {
            xButton.addEventListener("click", hideModal);
        }
    }

    window.addEventListener("click", function (e) {
        var modal = document.getElementById("sender-modal-wrapper");
        if (e.target === modal) {
            modal.style.display = "none";
            modal.classList.remove("active");
        }
    });

    jQuery(document).ready(function () {
        if (jQuery.fn.select2) {
            jQuery('.select2-custom').select2({
                placeholder: senderSettingsMessages.selectList,
                allowClear: true,
                width: '50%',
            });
        }
    });

    jQuery(function ($) {
        const $roleGroupToggle = $('#sender_enable_role_group_mapping');
        const $repeaterWrap = $('#sender-role-group-repeater-wrap');
        const $saveNewReg = $('#sender_registration_list');

        function initSelect2ForRepeater() {
            if ($.fn.select2) {
                $repeaterWrap.find('select.select2-custom').each(function () {
                    if ($(this).data('select2')) {
                        $(this).select2('destroy');
                    }
                });
                $repeaterWrap.find('select.select2-custom:not(:disabled)').select2({
                    placeholder: senderSettingsMessages.selectOption,
                    allowClear: true,
                    width: '100%',
                });
            }
        }

        function updateRoleGroupState() {
            const on = $roleGroupToggle.is(':checked');
            $('#sender-role-group-help').prop('hidden', on);
            $('#sender-role-group-toggle-label').removeClass('sender-role-group-highlight');

            if (on) {
                // Enable repeater + disable "Save New registrations to"
                $repeaterWrap.find('#sender-role-group-repeater').removeClass('sender-disabled')
                    .find('input, select, button')
                    .prop('disabled', false);
                $saveNewReg.prop('disabled', true)
                    .closest('.sender-select-wrap')
                    .addClass('sender-disabled');
                initSelect2ForRepeater();
            } else {
                // Disable repeater + enable "Save New registrations to"
                $repeaterWrap.find('#sender-role-group-repeater').addClass('sender-disabled')
                    .find('input, select, button')
                    .prop('disabled', true);
                $saveNewReg.prop('disabled', false)
                    .closest('.sender-select-wrap')
                    .removeClass('sender-disabled');
            }
        }

        $roleGroupToggle.on('change', updateRoleGroupState);
        updateRoleGroupState();
    });

    jQuery(function ($) {
        const $repeater = $('#sender-role-group-repeater');
        let roleHighlightTimeout;
        const $roles = <?php echo json_encode(array_map(function ($role) {
            return translate_user_role($role['name']);
        }, get_editable_roles())); ?>;
        const $groups = <?php echo json_encode($groups); ?>;

        $('#sender-add-role-group').on('click', function () {
            if (!$('#sender_enable_role_group_mapping').is(':checked')) {
                $('#sender-role-group-help').prop('hidden', false);
                $('#sender-role-group-toggle-label').addClass('sender-role-group-highlight');
                clearTimeout(roleHighlightTimeout);
                roleHighlightTimeout = setTimeout(function () {
                    $('#sender-role-group-toggle-label').removeClass('sender-role-group-highlight');
                }, 3000);
                return;
            }
            const newRow = $('<div class="sender-role-group-row sender-d-flex sender-mb-10 sender-align-center">');

            const roleSelect = $('<select name="sender_role_group_map_roles[]" class="sender-br-5 select2-custom sender-role-select" style="width:45%">')
                .append($('<option>', {value: '0', text: senderSettingsMessages.selectRole}));
            $.each($roles, function (slug, label) {
                roleSelect.append(`<option value="${slug}">${label}</option>`);
            });

            const groupSelect = $('<select name="sender_role_group_map_groups[]" class="sender-br-5 select2-custom sender-group-select" style="width:45%">')
                .append($('<option>', {value: '0', text: senderSettingsMessages.selectGroup}));
            $.each($groups, function (gid, gname) {
                groupSelect.append(`<option value="${gid}">${gname}</option>`);
            });

            const removeBtn = $('<button type="button" class="sender-remove-role-group sender-cta-button sender-small sender-br-5">').text(senderSettingsMessages.remove);

            newRow.append(roleSelect, groupSelect, removeBtn);
            $repeater.append(newRow);
            $('#sender-role-group-empty').prop('hidden', true);

            if ($.fn.select2) {
                newRow.find('select.select2-custom').select2({ width: '100%', allowClear: true });
            }
        });

        $(document).on('click', '.sender-remove-role-group', function () {
            $(this).closest('.sender-role-group-row').remove();
            $('#sender-role-group-empty').prop('hidden', $repeater.find('.sender-role-group-row').length > 0);
        });
    });

    document.addEventListener('DOMContentLoaded', function () {
        const toggleCheckbox = document.getElementById('sender_subscribe_label');
        const labelSection = document.getElementById('sender-newsletter-label-section');
        const precheckOption = document.getElementById('sender-precheck-option');

        if (!toggleCheckbox || !labelSection || !precheckOption) {
            return;
        }

        function toggleDependentSections() {
            if (toggleCheckbox.checked) {
                labelSection.classList.remove('sender-disabled-field');
                precheckOption.classList.remove('sender-disabled-field');
            } else {
                labelSection.classList.add('sender-disabled-field');
                precheckOption.classList.add('sender-disabled-field');
            }
        }

        toggleDependentSections();

        toggleCheckbox.addEventListener('change', toggleDependentSections);
    });

    <?php if (Sender_Helper::isSyncRunning()) : ?>
    var ajaxurl = "<?php echo admin_url('admin-ajax.php'); ?>";

    (function pollSenderSyncStatus() {
        const syncMessages = <?php echo wp_json_encode($syncMessages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const noticeMessages = <?php echo wp_json_encode($syncNoticeMessages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        function updateSyncNotice(status) {
            jQuery('#sender-sync-status').attr('data-status', status);
            const noticeClass = status === 'completed' ? 'notice-success'
                : (status === 'failed' ? 'notice-error'
                    : (status === 'cancelled' || status === 'unknown' ? 'notice-warning' : 'notice-info'));
            jQuery('#sender-sync-notice')
                .removeClass('notice-info notice-warning notice-error notice-success')
                .addClass(noticeClass)
                .find('.sender-sync-notice-text').text(noticeMessages[status] || noticeMessages.unknown);
        }
        let stopped = false;
        let currentJobId = <?php echo wp_json_encode($syncState['job_id'] ?? ''); ?>;
        const cancelNonce = <?php echo wp_json_encode(wp_create_nonce('sender_cancel_shop_sync')); ?>;
        function renderSyncStatus(response) {
            if (stopped || !response || !response.success) return;
            if (response.success) {
                currentJobId = response.data.job_id || '';
                jQuery('#sender-cancel-sync').prop('disabled', response.data.status === 'cancelling');
                jQuery('#sender-cancel-sync-help').toggle(response.data.is_running);
                if (response.data.tracking_enabled === false) {
                    jQuery('#sender-sync-status').attr('data-status', 'tracking_disabled');
                    jQuery('#sender-import-status').text(syncMessages.tracking_disabled);
                    jQuery('#sender-sync-notice').hide();
                    jQuery('#sender-submit-sync').prop('disabled', true);
                    if (!response.data.is_running) {
                        jQuery('#sender-cancel-sync').hide();
                        if (response.data.synced_at) jQuery('#sender-last-synced').text(response.data.synced_at);
                        stopped = true;
                        clearInterval(intervalId);
                    }
                    return;
                }
                updateSyncNotice(response.data.status);
                jQuery('#sender-sync-notice').show();
                if (response.data.is_running) {
                    const message = response.data.status === 'queued'
                        ? syncMessages.queued
                        : (response.data.status === 'cancelling' ? syncMessages.cancelling : (syncMessages[response.data.stage] || syncMessages.starting));
                    if (message) {
                        jQuery('#sender-import-status').text(message);
                    }
                }
                if (response.data.status === 'failed' || response.data.status === 'cancelled') {
                    const stoppedMessage = syncMessages[response.data.status];
                    jQuery('#sender-cancel-sync').hide();
                    jQuery('#sender-import-status').text(stoppedMessage);
                    jQuery('#sender-submit-sync').prop('disabled', !response.data.tracking_enabled);
                    stopped = true;
                    clearInterval(intervalId);
                    return;
                }
                if (!response.data.is_running && !response.data.is_finished) {
                    updateSyncNotice('unknown');
                    jQuery('#sender-import-status').text(syncMessages.unknown);
                    // A long import can outlive the progress transient. Keep polling
                    // for its completion rather than offering a concurrent retry.
                }
                if (!response.data.is_running && response.data.is_finished) {
                    jQuery('#sender-cancel-sync').hide();
                    jQuery('#sender-import-status').text(syncMessages.completed);
                    jQuery('#sender-last-synced').text(response.data.synced_at || '');
                    jQuery('#sender-submit-sync').prop('disabled', !response.data.tracking_enabled);

                    stopped = true;
                    clearInterval(intervalId);
                }
            }
        }
        jQuery('#sender-cancel-sync').on('click', function () {
            jQuery(this).prop('disabled', true);
            jQuery.ajax({
                url: ajaxurl,
                method: 'POST',
                data: {action: 'sender_cancel_shop_sync', nonce: cancelNonce, job_id: currentJobId},
                success: function (response) {
                    if (response.success) renderSyncStatus(response);
                    else cancelFailed();
                },
                error: cancelFailed
            });
        });
        function cancelFailed() {
            jQuery('#sender-cancel-sync').prop('disabled', false);
            jQuery('#sender-import-status').text(syncMessages.cancelFailed);
        }
        const intervalId = setInterval(function () {
            jQuery.ajax({url: ajaxurl, method: 'POST', data: {action: 'checkSyncStatus'}, success: renderSyncStatus});
        }, 10000);
    })();
    <?php endif; ?>

    <?php if (!$cartUpdate['done'] && $cartUpdate['status'] !== 'paused' && $apiKey && get_option('sender_store_register') && !get_option('sender_account_disconnected') && $wooEnabled) : ?>
    (function pollCartUpdate() {
        const messages = <?php echo wp_json_encode($cartUpdateMessages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const endpoint = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
        const nonce = <?php echo wp_json_encode(wp_create_nonce('sender_resume_cart_update')); ?>;
        const button = jQuery('#sender-resume-cart-update');
        function render(state) {
            if (!state) return;
            jQuery('#sender-cart-update-panel').attr('data-status', state.status).prop('hidden', state.done);
            jQuery('#sender-cart-update-message').text(messages[
                state.done && state.sent_known && !state.sent ? 'empty' : state.status
            ]);
            jQuery('.sender-cart-update-description').prop('hidden', state.done);
            jQuery('#sender-cart-update-progress')
                .text(messages.sent.replace('%s', Number(state.sent).toLocaleString()))
                .prop('hidden', !state.sent || state.done);
            button.prop('hidden', !state.can_resume).prop('disabled', false);
            if (state.done || state.status === 'paused') clearInterval(timer);
        }
        const timer = setInterval(function () {
            jQuery.ajax({url: endpoint, method: 'POST', data: {action: 'checkSyncStatus'}, success: function (response) {
                if (response.success) render(response.data.cart_update);
            }});
        }, 10000);
        button.on('click', function () {
            button.prop('disabled', true);
            jQuery.ajax({url: endpoint, method: 'POST', data: {action: 'sender_resume_cart_update', nonce: nonce},
                success: function (response) {
                    if (response.success) render(response.data);
                    else failed();
                }, error: failed});
        });
        function failed() {
            button.prop('disabled', false);
            jQuery('#sender-cart-update-message').text(messages.failed);
        }
    })();
    <?php endif; ?>
</script>
