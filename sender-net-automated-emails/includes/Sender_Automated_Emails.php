<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once 'Sender_Helper.php';
require_once __DIR__ . '/Sender_Profile_Sync.php';
require_once __DIR__ . '/integrations/Sender_PMPro.php';
require_once __DIR__ . '/Sender_Registration_Consent_Sync.php';

class Sender_Automated_Emails
{
    private $availableSettings = [
            'sender_api_key' => false,
            'sender_resource_key' => false,
            'sender_allow_tracking' => false,
            'sender_disable_campaign_attribution' => false,
            'sender_disable_form_view_tracking' => false,
            'sender_customers_list' => 0,
            'sender_registration_list' => 0,
            'sender_store_register' => false,
            'sender_account_disconnected' => false,
            'sender_wocommerce_sync' => 0,
            'sender_account_title' => false,
            'sender_account_plan_type' => false,
            'sender_groups_data' => false,
            'sender_forms_data' => false,
            'sender_synced_data_date' => false,
            'sender_subscribe_label' => false,
            Sender_PMPro::CONSENT_OPTION => [],
            'sender_subscribe_to_newsletter_string' => 'Register to our newsletter',
            'sender_forms_data_last_update' => 0,
            'sender_checkbox_newsletter_on_checkout' => false,
            'sender_enable_role_group_mapping' => false,
            'sender_role_group_map' => [],
            'sender_new_registration_auto_subscribe' => true,
    ];

    public $senderBaseFile;
    public $senderApi;
    private $networkInstaller;
    private $registrationChoices = [];

    public function __construct($senderBaseFile)
    {
        $this->senderBaseFile = $senderBaseFile;

        if (!class_exists('Sender_API')) {
            require_once("Sender_API.php");
        }

        $this->senderApi = new Sender_API();

        $this->senderSetupOptions()
                ->senderAddFilters();

        if (!class_exists('Sender_Repository')) {
            require_once("Sender_Repository.php");
        }

        register_activation_hook($senderBaseFile, function ($networkWide = false) {
            if (!$networkWide) {
                $this->installSiteTables();
            }
        });

        if (is_multisite()) {
            require_once __DIR__ . '/Sender_Network_Installer.php';
            $this->networkInstaller = new Sender_Network_Installer($this);
        }

        add_action('plugins_loaded', [$this, 'maybeUpgradeSiteTables']);
        add_action('load-toplevel_page_sender-settings', [$this, 'maybeUpgradeSiteTables']);

        $this->senderEnqueueStyles();
        $this->senderCreateSettingsTemplates();

        // Connection settings can be saved later in this request, after init.
        if ($this->senderIsWooEnabled()) {
            require_once __DIR__ . '/Sender_Cart_Recovery_Sync.php';
            new Sender_Cart_Recovery_Sync($this->senderApi);
        }

        add_action(Sender_Registration_Consent_Sync::ACTION, [Sender_Registration_Consent_Sync::class, 'deliver'], 10, 4);

        if (!$this->senderApiKey() || get_option('sender_account_disconnected')) {
            return;
        }

        if ($this->senderIsWooEnabled()) {
            if (!class_exists('Sender_User')) {
                require_once 'Model/Sender_User.php';
            }
            if (!class_exists('Sender_Cart')) {
                require_once 'Model/Sender_Cart.php';
            }
        }

        $this->senderAddActions()
                ->senderSetupWooCommerce();

        $this->senderAddWebhooks();
    }

    function initialize_divi_extension() {
        require_once(__DIR__ . '/../divi-extension/includes/SenderDiviExtension.php');
    }

    private function senderAddActions()
    {
        add_action( 'divi_extensions_init', [$this, 'initialize_divi_extension'] );

        add_action('wp_enqueue_scripts', function () {
            if (!isset($_GET['et_fb'])) {
                $this->insertSdkScript(false);
            }else{
                //For divi builder
                $this->insertSdkScript();
            }
        });

        if (is_admin()) {
            add_action('wp_print_scripts', function () {
                if ($this->senderIsBlockEditorScreen()) {
                    return;
                }

                $this->insertSdkScript();
            });
        }

        add_action('widgets_init', [&$this, 'senderRegisterFormsWidget']);

        if (get_option('sender_allow_tracking') && $this->senderIsWooEnabled() && !is_admin()) {
            // Enqueue scripts
            add_action('wp_enqueue_scripts', [$this, 'enqueueSenderWordpressJs']);

            // User registration/login actions
            add_action('user_register', [$this, 'subscriberVisitorCreationRegister'], 10, 1);
            add_action('wp_login', [$this, 'subscriberVisitorCreationLogin'], 10, 2);
            new Sender_PMPro($this);

            // Track visitor script
            // Resolve pending consent before wp_enqueue_scripts can request the same resource key.
            add_action('wp_head', [$this, 'retryRegistrationOptIn'], 0);
            add_action('wp_head', [$this, 'outputSenderTrackVisitorsScript']);
        }

        add_action('activated_plugin', [&$this, 'checkWooCommerceActivation'],10, 2);
        add_action('deactivated_plugin', [&$this, 'checkWooCommerceDeactivation']);

        return $this;
    }

    public function checkWooCommerceActivation($plugin, $network_activation)
    {
        if ($plugin === 'woocommerce/woocommerce.php' || $network_activation === 'woocommerce/woocommerce.php') {
            $this->senderHandleAddStore();
        }
    }

    public function checkWooCommerceDeactivation($plugin)
    {
        //When plugin not active, remove store
        if (false !== strpos($plugin, 'woocommerce/woocommerce.php')) {
            $this->senderApi->senderDeleteStore();
            update_option('sender_store_register', false);
        }
    }

    private function senderAddFilters()
    {
        add_filter('plugin_action_links_' . plugin_basename($this->senderBaseFile), [&$this, 'senderAddPluginLinks']);
        return $this;
    }

    public function updateSettings($updates)
    {
        foreach ($this->availableSettings as $name => $defaultValue) {
            if (isset($updates[$name])) {
                //Handle login before all
                if ($name === 'sender_api_key') {
                    $apiKey = sanitize_text_field($updates[$name]);
                    if ($apiKey !== get_option('sender_api_key')) {
                        delete_option('sender_resource_key');
                    }
                    update_option('sender_api_key', $apiKey);
                    $user = $this->senderApi->senderGetAccount();
                    if (!$user) {
                        update_option('sender_account_disconnected', true);
                        $error = $this->senderApi->getAccountRequestError();
                        $message = is_wp_error($error) ? $error->get_error_message()
                            : __('Could not verify your Sender account. Please try again.', 'sender-net-automated-emails');
                        add_action('admin_notices', [&$this, 'error_account_connected']);
                        do_action('admin_notices', $message);
                        return false;
                    }

                    if (isset($user->xRate)){
                        update_option('sender_account_disconnected', true);
                        add_action('admin_notices', [&$this, 'error_account_connected']);
                        do_action('admin_notices', 'Too many requests. Try again after 1 minute.');
                        return false;
                    }

                    update_option('sender_account_disconnected', false);
                    unset($updates[$name]);
                    continue;
                }

                if (in_array($name, ['sender_disable_campaign_attribution', 'sender_disable_form_view_tracking'], true) &&
                    !in_array($updates[$name], ['0', '1', 0, 1, false, true], true)) {
                    continue;
                }

                if ($name === Sender_PMPro::CONSENT_OPTION) {
                    Sender_PMPro::saveMapping($updates[$name]);
                    continue;
                }

                if ($name === 'sender_subscribe_to_newsletter_string'){
                    $sanitizedInput = sanitize_text_field(wp_unslash($updates[$name]));
                    if (strlen($sanitizedInput) > 255){
                        $sanitizedInput = substr($sanitizedInput, 0, 254);
                    }

                    update_option('sender_subscribe_to_newsletter_string', $sanitizedInput);
                    unset($updates[$name]);
                    continue;
                }

                if ($name === 'sender_wocommerce_sync' && !get_option('sender_allow_tracking')) {
                    continue;
                }
                update_option($name, $updates[$name]);
                if ($name === 'sender_account_disconnected' && !empty($updates[$name])) {
                    if (isset($_POST['delete-subscribers'])){
                        $this->senderApi->senderDeleteStore(true);
                    }else{
                        $this->senderApi->senderDeleteStore();
                    }

                    update_option('sender_store_register', false);
                }

                if ($name === 'sender_wocommerce_sync'){
                    if (!class_exists('Sender_WooCommerce')) {
                        require_once("Sender_WooCommerce.php");
                    }

                    new Sender_WooCommerce($this, true);
                }
            }
        }
    }

    private function senderSetupOptions()
    {
        foreach ($this->availableSettings as $name => $defaultValue) {
            if (!get_option($name)) {
                add_option($name, $defaultValue);
            }
        }
        return $this;
    }

    public function checkApiKey()
    {
        if (!$this->senderApiKey()) {
            update_option('sender_resource_key', false);
            return false;
        }

        $user = $this->senderApi->senderGetAccount();

        if (isset($user->xRate)) {
            return true;
        }

        if (isset($user->account)) {
            update_option('sender_account_title', $user->account->title);
            update_option('sender_account_plan_type', $user->account->active_plan->type);
        }

        return true;
    }

    public function error_account_connected($message)
    {
        echo '<div class="notice notice-error is-dismissible sender-notice-error">
      <p>' . $message . '</p>
      </div>';
    }

    public function senderIsWooEnabled()
    {
        return Sender_Helper::senderIsWooEnabled();
    }

    public function senderSetupWooCommerce()
    {
        if (!$this->senderIsWooEnabled()) {
            return $this;
        }

        if (get_option('sender_allow_tracking')) {

            if (!class_exists('Sender_Carts')) {
                require_once("Sender_Carts.php");
            }

            new Sender_Carts($this);
            require_once __DIR__ . '/Sender_Cart_Price_Sync.php';
            new Sender_Cart_Price_Sync($this->senderApi);
        }

        if (!class_exists('Sender_WooCommerce')) {
            require_once("Sender_WooCommerce.php");
        }

        new Sender_WooCommerce($this);

        return $this;
    }

    public function isCampaignAttributionDisabled()
    {
        return in_array(get_option('sender_disable_campaign_attribution'), ['1', 1, true], true);
    }

    public function isFormViewTrackingDisabled()
    {
        return in_array(get_option('sender_disable_form_view_tracking'), ['1', 1, true], true);
    }

    public function insertSdkScript($isAdmin = true)
    {
        $key = $this->senderApi->senderGetResourceKey();
        if (empty($key)) {
            return;
        }

        $options = array_filter([
            'disableAttribution' => $this->isCampaignAttributionDisabled(),
            'disableFormAnalytics' => $this->isFormViewTrackingDisabled(),
        ]);
        $script_url = $isAdmin
                ? 'https://cdn.sender.net/accounts_resources/universal.js?explicit=true'
                : 'https://cdn.sender.net/accounts_resources/universal.js';

        ob_start();
        ?>
        <script>
            (function (s, e, n, d, er) {
                s['Sender'] = er;
                s[er] = s[er] || function () {
                    (s[er].q = s[er].q || []).push(arguments)
                }, s[er].l = 1 * new Date();
                var a = e.createElement(n),
                    m = e.getElementsByTagName(n)[0];
                a.async = 1;
                a.src = d;
                m.parentNode.insertBefore(a, m)
            })(window, document, 'script', '<?php echo esc_url($script_url); ?>', 'sender');
            sender('<?php echo esc_js($key); ?>'<?php if ($options) { echo ', ' . wp_json_encode($options); } ?>);
        </script>
        <?php

        if (get_option('sender_allow_tracking') && $this->senderIsWooEnabled() && !is_admin()) {
            ?>
            <script>
                sender('trackVisitors');
            </script>
            <script id="sender-track-cart"></script>
            <script id="sender-update-cart"></script>
            <?php
        }

        $this->addSenderPluginVersion();

        echo ob_get_clean();
    }

    private function senderIsBlockEditorScreen()
    {
        if (!function_exists('get_current_screen')) {
            return false;
        }

        $screen = get_current_screen();

        return $screen && method_exists($screen, 'is_block_editor') && $screen->is_block_editor();
    }

    public function enqueueSenderWordpressJs()
    {
        wp_enqueue_script(Sender_Helper::SENDER_JS_FILE_NAME,
                plugins_url('js/sender-wordpress-plugin.js', __FILE__),
                array(),
                filemtime(plugin_dir_path(__FILE__) . 'js/sender-wordpress-plugin.js'),
                true
        );

        wp_localize_script(Sender_Helper::SENDER_JS_FILE_NAME, 'senderAjax', array('ajaxUrl' => admin_url('admin-ajax.php')));
    }

    public function subscriberVisitorCreationRegister($userId)
    {
        $this->queueRegistrationSync($userId, Sender_Helper::submittedNewsletterConsent());
    }

    public function subscriberVisitorCreationLogin($uname, $user)
    {
        $this->queueRegistrationSync($user->ID, Sender_Helper::submittedNewsletterConsent());
    }

    public function queueRegistrationSync($userId, ?bool $consent): void
    {
        if (!get_option('sender_subscribe_label')) {
            return;
        }

        if ($consent === true) {
            // Registration and automatic login can both report the same checkbox in one request.
            $site = get_current_blog_id();
            if (($this->registrationChoices[$site][$userId] ?? null) !== true
                && Sender_Registration_Consent_Sync::canStartExplicitOptIn($userId)) {
                $this->registrationChoices[$site][$userId] = true;
                // Queue the neutral refresh before delivery so a later opt-out survives a slow POST.
                Sender_Profile_Sync::registration($userId, null, true);
                $this->updateUserEmailMarketingConsentFromValue($userId, true);
                Sender_Registration_Consent_Sync::sendOptIn($userId);
            } else {
                Sender_Profile_Sync::registration($userId, null);
            }
            return;
        }
        if ($consent === false) {
            $site = get_current_blog_id();
            if (($this->registrationChoices[$site][$userId] ?? null) !== false) {
                $this->registrationChoices[$site][$userId] = false;
                Sender_Profile_Sync::registration($userId, false);
                $this->updateUserEmailMarketingConsentFromValue($userId, false);
                Sender_Registration_Consent_Sync::sendOptOut($userId);
            }
            return;
        }
        Sender_Profile_Sync::registration($userId, $consent);
    }

    public function retryRegistrationOptIn(): void
    {
        $userId = get_current_user_id();
        if ($userId && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
            && !isset($this->registrationChoices[get_current_blog_id()][$userId])) {
            Sender_Registration_Consent_Sync::retryOnVisit($userId);
        }
    }

    public function outputSenderTrackVisitorsScript()
    {
        if (!is_user_logged_in()) {
            return;
        }

        $user = wp_get_current_user();
        $pending = Sender_Profile_Sync::claim($user->ID);
        if ($pending === null) {
            return;
        }
        do_action('sender_track_user_action', $pending);
        wp_localize_script(Sender_Helper::SENDER_JS_FILE_NAME, 'senderTrackVisitorData',
            Sender_Helper::trackVisitorData(strtolower($user->user_email)));
    }

    private function addSenderPluginVersion() {
        $version = $this->getVersionPlugin();
        if ($version) {
            $pluginVersion = 'Sender.net ' . esc_attr($version);
            ?>
            <meta name="generator" content="<?php echo $pluginVersion; ?>"/>
            <?php
        }
    }

    private function getVersionPlugin()
    {
        $pluginData = get_plugin_data($this->senderBaseFile);
        if (!empty($pluginData) && isset($pluginData['Version'])) {
            return $pluginData['Version'];
        }
        return false;
    }

    public function senderRegisterFormsWidget()
    {
        if (!class_exists('Sender_Forms_Widget')) {
            require_once("Sender_Forms_Widget.php");
        }

        register_widget('Sender_Forms_Widget');

        if (!class_exists('Sender_Forms_Block') && !is_customize_preview()) {
            require_once("Sender_Forms_Block.php");
        }

        add_shortcode('sender-form', [$this,'sender_form_shortcode']);
    }

    public function sender_form_shortcode($atts)
    {
        $atts = shortcode_atts(
                array(
                        'id' => ''
                ),
                $atts,
                'sender-form'
        );

        $form_id = esc_attr($atts['id']);
        if (empty($form_id)) {
            return '';
        }

        ob_start();
        echo '<div class="sender-form-field" data-sender-form-id="' . esc_attr($form_id) . '"></div>';

        add_action('wp_print_footer_scripts', function() use ($form_id) {
            echo '<script>
            setTimeout(() => {
                if (typeof senderForms !== "undefined") {
                    senderForms.render("' . esc_attr($form_id) . '");
                }
            }, 1000);
        </script>';
        }, 20);

        return ob_get_clean();
    }

    public function senderAddPluginLinks($links)
    {

        $additionalLinks = [
                '<a href="' . admin_url('admin.php?page=sender-settings') . '">Settings</a>',
        ];

        return array_merge($links, $additionalLinks);
    }

    private function senderApiKey()
    {
        return get_option('sender_api_key');
    }

    private function senderCreateSettingsTemplates()
    {
        if (!class_exists('Sender_Templates_Loader')) {
            require_once(dirname($this->senderBaseFile) . "/templates/Sender_Templates_Loader.php");
        }

        new Sender_Templates_Loader($this);
    }

    private function senderEnqueueStyles()
    {
        add_action('admin_init', [&$this, 'senderInitStyles']);
    }

    public function senderInitStyles()
    {
        $version = $this->getVersionPlugin();
        $stylesheetPath = plugin_dir_path($this->senderBaseFile) . 'styles/settings.css';
        if (is_file($stylesheetPath)) {
            $version .= '.' . filemtime($stylesheetPath);
        }
        wp_enqueue_style('sender-styles', plugin_dir_url($this->senderBaseFile) . 'styles/settings.css', [], $version);
    }

    public function senderHandleAddStore()
    {
        if ($this->senderIsWooEnabled()) {
            $store = $this->senderApi->senderAddStore();

            if (isset($store->data, $store->data->id)) {
                update_option('sender_store_register', $store->data->id);
                update_option('sender_wocommerce_sync', false);
                if (!class_exists('Sender_WooCommerce')) {
                    require_once("Sender_WooCommerce.php");
                }

                new Sender_WooCommerce($this, true);
            }
        }
    }

    public function senderAddWebhooks()
    {
        if (!class_exists("Sender_Webhooks")) {
            require_once("Sender_Webhooks.php");
        }

        new Sender_Webhooks($this);
    }

    public function getAvailableSettings()
    {
        return $this->availableSettings;
    }

    public function installSiteTables(): void
    {
        $repository = new Sender_Repository();
        $installed = is_multisite() ? $repository->ensureSiteTables() : $repository->senderCreateTables();
        $this->recordSiteTableResult($installed);
    }

    public function maybeUpgradeSiteTables(): void
    {
        $copiedOrUninitialized = is_multisite()
            && (int) get_option('sender_schema_site_id') !== get_current_blog_id();
        if (get_option('sender_plugin_version') === SENDER_PLUGIN_VERSION && !$copiedOrUninitialized) {
            return;
        }
        $retryAfter = (int) get_option('sender_schema_retry_after');
        if ($retryAfter > time() || ($retryAfter && self::schemaRetriesPaused()
            && !doing_action('load-toplevel_page_sender-settings'))) {
            return;
        }

        $this->runMaintenanceTask();
        $repository = new Sender_Repository();
        $installed = $repository->upgradeSiteTables();
        $this->recordSiteTableResult($installed);
    }

    public static function schemaRetriesPaused(): bool
    {
        return get_option('sender_schema_manual_retry') === get_current_blog_id() . ':' . SENDER_PLUGIN_VERSION;
    }

    private function recordSiteTableResult(bool $installed): void
    {
        if (!$installed) {
            $alreadyFailed = (bool) get_option('sender_schema_retry_after');
            $retryAfter = time() + 5 * MINUTE_IN_SECONDS;
            if ($alreadyFailed) {
                update_option('sender_schema_manual_retry', get_current_blog_id() . ':' . SENDER_PLUGIN_VERSION, false);
            }
            update_option('sender_schema_retry_after', $retryAfter, false);
            // A failed reactivation must supersede this site's previous successful setup.
            if (get_option('sender_plugin_version') === SENDER_PLUGIN_VERSION) {
                delete_option(is_multisite() ? 'sender_schema_site_id' : 'sender_plugin_version');
            }
            if (!$alreadyFailed && $this->networkInstaller) {
                $this->networkInstaller->scheduleSiteRetry($retryAfter);
            }
            return;
        }
        update_option('sender_plugin_version', SENDER_PLUGIN_VERSION);
        if (is_multisite()) {
            update_option('sender_schema_site_id', get_current_blog_id());
        }
        delete_option('sender_schema_retry_after');
        delete_option('sender_schema_manual_retry');
    }

    private function runMaintenanceTask(): void
    {
        if (!get_option('sender_maintenance_task_done')) {
            //Fix legacy sender_allow_tracking value
            if (get_option('sender_allow_tracking') === 'sender_allow_tracking') {
                update_option('sender_allow_tracking', '1');
            }

            //Remove deprecated option sender_account_message
            if (get_option('sender_account_message') !== false) {
                delete_option('sender_account_message');
            }

            update_option('sender_maintenance_task_done', 1);
        }
    }

    /**
     * Update email marketing consent from a boolean-like value.
     *
     * @param int  $userId
     * @param mixed $value  Expected: 1|0|'1'|'0'|true|false
     */
    public function updateUserEmailMarketingConsentFromValue(int $userId, $value): void
    {
        $isSubscribed = ((int) $value === 1);

        $status = $isSubscribed ? Sender_Helper::SUBSCRIBED : Sender_Helper::UNSUBSCRIBED;

        update_user_meta(
                $userId,
                Sender_Helper::EMAIL_MARKETING_META_KEY,
                Sender_Helper::generateEmailMarketingConsent($status)
        );
        update_user_meta($userId, 'sender_newsletter', $isSubscribed ? 1 : 0);
    }



}
