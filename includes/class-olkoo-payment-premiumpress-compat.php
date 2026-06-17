<?php
/**
 * PremiumPress checkout compatibility.
 *
 * @package OlkooPaymentOS
 */

defined('ABSPATH') || exit;

/**
 * Registers TaraMoney as a PremiumPress payment gateway.
 */
class Olkoo_Payment_PremiumPress_Compat {
    const GATEWAY_FUNCTION = 'gateway_olkoo_taramoney';
    const API_BASE_URL = 'https://www.dklo.co/api/tara/';
    const ENDPOINT_PAYMENT_LINKS = 'paymentlinks';
    const TRANSIENT_PREFIX = 'olkoo_pp_order_';

    /**
     * Register hooks.
     */
    public static function init() {
        add_filter('hook_payments_gateways', array(__CLASS__, 'register_gateway'));
        add_filter('hook_callback', array(__CLASS__, 'handle_callback_return'));
        add_action('init', array(__CLASS__, 'maybe_handle_webhook'));
    }

    /**
     * Add TaraMoney to the PremiumPress gateway list.
     *
     * @param array $gateways Existing gateways.
     * @return array
     */
    public static function register_gateway($gateways) {
        if (!is_array($gateways)) {
            $gateways = array();
        }

        foreach ($gateways as $gateway) {
            if (isset($gateway['function']) && self::GATEWAY_FUNCTION === $gateway['function']) {
                return $gateways;
            }
        }

        $gateways[] = array(
            'name' => 'TaraMoney',
            'function' => self::GATEWAY_FUNCTION,
            'website' => 'https://www.taramoney.com',
            'logo' => OLKOO_PAYMENT_OS_PLUGIN_URL . 'assets/images/taramoney-logo.jpg',
            'callback' => 'yes',
            'fields' => array(
                '1' => array(
                    'name' => 'Gateway',
                    'type' => 'listbox',
                    'fieldname' => self::GATEWAY_FUNCTION,
                    'list' => array('yes' => 'Enable', 'no' => 'Disable'),
                ),
                '2' => array(
                    'name' => 'Test Mode',
                    'type' => 'listbox',
                    'fieldname' => self::GATEWAY_FUNCTION . '_test_mode',
                    'list' => array('no' => 'No', 'yes' => 'Yes'),
                    'default' => self::get_setting('test_mode', 'no'),
                ),
                '3' => array(
                    'name' => 'Live API Key',
                    'type' => 'text',
                    'fieldname' => self::GATEWAY_FUNCTION . '_api_key',
                ),
                '4' => array(
                    'name' => 'Live Business ID',
                    'type' => 'text',
                    'fieldname' => self::GATEWAY_FUNCTION . '_business_id',
                ),
                '5' => array(
                    'name' => 'Test API Key',
                    'type' => 'text',
                    'fieldname' => self::GATEWAY_FUNCTION . '_test_api_key',
                ),
                '6' => array(
                    'name' => 'Test Business ID',
                    'type' => 'text',
                    'fieldname' => self::GATEWAY_FUNCTION . '_test_business_id',
                ),
                '7' => array(
                    'name' => 'Webhook Secret',
                    'type' => 'text',
                    'fieldname' => self::GATEWAY_FUNCTION . '_webhook_secret',
                ),
            ),
            'notes' => sprintf(
                'Configure this TaraMoney webhook URL: <code>%s</code>',
                esc_html(self::get_webhook_url())
            ),
        );

        return $gateways;
    }

    /**
     * Render the PremiumPress checkout button.
     *
     * @param array $request PremiumPress payment request.
     * @return string
     */
    public static function render_gateway($request = array()) {
        global $CORE;

        if (!isset($request['details']) || !is_object($CORE) || !method_exists($CORE, 'order_decode')) {
            return self::render_notice(__('Unable to read payment details.', 'olkoo-payment-os'));
        }

        $payment_data = $CORE->order_decode($request['details']);

        if (!$payment_data || !isset($payment_data->order_id)) {
            return self::render_notice(__('Invalid payment details.', 'olkoo-payment-os'));
        }

        $credentials = self::get_credentials();

        if (empty($credentials['api_key']) || empty($credentials['business_id'])) {
            return self::render_notice(__('TaraMoney is not configured.', 'olkoo-payment-os'));
        }

        $payment_link = self::create_payment_link($payment_data, $credentials);

        if (is_wp_error($payment_link)) {
            return self::render_notice($payment_link->get_error_message());
        }

        self::store_pending_payment($payment_data);

        return sprintf(
            '<a href="%s" class="btn btn-primary btn-block font-weight-bold text-uppercase mt-3" onclick="togglePay();">%s</a>',
            esc_url($payment_link),
            esc_html__('Pay Now', 'olkoo-payment-os')
        );
    }

    /**
     * Handle the PremiumPress callback page after a TaraMoney return.
     *
     * @param mixed $result Existing callback result.
     * @return mixed
     */
    public static function handle_callback_return($result) {
        if (!isset($_GET['olkoo_taramoney_return'])) {
            return $result;
        }

        $order_id = self::get_request_order_id();

        if ('' === $order_id) {
            return $result;
        }

        $order_data = self::get_premiumpress_order_data($order_id);

        return is_array($order_data) ? $order_data : 'error';
    }

    /**
     * Handle TaraMoney webhooks for PremiumPress orders.
     */
    public static function maybe_handle_webhook() {
        if (!isset($_GET['olkoo_taramoney_premiumpress_webhook'])) {
            return;
        }

        $payload = json_decode(file_get_contents('php://input'), true);

        if (!is_array($payload)) {
            wp_send_json_error(array('message' => 'Invalid JSON payload'), 400);
        }

        $credentials = self::get_credentials();

        if (!empty($credentials['webhook_secret'])) {
            $token = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';

            if (!hash_equals($credentials['webhook_secret'], $token)) {
                wp_send_json_error(array('message' => 'Invalid webhook token'), 401);
            }
        }

        if (!empty($payload['businessId']) && !empty($credentials['business_id']) && $payload['businessId'] !== $credentials['business_id']) {
            wp_send_json_error(array('message' => 'Invalid business ID'), 401);
        }

        $status = isset($payload['status']) ? strtoupper((string) $payload['status']) : '';

        if ('SUCCESS' !== $status) {
            wp_send_json_success(array('message' => 'Webhook acknowledged'));
        }

        $order_id = self::get_request_order_id();

        if ('' === $order_id && isset($payload['productId'])) {
            $order_id = sanitize_text_field(wp_unslash($payload['productId']));
        }

        if ('' === $order_id || !function_exists('core_generic_gateway_callback')) {
            wp_send_json_error(array('message' => 'PremiumPress order callback is unavailable'), 500);
        }

        $context = self::get_pending_payment($order_id);
        $amount = isset($payload['amount']) && is_numeric($payload['amount']) ? $payload['amount'] : $context['amount'];
        $description = '' !== $context['description'] ? $context['description'] : $order_id;
        $email = '' !== $context['email'] ? $context['email'] : self::get_order_user_email($order_id);

        $order_data = core_generic_gateway_callback(
            $order_id,
            array(
                'gateway_name' => 'TaraMoney Payment',
                'amount' => $amount,
                'tax' => 0,
                'shipping' => 0,
                'email' => $email,
                'description' => $description,
                'payment_data' => wp_json_encode($payload),
            )
        );

        if (!is_array($order_data)) {
            wp_send_json_error(array('message' => 'Unable to process PremiumPress order'), 500);
        }

        delete_transient(self::get_transient_key($order_id));

        wp_send_json_success(array('message' => 'Order processed'));
    }

    /**
     * Create a TaraMoney payment link.
     *
     * @param object $payment_data PremiumPress payment data.
     * @param array  $credentials TaraMoney credentials.
     * @return string|WP_Error
     */
    private static function create_payment_link($payment_data, $credentials) {
        $order_id = sanitize_text_field((string) $payment_data->order_id);
        $description = isset($payment_data->description) ? wp_strip_all_tags((string) $payment_data->description) : $order_id;
        $amount = isset($payment_data->amount) && is_numeric($payment_data->amount) ? $payment_data->amount : 0;

        $request_data = array(
            'apiKey' => $credentials['api_key'],
            'businessId' => $credentials['business_id'],
            'productId' => $order_id,
            'productName' => $description,
            'productPrice' => (int) $amount,
            'productDescription' => $description,
            'productPictureUrl' => '',
            'returnUrl' => self::get_return_url($order_id),
            'webHookUrl' => self::get_webhook_url($order_id),
        );

        $response = wp_remote_post(
            self::API_BASE_URL . self::ENDPOINT_PAYMENT_LINKS,
            array(
                'headers' => array(
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ),
                'body' => wp_json_encode($request_data),
                'timeout' => 30,
                'sslverify' => true,
            )
        );

        if (is_wp_error($response)) {
            return $response;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($status_code < 200 || $status_code >= 300 || !is_array($body)) {
            return new WP_Error('taramoney_api_error', __('Unable to create TaraMoney payment link.', 'olkoo-payment-os'));
        }

        $is_success = (isset($body['status']) && 'success' === strtolower((string) $body['status'])) ||
            (isset($body['message']) && false !== stripos((string) $body['message'], 'successfully'));

        if (!$is_success) {
            $message = isset($body['message']) ? $body['message'] : __('Failed to create TaraMoney payment link.', 'olkoo-payment-os');
            return new WP_Error('taramoney_api_error', $message);
        }

        $links = array_filter(
            array(
                isset($body['generalLink']) ? $body['generalLink'] : '',
                isset($body['cardLink']) ? $body['cardLink'] : '',
                isset($body['dikaloLink']) ? $body['dikaloLink'] : '',
                isset($body['whatsappLink']) ? $body['whatsappLink'] : '',
                isset($body['telegramLink']) ? $body['telegramLink'] : '',
                isset($body['smsLink']) ? $body['smsLink'] : '',
            )
        );

        if (empty($links)) {
            return new WP_Error('taramoney_missing_link', __('TaraMoney did not return a payment link.', 'olkoo-payment-os'));
        }

        return reset($links);
    }

    /**
     * Get TaraMoney credentials from PremiumPress settings with WooCommerce fallback.
     *
     * @return array
     */
    private static function get_credentials() {
        $test_mode = 'yes' === self::get_setting('test_mode', 'no');

        return array(
            'api_key' => $test_mode ? self::get_setting('test_api_key') : self::get_setting('api_key'),
            'business_id' => $test_mode ? self::get_setting('test_business_id') : self::get_setting('business_id'),
            'webhook_secret' => self::get_setting('webhook_secret'),
        );
    }

    /**
     * Get one gateway setting.
     *
     * @param string $key Setting key.
     * @param string $default Default value.
     * @return string
     */
    private static function get_setting($key, $default = '') {
        $premiumpress_value = get_option(self::GATEWAY_FUNCTION . '_' . $key, '');

        if ('' !== $premiumpress_value) {
            return $premiumpress_value;
        }

        $woocommerce_settings = get_option('woocommerce_taramoney_settings', array());

        if (is_array($woocommerce_settings) && isset($woocommerce_settings[$key]) && '' !== $woocommerce_settings[$key]) {
            return $woocommerce_settings[$key];
        }

        return $default;
    }

    /**
     * Get the PremiumPress callback return URL.
     *
     * @param string $order_id PremiumPress order ID.
     * @return string
     */
    private static function get_return_url($order_id) {
        $callback = function_exists('_ppt') ? _ppt(array('links', 'callback')) : home_url('/');

        return add_query_arg(
            array(
                'olkoo_taramoney_return' => '1',
                'order_id' => $order_id,
            ),
            $callback
        );
    }

    /**
     * Get the webhook URL.
     *
     * @param string $order_id Optional PremiumPress order ID.
     * @return string
     */
    private static function get_webhook_url($order_id = '') {
        $args = array('olkoo_taramoney_premiumpress_webhook' => '1');
        $secret = self::get_setting('webhook_secret');

        if ('' !== $order_id) {
            $args['order_id'] = $order_id;
        }

        if ('' !== $secret) {
            $args['token'] = $secret;
        }

        return add_query_arg($args, home_url('/'));
    }

    /**
     * Store pending payment context for card webhooks with sparse payloads.
     *
     * @param object $payment_data PremiumPress payment data.
     */
    private static function store_pending_payment($payment_data) {
        $order_id = sanitize_text_field((string) $payment_data->order_id);

        set_transient(
            self::get_transient_key($order_id),
            array(
                'amount' => isset($payment_data->amount) && is_numeric($payment_data->amount) ? $payment_data->amount : 0,
                'description' => isset($payment_data->description) ? wp_strip_all_tags((string) $payment_data->description) : '',
                'email' => isset($payment_data->email) ? sanitize_email($payment_data->email) : '',
            ),
            DAY_IN_SECONDS
        );
    }

    /**
     * Get stored pending payment context.
     *
     * @param string $order_id PremiumPress order ID.
     * @return array
     */
    private static function get_pending_payment($order_id) {
        $context = get_transient(self::get_transient_key($order_id));

        if (!is_array($context)) {
            $context = array();
        }

        return wp_parse_args(
            $context,
            array(
                'amount' => 0,
                'description' => '',
                'email' => '',
            )
        );
    }

    /**
     * Get a transient key for a PremiumPress order ID.
     *
     * @param string $order_id PremiumPress order ID.
     * @return string
     */
    private static function get_transient_key($order_id) {
        return self::TRANSIENT_PREFIX . md5($order_id);
    }

    /**
     * Get PremiumPress order data if the order exists and is paid.
     *
     * @param string $order_id PremiumPress order ID.
     * @return array|false
     */
    private static function get_premiumpress_order_data($order_id) {
        global $CORE;

        if (!is_object($CORE) || !method_exists($CORE, 'ORDER')) {
            return false;
        }

        $post_id = $CORE->ORDER('check_exists', $order_id);

        if (!is_numeric($post_id)) {
            return false;
        }

        $order_data = $CORE->ORDER('get_order', $post_id);

        if (!is_array($order_data) || !isset($order_data['order_status']) || '1' !== (string) $order_data['order_status']) {
            return false;
        }

        $order_data['ID'] = $post_id;
        $order_data['IDFORMATTED'] = $CORE->ORDER('format_id', $post_id);

        return $order_data;
    }

    /**
     * Get the PremiumPress request order ID.
     *
     * @return string
     */
    private static function get_request_order_id() {
        return isset($_GET['order_id']) ? sanitize_text_field(rawurldecode(wp_unslash($_GET['order_id']))) : '';
    }

    /**
     * Get the buyer email for a PremiumPress order ID.
     *
     * @param string $order_id PremiumPress order ID.
     * @return string
     */
    private static function get_order_user_email($order_id) {
        global $CORE;

        if (!is_object($CORE) || !method_exists($CORE, 'ORDER') || !method_exists($CORE, 'USER')) {
            return get_option('admin_email');
        }

        $user_id = $CORE->ORDER('order_id_user_id', $order_id);
        $email = $CORE->USER('get_email', $user_id);

        return is_email($email) ? $email : get_option('admin_email');
    }

    /**
     * Render a checkout notice inside the PremiumPress gateway card.
     *
     * @param string $message Notice message.
     * @return string
     */
    private static function render_notice($message) {
        return sprintf(
            '<div class="alert alert-warning mb-0">%s</div>',
            esc_html($message)
        );
    }
}

if (!function_exists('gateway_olkoo_taramoney')) {
    /**
     * PremiumPress gateway callback function.
     *
     * @param array $request PremiumPress payment request.
     * @return string
     */
    function gateway_olkoo_taramoney($request = array()) {
        return Olkoo_Payment_PremiumPress_Compat::render_gateway($request);
    }
}
