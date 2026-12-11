<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once 'Sender_Helper.php';

class Sender_Webhooks
{
    public $sender;

    //Webhook url formation
    const WEBHOOK_NAMESPACE = 'sender-automated-emails/v2';
    const WEBHOOK_HANDLER = '/webhook_handler';

    #Topics
    const TOPIC_IMPORT_SHOP_DATA = 'import-shop-data';
    const TOPIC_UPDATE_CUSTOMER_BY_ID = 'update-customer-by-id';
    const TOPIC_UPDATE_CUSTOMER_BY_EMAIL = 'update-customer-by-email';
    const TOPIC_DELETE_STORE = 'delete-store';
    const TOPIC_GET_CUSTOMERS_BY_ID = 'get-customers-by-id';
    const TOPIC_GET_CUSTOMERS_BY_EMAIL = 'get-customers-by-email';
    const TOPIC_PLUGIN_VERSION = 'get-plugin-version';
    const TOPIC_SHOP_SYNC_STATUS = 'get-shop-sync-status';
    const TOPIC_CANCEL_SHOP_SYNC = 'cancel-shop-sync';
    const TOPIC_RESUME_CART_RECOVERY_UPDATE = 'resume-cart-recovery-update';

    public function __construct($sender)
    {
        $this->sender = $sender;
        add_action('rest_api_init', [$this, 'sender_register_webhook_topic_handler']);
        add_filter('rest_post_dispatch', [$this, 'diagnoseMissingWebhookRoute'], 10, 3);
    }

    private function hasCallbackKey($request): bool
    {
        $receivedApiKey = $request->get_header('sender-api-key');
        $storedApiKey = get_option('sender_api_key');

        return is_string($storedApiKey) && $storedApiKey !== '' && is_string($receivedApiKey)
            && hash_equals($storedApiKey, $receivedApiKey);
    }

    public function webhook_permission_callback($request)
    {
        if ($this->hasCallbackKey($request)) return true;
        $data = $request->get_json_params();
        return isset($data['sender_resource_key'], $data['topic']) && $data['topic'] === self::TOPIC_PLUGIN_VERSION;
    }

    /** A routing failure never enters sender_webhook_handler(). */
    public function diagnoseMissingWebhookRoute($response, $server, $request)
    {
        $route = '/' . self::WEBHOOK_NAMESPACE . self::WEBHOOK_HANDLER;
        if ($request->get_route() !== $route || $response->get_status() !== 404
            || $request->get_header('x-sender-route-debug') !== '1') return $response;
        $data = $response->get_data();
        if (($data['code'] ?? null) !== 'rest_no_route' || !$this->hasCallbackKey($request)) return $response;

        $routes = $server->get_routes();
        $postRegistered = false;
        foreach ($routes[$route] ?? [] as $endpoint) {
            if (!empty($endpoint['methods']['POST'])) $postRegistered = true;
        }
        $method = $request->get_method();
        $data['sender_route_debug'] = [
            'method' => in_array($method, ['GET', 'HEAD', 'POST', 'OPTIONS', 'PUT', 'PATCH', 'DELETE'], true) ? $method : 'other',
            'post_registered' => $postRegistered,
            'body_bytes' => strlen((string) $request->get_body()),
        ];
        $response->set_data($data);
        $response->header('Cache-Control', 'private, no-store');
        return $response;
    }

    public function sender_register_webhook_topic_handler()
    {
        register_rest_route(self::WEBHOOK_NAMESPACE, self::WEBHOOK_HANDLER, [
            'methods' => 'POST',
            'callback' => [$this, 'sender_webhook_handler'],
            'permission_callback' => [$this, 'webhook_permission_callback'],
        ]);
    }

    public function sender_webhook_handler(WP_REST_Request $request)
    {
        $data = $this->webhookData($request);
        if (!isset($data['topic'])) {
            // Authentication already ran. Report transport metadata, never the
            // callback body, keys, customer details or arbitrary header values.
            return new WP_REST_Response(['error' => 'Field topic is required.', 'transport' => [
                'json_content_type' => $request->is_json_content_type(),
                'body_bytes' => strlen((string) $request->get_body()),
            ]], 404);
        }

        try {
            switch ($data['topic']) {
                case self::TOPIC_IMPORT_SHOP_DATA:
                    return $this->import_shop_data_callback();
                case self::TOPIC_UPDATE_CUSTOMER_BY_ID:
                    return $this->update_customer_by_id($data);
                case self::TOPIC_UPDATE_CUSTOMER_BY_EMAIL:
                    return $this->update_customer_by_email($data);
                case self::TOPIC_DELETE_STORE:
                    return $this->delete_store();
                case self::TOPIC_GET_CUSTOMERS_BY_ID:
                    return $this->get_customers_by_id($data);
                case self::TOPIC_GET_CUSTOMERS_BY_EMAIL:
                    return $this->get_customers_by_email($data);
                case self::TOPIC_PLUGIN_VERSION:
                    return $this->get_plugin_version();
                case self::TOPIC_SHOP_SYNC_STATUS:
                    require_once __DIR__ . '/Sender_Shop_Sync_Support.php';
                    return Sender_Shop_Sync_Support::status();
                case self::TOPIC_CANCEL_SHOP_SYNC:
                    require_once __DIR__ . '/Sender_Shop_Sync_Support.php';
                    return Sender_Shop_Sync_Support::cancel($data);
                case self::TOPIC_RESUME_CART_RECOVERY_UPDATE:
                    require_once __DIR__ . '/Sender_Shop_Sync_Support.php';
                    return Sender_Shop_Sync_Support::resumeCartRecoveryUpdate($this->sender->senderApi);
                default:
                    return new WP_REST_Response(['error' => 'Invalid webhook topic.'], 400);
            }
        } catch (Throwable $e) {
            return new WP_REST_Response(['error' => 'Exception occurred while handling topic: ' . $e->getMessage()], 500);
        }
    }

    private function webhookData(WP_REST_Request $request): array
    {
        $data = $request->get_json_params();
        if (is_array($data)) return $data;
        // Some hosts alter Content-Type metadata. Keep accepting only a JSON
        // body, with the same permission checks; never read topics from the URL.
        $data = json_decode((string) $request->get_body(), true);
        return is_array($data) ? $data : [];
    }

    public function import_shop_data_callback()
    {
        if (!get_option('sender_allow_tracking')) {
            // A disabled sync is an expected outcome for Sender's queue consumer.
            return new WP_REST_Response(['status' => 'skipped', 'code' => 'tracking_disabled',
                'message' => 'Enable tracking in WordPress before syncing with Sender.'], 200);
        }
        if (!has_action('sender_schedule_sync_cron_job')) {
            return new WP_REST_Response(['error' => 'Shop sync handler is unavailable.'], 503);
        }
        $previousState = Sender_Helper::getSyncState();
        if ($previousState['status'] === 'cancelling') {
            return new WP_REST_Response(['error' => 'The previous sync is still stopping.'], 409);
        }
        update_option('sender_wocommerce_sync', false);
        // Pass the delay explicitly: do_action without arguments supplies an empty string.
        do_action('sender_schedule_sync_cron_job', 5);

        $state = Sender_Helper::getSyncState();
        $scheduled = Sender_Helper::nextSyncEvent($state);
        $completedNewJob = $state['status'] === 'completed' && $state !== $previousState;
        if ($state['status'] !== 'running' && !$completedNewJob
            && !($state['status'] === 'queued' && $scheduled)) {
            return new WP_REST_Response(['error' => 'Shop sync could not be scheduled.'], 503);
        }

        $newJob = !empty($state['job_id']) && ($state['job_id'] !== ($previousState['job_id'] ?? null));
        $message = __('Started importing wordpress shop data');
        if (!$newJob && in_array($state['status'], ['running', 'queued'], true)) {
            $message = $state['status'] === 'running' ? __('Shop sync is already running.') : __('Shop sync is already queued.');
        }
        $response = ['message' => $message, 'job_id' => $state['job_id'] ?? null,
            'status' => $state['status'], 'started_new_job' => $newJob];
        return new WP_REST_Response($response, 200);
    }

    public function delete_store()
    {
        update_option('sender_store_register', false);
        update_option('sender_account_disconnected', true);

        $response = ['message' => __('Store removed.')];
        return new WP_REST_Response($response, 200);
    }

    public function update_customer_by_id($data)
    {
        if (!isset($data['id'])) {
            return new WP_REST_Response(['error' => 'Field id is required.'], 400);
        }

        $customer_id = (int) $data['id'];
        $customer = get_user_by('id', $customer_id);

        if (!$customer) {
            return new WP_Error('customer_not_found', __('Customer not found.'), ['status' => 404]);
        }

        $meta_fields = ['first_name', 'last_name', 'phone', Sender_Helper::EMAIL_MARKETING_META_KEY];

        foreach ($meta_fields as $field) {
            if ($field === Sender_Helper::EMAIL_MARKETING_META_KEY) {
                if (isset($data['email_marketing_consent']['state'])) {
                    // A neutral profile sync can echo Sender's pre-registration status.
                    // An explicit unsubscribe must still take precedence over a queued opt-in.
                    if ($data[$field]['state'] === Sender_Helper::NOT_SUBSCRIBED
                        && Sender_Registration_Consent_Sync::hasPendingOptIn($customer_id)) {
                        continue;
                    }
                    // A profile echo (including one already showing unsubscribed) must
                    // not replace the local decision that identifies a pending store update.
                    if (in_array($data[$field]['state'], [Sender_Helper::SUBSCRIBED, Sender_Helper::NOT_SUBSCRIBED, Sender_Helper::UNSUBSCRIBED], true)
                        && Sender_Registration_Consent_Sync::hasPendingOptOut($customer_id)) {
                        continue;
                    }
                    update_user_meta($customer_id, Sender_Helper::EMAIL_MARKETING_META_KEY, $data['email_marketing_consent']);
                    update_user_meta($customer_id, 'sender_newsletter', $this->sender_email_status_as_boolean($data['email_marketing_consent']['state']));
                }
                continue;
            }

            if (isset($data[$field])) {
                update_user_meta($customer_id, $field, sanitize_text_field($data[$field]));
            }
        }

        $response = ['message' => __('Customer information updated.')];
        return new WP_REST_Response($response, 200);
    }

    public function update_customer_by_email($data)
    {
        if (empty($data['email'])) {
            return new WP_REST_Response(['error' => 'Field email is required.'], 400);
        }

        $customer_email = sanitize_email($data['email']);
        $customer = get_user_by('email', $customer_email);

        if (!$customer) {
            $orders = function_exists('wc_get_orders') ? wc_get_orders([
                'billing_email' => $customer_email, 'type' => 'shop_order',
                'limit' => 1, 'orderby' => 'ID', 'order' => 'DESC',
            ]) : [];
            $order = $orders ? reset($orders) : false;
            if (!$order) return new WP_REST_Response(['error' => 'Customer not found'], 404);
            foreach (['first_name', 'last_name', 'phone'] as $field) {
                if (isset($data[$field])) {
                    $order->{'set_billing_' . $field}(sanitize_text_field($data[$field]));
                }
            }
            if (isset($data[Sender_Helper::EMAIL_MARKETING_META_KEY])) {
                $order->update_meta_data(Sender_Helper::EMAIL_MARKETING_META_KEY, $data[Sender_Helper::EMAIL_MARKETING_META_KEY]);
            }
            $order->save();
        } else {
            $data['id'] = $customer->ID;
            return $this->update_customer_by_id($data);
        }

        $response = ['message' => __('Customer information updated.')];
        return new WP_REST_Response($response, 200);
    }

    public function get_customers_by_id($data)
    {
        if (empty($data['customer_ids']) || !is_array($data['customer_ids'])) {
            return new WP_REST_Response(['error' => 'Field customer_ids is required.'], 400);
        }

        $customerIds = array_map('intval', $data['customer_ids']);

        if (empty($customerIds)){
            return new WP_REST_Response(['error' => 'No customer id provided'], 404);
        }

        $args = [
            'include' => $customerIds,
            'order' => 'DESC',
        ];

        $customer_query = new WP_User_Query($args);
        $customer_objects = $customer_query->get_results();

        $customers = [];
        foreach ($customer_objects as $customer_object) {
            $email = $customer_object->user_email;
            $firstname = $customer_object->first_name;
            $lastname = $customer_object->last_name;
            $emailConsent = get_user_meta($customer_object->ID, Sender_Helper::EMAIL_MARKETING_META_KEY, true);

            $customer_data = [
                'id' => $customer_object->ID,
                'email' => $email,
                Sender_Helper::EMAIL_MARKETING_META_KEY => $emailConsent,
                'firstname' => $firstname,
                'lastname' => $lastname,
            ];

            $customers[] = $customer_data;
        }

        if (empty($customers)){
            return new WP_REST_Response(['error' => 'Customers not found'], 404);
        }

        $response = ['customers' => $customers];
        return new WP_REST_Response($response, 200);
    }

    public function get_customers_by_email($data)
    {
        if (empty($data['emails']) || !is_array($data['emails'])) {
            return new WP_REST_Response(['error' => 'Field emails is required.'], 400);
        }

        $customer_emails = array_unique(array_filter(array_map(static function ($email) {
            return is_string($email) ? sanitize_email(strtolower($email)) : '';
        }, $data['emails'])));

        if (empty($customer_emails)) {
            return new WP_REST_Response(['error' => 'No valid email provided'], 400);
        }

        $customers = [];
        foreach ($customer_emails as $email) {
            // Read the same profile that update_customer_by_email writes.
            $customer = get_user_by('email', $email);
            if ($customer) {
                $firstname = $customer->first_name;
                $lastname = $customer->last_name;
                $emailConsent = get_user_meta($customer->ID, Sender_Helper::EMAIL_MARKETING_META_KEY, true);
            } else {
                // One guest profile per email, from the latest order in the active Woo storage.
                $orders = function_exists('wc_get_orders') ? wc_get_orders([
                    'billing_email' => $email, 'type' => 'shop_order',
                    'limit' => 1, 'orderby' => 'ID', 'order' => 'DESC',
                ]) : [];
                $order = $orders ? reset($orders) : false;
                if (!$order) continue;
                $firstname = $order->get_billing_first_name();
                $lastname = $order->get_billing_last_name();
                $emailConsent = $order->get_meta(Sender_Helper::EMAIL_MARKETING_META_KEY, true);
            }

            $customers[] = [
                'email' => $email,
                Sender_Helper::EMAIL_MARKETING_META_KEY => $emailConsent,
                'firstname' => $firstname,
                'lastname' => $lastname,
            ];
        }

        if (empty($customers)){
            return new WP_REST_Response(['error' => 'Customer not found'], 404);
        }

        $response = ['customers' => $customers];
        return new WP_REST_Response($response, 200);
    }

    public function sender_email_status_as_boolean($status = null)
    {
        if ($status === Sender_Helper::SUBSCRIBED) {
            return 1;
        }

        if ($status === Sender_Helper::UNSUBSCRIBED) {
            return 0;
        }

        if ($status === Sender_Helper::NOT_SUBSCRIBED) {
            return '';
        }
    }

    public function get_plugin_version()
    {
        if (!function_exists('get_plugin_data')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $plugin_version = '';
        $plugin_file_path = plugin_dir_path(__FILE__) . '../sender.php';
        if (file_exists($plugin_file_path)) {
            $plugin_data = get_plugin_data($plugin_file_path);
            if (!empty($plugin_data['Version'])) {
                $plugin_version = $plugin_data['Version'];
            }
        }

        return new WP_REST_Response($plugin_version, 200);
    }

}
