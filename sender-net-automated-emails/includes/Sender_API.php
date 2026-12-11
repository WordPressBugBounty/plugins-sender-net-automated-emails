<?php

if (!defined('ABSPATH')) {
    exit;
}

require_once 'Sender_Helper.php';

class Sender_API
{
    private const CONFIG_REQUEST_TIMEOUT = 20;
    private const EXPORT_REQUEST_TIMEOUT = 30;
    public const SHOP_EXPORT_REQUEST_TIMEOUT = self::EXPORT_REQUEST_TIMEOUT;

    private $senderBaseUrl = 'https://api.sender.net/v2/';
    private $senderStatsBaseUrl = 'https://stats.sender.net/commerce/';
    private $accountRequestError = null;
    // The opt-in worker and the profile/SDK hooks use different API instances in one request.
    private static $unavailableResourceKey = [];
    private $cartRecoveryRequestError = [];

    public function getCartRecoveryRequestError()
    {
        return $this->cartRecoveryRequestError;
    }

    private function recordCartRecoveryResponse($response, $expectedStatus)
    {
        $status = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        // Never retain response bodies, transport messages, headers or recovery credentials.
        $this->cartRecoveryRequestError = [
            'reason' => is_wp_error($response) ? 'transport_error'
                : ($status === $expectedStatus ? 'invalid_response' : 'http_error'),
            'http_status' => $status,
        ];
    }

    public function __construct()
    {
        if( !function_exists('get_plugin_data') ){
            require_once( ABSPATH . 'wp-admin/includes/plugin.php' );
        }
    }

    public function senderPluginVersionUserAgent($user_agent)
    {
        $plugin_version = '';
        $plugin_file_path = plugin_dir_path(__FILE__) . '../sender.php';
        if (file_exists($plugin_file_path)) {
            $plugin_data = get_plugin_data($plugin_file_path);
            if (!empty($plugin_data['Version'])) {
                $plugin_version = $plugin_data['Version'];
            }
        }

        $user_agent .= '; Sender/' . $plugin_version;
        return $user_agent;
    }

    public function senderGetBaseArguments()
    {
        return [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'Authorization' => 'Bearer ' . get_option('sender_api_key'),
            ],
        ];
    }

    public function senderBaseRequestArguments($delete = false)
    {
        if ($delete) {
            return array_merge($this->senderGetBaseArguments(), ['method' => 'DELETE']);
        }

        return $this->senderGetBaseArguments();
    }

    private function senderConfigRequestArguments($delete = false)
    {
        return array_merge($this->senderBaseRequestArguments($delete), [
            'timeout' => self::CONFIG_REQUEST_TIMEOUT,
        ]);
    }

    private function sender_remote_request($url, $args = []) {
        add_filter('http_headers_useragent', [$this, 'senderPluginVersionUserAgent']);
        try {
            return wp_remote_request($url, $args);
        } finally {
            remove_filter('http_headers_useragent', [$this, 'senderPluginVersionUserAgent']);
        }
    }

    private function sender_remote_post($url, $args = []) {
        add_filter('http_headers_useragent', [$this, 'senderPluginVersionUserAgent']);
        try {
            return wp_remote_post($url, $args);
        } finally {
            remove_filter('http_headers_useragent', [$this, 'senderPluginVersionUserAgent']);
        }
    }

    public function senderGetAccount()
    {
        $account = $this->fetchAccount($this->senderConfigRequestArguments());
        if (isset($account->account)) {
            $this->cacheAccountResourceKey($account);
        }
        return $account;
    }

    private function fetchAccount(array $args)
    {
        $this->accountRequestError = null;
        $data = $this->sender_remote_request($this->senderBaseUrl . 'users', $args);

        if (is_wp_error($data)) {
            $this->accountRequestError = new WP_Error('sender_connection_failed',
                __('Could not connect to Sender. Please try again.', 'sender-net-automated-emails'));
            return false;
        }

        $response = $this->senderBuildResponse($data);
        if (wp_remote_retrieve_response_code($data) === 401) {
            $this->accountRequestError = new WP_Error('sender_invalid_api_key',
                __('Incorrect API key.', 'sender-net-automated-emails'));
            return false;
        }
        if (isset($response->xRate)) {
            return $response;
        }
        if (!is_object($response) || !isset($response->account) || !is_object($response->account)) {
            $this->accountRequestError = new WP_Error('sender_account_verification_failed',
                __('Could not verify your Sender account. Please try again.', 'sender-net-automated-emails'));
            return false;
        }

        return $response;
    }

    public function getAccountRequestError()
    {
        return $this->accountRequestError;
    }

    public function senderGetForms()
    {
        $data = $this->sender_remote_request(
            $this->senderBaseUrl . 'forms?type=embed&is_active=1&limit=100',
            $this->senderConfigRequestArguments()
        );

        return $this->senderBuildResponse($data);
    }

    public function senderGetGroups()
    {
        $page = 1;
        $allGroups = [];

        do {
            $data = $this->sender_remote_request(
                $this->senderBaseUrl . 'tags?limit=1000&page=' . $page,
                $this->senderConfigRequestArguments()
            );

            $response = $this->senderBuildResponse($data);
            if (!isset($response->data)){
                return false;
            }
            if (isset($response->data)) {
                $allGroups = array_merge($allGroups, $response->data);
            }

            $page++;
        } while ($page <= $response->meta->last_page);

        return $allGroups;
    }

    public function senderGetCart($cartHash)
    {
        $data = $this->sender_remote_request(
            $this->senderStatsBaseUrl . 'carts/' . $cartHash,
            $this->senderBaseRequestArguments()
        );
        return $this->senderBuildStatsResponse($data);
    }

    public function senderDeleteCart($wpCartId)
    {
        $data = ['resource_key' => $this->senderGetResourceKey()];
        $storeId = get_option('sender_store_register');
        if ($storeId) {
            $data['store_id'] = (string) $storeId;
        }
        $params = array_merge($this->senderBaseRequestArguments(true), ['body' => json_encode($data)]);
        $response = $this->sender_remote_request(
            $this->senderStatsBaseUrl . 'carts/' . $wpCartId,
            $params
        );

        return $this->senderBuildStatsResponse($response);
    }

    public function senderUpdateCart(array $cartParams)
    {
        $cartParams['resource_key'] = $this->senderGetResourceKey();
        $params = array_merge($this->senderBaseRequestArguments(), ['body' => json_encode($cartParams), 'method' => 'PATCH']);

        $response = $this->sender_remote_request(
            $this->senderStatsBaseUrl . 'carts/' . $cartParams['external_id'],
            $params
        );

        return $this->senderBuildStatsResponse($response);
    }

    /**
     * A boolean in $checkoutData['newsletter'] conveys the current user's email choice.
     * Passing null, or supplying the key for another user, omits newsletter from the request.
     * Omitting the key allows the usual fallback to the submitted checkbox or saved consent.
     */
    public function senderTrackRegisteredUsers($userId, array $checkoutData = [])
    {
        $user = get_userdata($userId);
        if (!$user) {
            return;
        }

        if (isset($user->user_email)) {
            $data = $this->registeredContactData($user, $this->senderGetResourceKey());
            $data['ip_address'] = Sender_Helper::normalizeIpToIpv4(WC_Geolocation::get_ip_address());
            $hasCheckoutPhone = (int) $userId === get_current_user_id() && array_key_exists('phone', $checkoutData);
            $phone = $hasCheckoutPhone ? $checkoutData['phone'] : get_user_meta($userId, 'billing_phone', true);

            if (!empty($phone)){
                $data['phone'] = $phone;
            }

            if ((int) $userId === get_current_user_id()) {
                foreach (['firstname', 'lastname'] as $field) {
                    if (isset($checkoutData[$field])) {
                        $data[$field] = $checkoutData[$field];
                    }
                }
            }

            if (array_key_exists('newsletter', $checkoutData)) {
                // A neutral contact sync must not replay a saved marketing preference.
                if ((int) $userId === get_current_user_id() && $checkoutData['newsletter'] !== null) {
                    $data['newsletter'] = (bool) $checkoutData['newsletter'];
                }
            } elseif ((int) $userId === get_current_user_id() && isset($_POST['sender_newsletter'])) {
                // A callback can still carry older consent while checkout is running.
                // Never let it override this customer's explicitly submitted choice.
                $newsletter = Sender_Helper::submittedNewsletterConsent();
                if ($newsletter !== null) {
                    $data['newsletter'] = $newsletter;
                }
            } elseif ($emailConsent = get_user_meta($userId, Sender_Helper::EMAIL_MARKETING_META_KEY, true)) {
                if (isset($emailConsent['state']) && $emailConsent['state'] === Sender_Helper::SUBSCRIBED) {
                    $data['newsletter'] = true;
                }
            }

            return $this->senderSaveTrackedSubscriber($data, true);
        }
    }

    /** Return true on acknowledgement, false on delivery failure, or null if the claim was superseded. */
    public function sendRegistrationEmailOptIn(WP_User $user, bool $foreground, callable $claimIsCurrent): ?bool
    {
        return $this->sendRegistrationEmailConsent($user, true, $foreground, $claimIsCurrent);
    }

    public function sendRegistrationEmailConsent(WP_User $user, bool $subscribe, bool $foreground, callable $claimIsCurrent): ?bool
    {
        $key = $this->cachedResourceKey();
        // Spend at most two seconds of HTTP timeout on a signup or page visit.
        // On a cache miss split that budget between account lookup and delivery.
        $timeout = $key === '' ? 1 : 2;
        if ($key === '') {
            $args = $this->senderConfigRequestArguments();
            if ($foreground) {
                $args['timeout'] = 1;
                $args['redirection'] = 0;
            }
            $key = $this->cacheAccountResourceKey($this->fetchAccount($args));
            if ($key === '' && $foreground) {
                self::$unavailableResourceKey[get_current_blog_id()] = get_option('sender_api_key');
            }
        }
        if ($key === '') {
            return $claimIsCurrent() ? false : null;
        }
        $data = $subscribe ? $this->registeredContactData($user, $key) : [];
        if (!$claimIsCurrent()) {
            return null;
        }
        $options = ['timeout' => $foreground ? $timeout : 5, 'redirection' => 0];
        if (!$subscribe) {
            // create_subscriber leaves an existing marketing subscription active on false.
            $response = $this->sendCustomerUpdate(['subscriber_status' => Sender_Helper::UPDATE_STATUS_UNSUBSCRIBED],
                $user->user_email, $key, $options);
            return !empty($response->success);
        }
        $data['newsletter'] = true;
        $response = $this->senderSaveTrackedSubscriber($data, true, $options);
        return !empty($response->subscriber_id);
    }

    private function registeredContactData($user, string $resourceKey): array
    {
        $data = [
            'resource_key' => $resourceKey,
            'email' => $user->user_email,
            'firstname' => !empty($user->first_name) ? $user->first_name : get_user_meta($user->ID, 'billing_first_name', true),
            'lastname' => !empty($user->last_name) ? $user->last_name : get_user_meta($user->ID, 'billing_last_name', true),
            'store_id' => get_option('sender_store_register') ?: '',
            'customer_id' => $user->ID,
        ];

        $list = '';
        $roles = (array) ($user->roles ?? []);
        $mappingEnabled = get_option('sender_enable_role_group_mapping');
        $map = (array) get_option('sender_role_group_map') ?: [];

        if ($mappingEnabled) {
            foreach ($roles as $r) {
                if (!empty($map[$r])) {
                    $list = trim($map[$r]);
                    break;
                }
            }

            if (empty($list)) {
                $list = get_option('sender_registration_list');
            }
        } else {
            $list = get_option('sender_registration_list');
        }

        if (!empty($list)) {
            $data['list_id'] = $list;
        }
        return $data;
    }

    public function senderTrackNotRegisteredUsers($userData, bool $checkout = false)
    {
        if (isset($userData['email'])) {
            $userData['store_id'] = get_option('sender_store_register') ?: '';
            $userData['ip_address'] = Sender_Helper::normalizeIpToIpv4(WC_Geolocation::get_ip_address());
            $userData['resource_key'] = $this->senderGetResourceKey();

            if (isset($userData['newsletter'])) {
                $userData['newsletter'] = (bool) $userData['newsletter'];
            }

            return $this->senderSaveTrackedSubscriber($userData, $checkout);
        }
    }

    private function senderSaveTrackedSubscriber(array $data, bool $emailOnlyConsent, array $requestOptions = [])
    {
        if (empty($data['resource_key'])) {
            return false;
        }
        // The commerce endpoint treats newsletter=true plus a phone as SMS marketing opt-in.
        if ($emailOnlyConsent && !empty($data['phone']) && !empty($data['newsletter'])) {
            $emailData = $data;
            unset($emailData['phone']);
            $response = $this->senderSaveTrackedSubscriber($emailData, false, $requestOptions);
            if (empty($response->subscriber_id)) {
                return $response;
            }
            unset($data['newsletter']);
        }

        $params = array_merge($this->senderBaseRequestArguments(), $requestOptions, ['body' => json_encode($data)]);
        $response = $this->sender_remote_post($this->senderStatsBaseUrl . 'create_subscriber', $params);
        return $this->senderBuildStatsResponse($response);
    }

    public function senderTrackRegisterUserCallback($userId)
    {
        $this->senderApiShutdownCallback('senderTrackRegisteredUsers', $userId);
    }

    public function senderApiShutdownCallback($callback, $params)
    {
        register_shutdown_function([$this, $callback], $params);
    }

    public function senderApiShutdownCallbackMulti($callback, array $params)
    {
        register_shutdown_function(function() use ($callback, $params) {
            call_user_func_array([$this, $callback], $params);
        });
    }

    public function senderGetResourceKey()
    {
        $key = $this->cachedResourceKey();
        if ($key !== '') {
            return $key;
        }
        if (isset(self::$unavailableResourceKey[get_current_blog_id()])
            && self::$unavailableResourceKey[get_current_blog_id()] === get_option('sender_api_key')) {
            return '';
        }
        return $this->cacheAccountResourceKey($this->fetchAccount($this->senderConfigRequestArguments()));
    }

    private function cachedResourceKey(): string
    {
        $key = get_option('sender_resource_key');
        return is_string($key) ? trim($key) : '';
    }

    private function cacheAccountResourceKey($account): string
    {
        $key = $account->account->resource_key ?? null;
        if (!is_string($key) || trim($key) === '') {
            if (isset($account->account)) {
                delete_option('sender_resource_key');
            }
            return '';
        }
        $key = trim($key);
        unset(self::$unavailableResourceKey[get_current_blog_id()]);
        update_option('sender_resource_key', $key);
        return $key;
    }

    private function senderBuildResponse($response)
    {
        $responseCode = wp_remote_retrieve_response_code($response);
        if (is_wp_error($response) || $responseCode != 200) {
            if ($responseCode == 429) {
                set_transient(Sender_Helper::TRANSIENT_SENDER_X_RATE,true, 60);
                return json_decode(json_encode(['xRate' => true]));
            }

            //Handle 401 unathorized response
            if ($responseCode === 401) {
                update_option('sender_api_key', false);
                update_option('sender_account_disconnected', true);
            }

            return false;
        }

        return json_decode($response['body']);
    }

    private function senderBuildStatsResponse($response)
    {
        if (is_wp_error($response) || !in_array(wp_remote_retrieve_response_code($response), [200, 201], true)) {
            return false;
        }

        return json_decode($response['body']);
    }

    public function senderGetStore()
    {
        $response = $this->sender_remote_request(
            $this->senderBaseUrl . 'stores/' . get_option('sender_store_register'),
            $this->senderConfigRequestArguments()
        );

        return $this->senderBuildResponse($response);
    }

    public function senderAddStore()
    {
        $domain = get_site_url();
        $name = get_bloginfo('name');
        $domain = isset($domain) && !empty($domain) ? $domain : get_home_url();
        $name = isset($name) && !empty($name) ? $name : $domain;

        $storeParams = [
            'domain' => $domain,
            'name' => $name,
            'type' => 'wordpress'
        ];

        $params = array_merge($this->senderConfigRequestArguments(), ['body' => json_encode($storeParams)]);

        $response = $this->sender_remote_post(
            $this->senderBaseUrl . 'stores',
            $params
        );

        return $this->senderBuildResponse($response);
    }

    public function senderDeleteStore($deleteSubscribers = false)
    {
        $bodyParams = [
            'delete_subscribers' => $deleteSubscribers
        ];

        $removingStoreParams = array_merge($this->senderConfigRequestArguments(true), ['body' => json_encode($bodyParams)]);
        $response = $this->sender_remote_request(
            $this->senderBaseUrl . 'stores/' . get_option('sender_store_register'),
            $removingStoreParams
        );

        return $this->senderBuildResponse($response);
    }

    /** Send a small product-price event; the API updates matching carts in the background. */
    public function senderSyncCartPrices(array $payload)
    {
        if (empty($payload['products']) || !is_array($payload['products'])) {
            return false;
        }
        $body = wp_json_encode($payload);
        if ($body === false || strlen($body) > 262144 || count($payload['products']) > 25) {
            return false;
        }

        $response = $this->sender_remote_post(
            $this->senderBaseUrl . 'stores/' . get_option('sender_store_register') . '/wordpress/cart-prices',
            array_merge($this->senderBaseRequestArguments(), [
                'body' => $body,
                'timeout' => 15,
                'redirection' => 0,
            ])
        );
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 202) {
            return false;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);

        return is_array($data)
            && ($data['success'] ?? false) === true
            && ($data['accepted'] ?? null) === count($payload['products']);
    }

    public function senderGetCartRecoveryCandidates($cursor = null)
    {
        $response = $this->sender_remote_post(
            $this->senderBaseUrl . 'stores/' . get_option('sender_store_register') . '/wordpress/cart-recovery-candidates',
            array_merge($this->senderBaseRequestArguments(), [
                'body' => wp_json_encode(['cursor' => $cursor]), 'timeout' => 15, 'redirection' => 0,
            ])
        );
        $this->recordCartRecoveryResponse($response, 200);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return false;
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || array_diff(array_keys($data), ['ids', 'cursor'])
            || !isset($data['ids']) || !is_array($data['ids']) || count($data['ids']) > 100
            || array_values($data['ids']) !== $data['ids'] || !array_key_exists('cursor', $data)
            || ($data['cursor'] !== null && (!is_string($data['cursor']) || $data['cursor'] === ''
                || strlen($data['cursor']) > 2048 || $data['cursor'] === $cursor))) {
            return false;
        }
        foreach ($data['ids'] as $id) {
            if (!is_string($id) || !preg_match('/\A[1-9][0-9]*\z/', $id) || (string) (int) $id !== $id) {
                return false;
            }
        }
        if (count(array_unique($data['ids'])) !== count($data['ids'])) {
            return false;
        }
        $this->cartRecoveryRequestError = [];
        return $data;
    }

    public function senderSyncCartRecoveryUrls(array $payload)
    {
        $this->cartRecoveryRequestError = ['reason' => 'invalid_payload', 'http_status' => 0];
        if (empty($payload['carts']) || !is_array($payload['carts'])) {
            return false;
        }
        $body = wp_json_encode($payload);
        if ($body === false || strlen($body) > 262144 || count($payload['carts']) > 100) {
            return false;
        }
        $response = $this->sender_remote_post(
            $this->senderBaseUrl . 'stores/' . get_option('sender_store_register') . '/wordpress/cart-recovery-urls',
            array_merge($this->senderBaseRequestArguments(), [
                'body' => $body, 'timeout' => 15, 'redirection' => 0,
            ])
        );
        $this->recordCartRecoveryResponse($response, 202);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 202) {
            return false;
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        $accepted = is_array($data) && ($data['success'] ?? false) === true
            && ($data['accepted'] ?? null) === count($payload['carts']);
        if ($accepted) {
            $this->cartRecoveryRequestError = [];
        }
        return $accepted;
    }

    public function senderExportData($exportData)
    {
        $params = array_merge($this->senderBaseRequestArguments(), [
            'body' => json_encode($exportData),
            'data_format' => 'body',
            'timeout' => self::EXPORT_REQUEST_TIMEOUT,
        ]);

        $response = $this->sender_remote_post(
            $this->senderBaseUrl . 'stores/' . get_option('sender_store_register') . '/import_shop_data',
            $params
        );

        return $this->senderBuildResponse($response);
    }

    /** Bounded shop-job transport. Keep diagnostics free of payloads and credentials. */
    public function senderExportBatch(array $data): array
    {
        $response = $this->sender_remote_post(
            $this->senderBaseUrl . 'stores/' . get_option('sender_store_register') . '/import_shop_data',
            array_merge($this->senderBaseRequestArguments(), [
                'body' => wp_json_encode($data), 'data_format' => 'body', 'timeout' => self::SHOP_EXPORT_REQUEST_TIMEOUT,
            ])
        );
        if (is_wp_error($response)) {
            return ['accepted' => false, 'http_status' => 0, 'reason' => 'transport_error', 'retry_after' => 60];
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response));
        $accepted = $status === 200 && is_object($body) && ($body->success ?? null) === true;
        $header = wp_remote_retrieve_header($response, 'retry-after');
        $delay = 60;
        if (is_scalar($header) && is_numeric($header)) $delay = (int) $header;
        elseif (is_string($header) && $header !== '') {
            $timestamp = strtotime($header);
            if ($timestamp !== false) $delay = $timestamp - time();
        }
        return ['accepted' => $accepted, 'http_status' => $status,
            'reason' => $accepted ? 'accepted' : ($status === 429 ? 'rate_limited' : 'api_rejected'),
            'retry_after' => max(5, min(3600, $delay))];
    }

    public function senderTrackCart(array $cartParams)
    {
        $jsonBody = json_encode($cartParams);

        if ($jsonBody === false) {
            return false;
        }

        $params = array_merge($this->senderBaseRequestArguments(), ['body' => $jsonBody]);

        $response = $this->sender_remote_post(
            $this->senderStatsBaseUrl . 'carts',
            $params
        );

        return $this->senderBuildStatsResponse($response);
    }

    public function updateCustomer(array $data, $email)
    {
        return $this->sendCustomerUpdate($data, $email, $this->senderGetResourceKey());
    }

    private function sendCustomerUpdate(array $data, $email, $key, array $options = [])
    {
        $data['email'] = $email;
        $data['store_id'] = get_option('sender_store_register');
        $data['resource_key'] = $key;
        $params = array_merge($this->senderBaseRequestArguments(), $options, ['body' => json_encode($data), 'method' => 'PATCH']);

        $response = $this->sender_remote_request(
            $this->senderStatsBaseUrl . 'subscribers/store/update',
            $params
        );

        return $this->senderBuildResponse($response);
    }

    public function deleteSubscribers(array $data)
    {
        $params = array_merge($this->senderConfigRequestArguments(), ['body' => json_encode($data), 'method' => 'DELETE']);
        $response = $this->sender_remote_request(
            $this->senderBaseUrl . 'subscribers/',
            $params
        );

        return $this->senderBuildResponse($response);
    }

    public function senderConvertCart($cartId, $cartData)
    {
        $url = $this->senderStatsBaseUrl . 'carts/' . $cartId . '/convert';

        $params = array_merge($this->senderBaseRequestArguments(), ['body' => json_encode($cartData)]);
        $response = $this->sender_remote_post($url, $params);

        $result = $this->senderBuildStatsResponse($response);
        return is_object($result) && isset($result->success) && $result->success === true;
    }

    public function senderUpdateCartStatus($cartId, $cartStatusData)
    {
        $url = $this->senderStatsBaseUrl . 'carts/' . $cartId . '/status';
        $storeId = get_option('sender_store_register');
        if ($storeId) {
            $cartStatusData['store_id'] = (string) $storeId;
        }

        $params = array_merge($this->senderBaseRequestArguments(), ['body' => json_encode($cartStatusData), 'method' => 'PATCH']);
        $response = $this->sender_remote_post($url, $params);

        return $this->senderBuildStatsResponse($response);
    }

    public function getSubscriber($email = false)
    {
        if (!$email || empty($email)){
            return;
        }

        $response = $this->sender_remote_request(
            $this->senderBaseUrl . 'subscribers/' . $email,
            $this->senderBaseRequestArguments()
        );

        return $this->senderBuildResponse($response);
    }
}
