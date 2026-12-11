<?php
if (!defined('ABSPATH')) {
    exit;
}
$senderCheckmarkUrl = esc_url(plugin_dir_url(dirname(__FILE__)) . 'assets/images/white_check.png');
?>
<div class="sender-privacy-row">
    <div>
        <input type="hidden" name="sender_disable_form_view_tracking" value="0">
        <label class="sender-label sender-checkbox-label sender-p-relative" for="sender-disable-form-view-tracking">
            <input class="sender-checkbox" type="checkbox" id="sender-disable-form-view-tracking" name="sender_disable_form_view_tracking"
                   value="1" aria-describedby="sender-form-view-tracking-help" <?php checked($this->sender->isFormViewTrackingDisabled()); ?>>
            <span class="sender-visible-checkbox" aria-hidden="true" style="background-image: url('<?php echo $senderCheckmarkUrl; ?>')"></span>
            <span><?php esc_html_e('Stop tracking form views and signup pages', 'sender-net-automated-emails'); ?></span>
        </label>
        <p id="sender-form-view-tracking-help" class="sender-note">
            <?php esc_html_e('The form skips counting views and recording the page where someone signs up. Visitors can still subscribe and confirm by email.', 'sender-net-automated-emails'); ?>
        </p>
    </div>
    <div class="sender-privacy-sdk">
        <?php esc_html_e('SDK option when checked', 'sender-net-automated-emails'); ?>
        <code dir="ltr">disableFormAnalytics: true</code>
    </div>
</div>
<div class="sender-privacy-row">
    <div>
        <input type="hidden" name="sender_disable_campaign_attribution" value="0">
        <label class="sender-label sender-checkbox-label sender-p-relative" for="sender-disable-campaign-attribution">
            <input class="sender-checkbox" type="checkbox" id="sender-disable-campaign-attribution" name="sender_disable_campaign_attribution"
                   value="1" aria-describedby="sender-campaign-attribution-help" <?php checked($this->sender->isCampaignAttributionDisabled()); ?>>
            <span class="sender-visible-checkbox" aria-hidden="true" style="background-image: url('<?php echo $senderCheckmarkUrl; ?>')"></span>
            <span><?php esc_html_e('Stop saving campaign information in visitors’ browsers', 'sender-net-automated-emails'); ?></span>
        </label>
        <p id="sender-campaign-attribution-help" class="sender-note">
            <?php esc_html_e('When someone follows a Sender email link, their browser won’t remember who clicked it or which campaign it came from. This also clears previously saved campaign details.', 'sender-net-automated-emails'); ?>
        </p>
    </div>
    <div class="sender-privacy-sdk">
        <?php esc_html_e('SDK option when checked', 'sender-net-automated-emails'); ?>
        <code dir="ltr">disableAttribution: true</code>
        <a class="sender-link" href="https://api.sender.net/javascript-sdk/campaign-attribution/" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Campaign attribution guide', 'sender-net-automated-emails'); ?></a>
    </div>
</div>
