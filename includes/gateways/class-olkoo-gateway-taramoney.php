<?php
/**
 * TaraMoney Payment Gateway
 *
 * Implements TaraMoney payment gateway integration for WooCommerce
 * Supports Payment Links (WhatsApp, Telegram, SMS, Dikalo)
 *
 * API Documentation: https://www.dklo.co/api/tara/paymentlinks
 *
 * @package OlkooPaymentOS
 * @since 1.0.0
 * @updated 1.1.0 - Updated to new Tara Payment Links API
 */

defined('ABSPATH') || exit;

/**
 * Class Olkoo_Gateway_TaraMoney
 */
class Olkoo_Gateway_TaraMoney extends Abstract_Olkoo_Payment_Gateway {
    /**
     * TaraMoney API base URL
     */
    const API_BASE_URL = 'https://www.dklo.co/api/tara';

    /**
     * Payment Links endpoint
     */
    const ENDPOINT_PAYMENT_LINKS = 'paymentlinks';
    const VERIFY_HOOK = 'olkoo_tara_verify_woocommerce';

    /**
     * Mobile Money endpoint (deprecated)
     * @deprecated 1.1.0 Mobile money is now handled via collects/webhooks
     */
    const ENDPOINT_MOBILE_MONEY = 'cmmobile';

    /**
     * Business ID
     *
     * @var string
     */
    private $business_id;

    /**
     * Constructor
     */
    public function __construct() {
        $this->id = 'taramoney';
        $this->icon = apply_filters('olkoo_taramoney_icon', OLKOO_PAYMENT_OS_PLUGIN_URL . 'assets/images/taramoney-logo.jpg');
        $this->has_fields = false;
        $this->method_title = __('TaraMoney', 'olkoo-payment-os');
        $this->method_description = __('Accept payments via TaraMoney Payment Links (WhatsApp, Telegram, SMS, Dikalo). Supports Mobile Money and Card payments via webhooks.', 'olkoo-payment-os');
        $this->supports = array(
            'products',
            'refunds',
        );

        parent::__construct();

        // Get setting values
        $this->api_key = $this->test_mode
            ? $this->get_option('test_api_key')
            : $this->get_option('api_key');

        $this->business_id = $this->test_mode
            ? $this->get_option('test_business_id')
            : $this->get_option('business_id');

        // Initialize API client
        $this->api_client = new Olkoo_Payment_API_Client(
            self::API_BASE_URL,
            array(
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ),
            $this->logger
        );
    }

    /**
     * Get gateway-specific form fields
     *
     * @return array
     */
    protected function get_gateway_form_fields() {
        return array(
            'api_credentials_title' => array(
                'title' => __('API Credentials', 'olkoo-payment-os'),
                'type' => 'title',
                'description' => __('Enter your TaraMoney API credentials. Get them from your TaraMoney dashboard.', 'olkoo-payment-os'),
            ),
            'api_key' => array(
                'title' => __('Live API Key', 'olkoo-payment-os'),
                'type' => 'password',
                'description' => __('Your TaraMoney live API key', 'olkoo-payment-os'),
                'default' => '',
                'desc_tip' => true,
            ),
            'business_id' => array(
                'title' => __('Live Business ID', 'olkoo-payment-os'),
                'type' => 'password',
                'description' => __('Your TaraMoney live business ID', 'olkoo-payment-os'),
                'default' => '',
                'desc_tip' => true,
            ),
            'test_api_key' => array(
                'title' => __('Test API Key', 'olkoo-payment-os'),
                'type' => 'password',
                'description' => __('Your TaraMoney sandbox API key', 'olkoo-payment-os'),
                'default' => '',
                'desc_tip' => true,
            ),
            'test_business_id' => array(
                'title' => __('Test Business ID', 'olkoo-payment-os'),
                'type' => 'password',
                'description' => __('Your TaraMoney sandbox business ID', 'olkoo-payment-os'),
                'default' => '',
                'desc_tip' => true,
            ),
            'payment_options_title' => array(
                'title' => __('Payment Options', 'olkoo-payment-os'),
                'type' => 'title',
                'description' => __('Payment links are generated for customers to pay via their preferred method.', 'olkoo-payment-os'),
            ),
            'enable_order_links' => array(
                'title' => __('Enable Payment Links', 'olkoo-payment-os'),
                'type' => 'checkbox',
                'label' => __('Allow payments via WhatsApp, Telegram, SMS, and Dikalo', 'olkoo-payment-os'),
                'default' => 'yes',
            ),
            'webhook_info' => array(
                'title' => __('Webhook Configuration', 'olkoo-payment-os'),
                'type' => 'title',
                'description' => sprintf(
                    __('WooCommerce sends an authenticated callback for each new TaraMoney checkout. This base URL is shown for diagnostics only:%s%s', 'olkoo-payment-os'),
                    '<br><code>' . $this->get_webhook_url() . '</code><br><br>',
                    ''
                ),
            ),
            'supported_payments_info' => array(
                'title' => __('Supported Payment Methods', 'olkoo-payment-os'),
                'type' => 'title',
                'description' => __('<strong>Payment Links:</strong> WhatsApp, Telegram, SMS, Dikalo<br><strong>Webhook Payments:</strong> Mobile Money (Orange Money, MTN Mobile Money), Card Payments<br><br><em>Note: Mobile Money and Card payments are processed through Tara\'s unified payment interface and confirmed via webhooks.</em>', 'olkoo-payment-os'),
            ),
        );
    }

    /**
     * Process payment
     *
     * @param int $order_id
     * @return array
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);

        if (!$order) {
            return array(
                'result' => 'error',
                'message' => __('Invalid order', 'olkoo-payment-os'),
            );
        }

        // Check if API credentials are configured
        if (empty($this->api_key) || empty($this->business_id)) {
            wc_add_notice(__('Payment gateway is not properly configured. Please contact the store administrator.', 'olkoo-payment-os'), 'error');
            return array(
                'result' => 'error',
                'message' => __('Gateway not configured', 'olkoo-payment-os'),
            );
        }

        $this->log_info('Processing payment', array('order_id' => $order_id));

        // Process payment using Payment Links API
        // Note: Mobile Money is now deprecated and handled via collects/webhooks
        $lock = $this->order_lock($order_id);
        if (!$lock) {
            wc_add_notice(__('Payment is being prepared. Please try again shortly.', 'olkoo-payment-os'), 'error');
            return array('result' => 'failure');
        }
        try {
            $order = wc_get_order($order_id);
            if (!$order || $order->get_payment_method() !== $this->id || !$order->needs_payment()) {
                return array('result' => 'failure');
            }
            return $this->process_order_link_payment($order);
        } finally {
            $this->release_order_lock($lock);
        }
    }

    /**
     * Process payment link generation
     *
     * Uses the new Payment Links API endpoint: POST /api/tara/paymentlinks
     *
     * @param WC_Order $order
     * @return array
     */
    private function process_order_link_payment($order) {
        $this->log_info('Creating TaraMoney payment link', array('order_id' => $order->get_id()));

        $amount = $this->whole_xaf($order->get_total());
        if ($amount === null || strtoupper($order->get_currency()) !== 'XAF') {
            wc_add_notice(__('TaraMoney requires a whole-franc XAF order total.', 'olkoo-payment-os'), 'error');
            return array('result' => 'failure');
        }

        $stored = $order->get_meta('_olkoo_tara_attempt', true);
        $reference = is_array($stored) ? ($stored['reference'] ?? '') : '';
        $attempt = $reference !== '' ? $this->current_attempt($order, $reference) : null;
        if ($reference === '' && $order->get_meta('_taramoney_payment_type', true) === 'order_link') {
            wc_add_notice(__('An earlier TaraMoney link exists for this order. Contact the store to verify payment before trying again.', 'olkoo-payment-os'), 'error');
            return array('result' => 'failure');
        }

        if ($reference !== '' && !$attempt) {
            wc_add_notice(__('This payment attempt needs review before it can be retried.', 'olkoo-payment-os'), 'error');
            return array('result' => 'failure');
        }
        if (!$attempt) {
            $reference = 'WC-' . wp_generate_uuid4();
            $attempt = array(
                'reference' => $reference, 'amount' => $amount, 'currency' => 'XAF',
                'business' => (string) $this->business_id, 'test_mode' => (bool) $this->test_mode,
            );
            $order->update_meta_data('_olkoo_tara_attempt', $attempt);
            $order->save_meta_data();
        }

        if (!$this->queue_verification($order->get_id(), $reference, 1, 60)) {
            wc_add_notice(__('TaraMoney verification is unavailable. Please try again shortly.', 'olkoo-payment-os'), 'error');
            return array('result' => 'failure');
        }

        $existing_link = $this->usable_checkout_link($attempt['checkout_url'] ?? null);
        if ($existing_link !== null) {
            return array('result' => 'success', 'redirect' => $existing_link);
        }

        $product_name = $this->get_order_product_name($order);
        $product_description = $this->get_order_description($order);

        $request_data = array(
            'apiKey' => $this->api_key,
            'businessId' => $this->business_id,
            'productId' => $reference,
            'productName' => $product_name,
            'productPrice' => $amount,
            'productDescription' => $product_description,
            'productPictureUrl' => $this->get_order_product_image($order),
            'successUrl' => $this->get_return_url($order),
            'errorUrl' => $order->get_checkout_payment_url(),
            'webHookUrl' => $this->get_order_webhook_url($order, $reference),
        );

        // Use new paymentlinks endpoint
        $response = $this->api_client->post(self::ENDPOINT_PAYMENT_LINKS, $request_data);

        if (is_wp_error($response)) {
            $this->log_error('Payment link creation failed', array(
                'error' => $response->get_error_message(),
            ));

            wc_add_notice(__('Payment initialization failed. Please try again.', 'olkoo-payment-os'), 'error');

            return array(
                'result' => 'error',
                'message' => $response->get_error_message(),
            );
        }

        $data = is_array($response['data'] ?? null) ? $response['data'] : array();

        $status = $data['status'] ?? null;
        $message = $data['message'] ?? null;
        $is_success = is_string($status) ? strtolower($status) === 'success'
            : is_string($message) && stripos($message, 'successfully') !== false;

        if (!$is_success) {
            $this->log_error('Payment link creation failed', array('order_id' => $order->get_id()));
            wc_add_notice(__('Payment initialization failed. Please try again.', 'olkoo-payment-os'), 'error');
            return array('result' => 'failure');
        }

        // A provider success message is not sufficient without a usable checkout link.
        $redirect_url = '';
        foreach (array('generalLink', 'cardLink', 'dikaloLink', 'whatsappLink', 'telegramLink', 'smsLink') as $field) {
            $link = $this->usable_checkout_link($data[$field] ?? null);
            if ($link !== null) {
                $redirect_url = $link;
                break;
            }
        }

        if ($redirect_url === '') {
            $this->log_error('TaraMoney returned no usable checkout link', array('order_id' => $order->get_id()));
            wc_add_notice(__('Could not open TaraMoney checkout. Please try again.', 'olkoo-payment-os'), 'error');

            return array('result' => 'failure');
        }

        $attempt['checkout_url'] = $redirect_url;
        $order->update_meta_data('_olkoo_tara_attempt', $attempt);

        // Save payment links to order meta
        $order->update_meta_data('_taramoney_general_link', $data['generalLink'] ?? '');
        $order->update_meta_data('_taramoney_card_link', $data['cardLink'] ?? '');
        $order->update_meta_data('_taramoney_whatsapp_link', $data['whatsappLink'] ?? '');
        $order->update_meta_data('_taramoney_telegram_link', $data['telegramLink'] ?? '');
        $order->update_meta_data('_taramoney_dikalo_link', $data['dikaloLink'] ?? '');
        $order->update_meta_data('_taramoney_sms_link', $data['smsLink'] ?? '');
        $order->update_meta_data('_taramoney_payment_type', 'order_link');
        $order->save();

        $this->log_info('Order link created successfully', array(
            'order_id' => $order->get_id(),
            'links' => array_keys(array_filter(array(
                'general' => $data['generalLink'] ?? '',
                'card' => $data['cardLink'] ?? '',
                'whatsapp' => $data['whatsappLink'] ?? '',
                'telegram' => $data['telegramLink'] ?? '',
                'dikalo' => $data['dikaloLink'] ?? '',
                'sms' => $data['smsLink'] ?? '',
            ))),
        ));

        return array(
            'result' => 'success',
            'redirect' => $redirect_url,
        );
    }

    /**
     * Process mobile money payment
     *
     * @deprecated 1.1.0 Mobile money payments are now handled via Tara collects/webhooks.
     *             Use the Payment Links API instead, which redirects users to complete
     *             payment through Tara's unified payment interface.
     *
     * @param WC_Order $order
     * @param string $phone_number
     * @return array
     */
    private function process_mobile_money_payment($order, $phone_number) {
        // Log deprecation warning
        $this->log_info('DEPRECATED: Direct mobile money payment called', array(
            'order_id' => $order->get_id(),
            'phone_number' => $phone_number,
            'message' => 'Mobile money is now handled via Tara collects/webhooks. Falling back to payment links.',
        ));

        // Fall back to payment links
        return $this->process_order_link_payment($order);
    }

    /**
     * Browser returns cannot settle an order. Tara callbacks only wake a
     * server-side status check for a locally bound checkout attempt.
     */
    protected function requires_webhook_authentication() {
        return true;
    }

    private function attempt_token($order_id, $reference) {
        return hash_hmac('sha256', 'olkoo/tara/v1/' . $order_id . '/' . $reference, wp_salt('auth'));
    }

    private function get_order_webhook_url($order, $reference) {
        return add_query_arg(array(
            'order_id' => $order->get_id(),
            'token' => $this->attempt_token($order->get_id(), $reference),
        ), Olkoo_Payment_Webhook_Handler::get_webhook_url($this->id));
    }

    private function webhook_order_id() {
        $id = $_GET['order_id'] ?? '';
        return is_string($id) && ctype_digit($id) ? (int) $id : 0;
    }

    public function validate_webhook_signature($data, $signature) {
        $id = $this->webhook_order_id();
        $token = $_GET['token'] ?? '';
        $order = $id > 0 ? wc_get_order($id) : null;
        $attempt = $order ? $order->get_meta('_olkoo_tara_attempt', true) : null;
        return $order && $order->get_payment_method() === $this->id
            && is_array($attempt) && !empty($attempt['reference']) && is_string($token)
            && hash_equals($this->attempt_token($id, $attempt['reference']), $token);
    }

    public function process_webhook($data) {
        if (!$this->validate_webhook_signature($data, '')) {
            return new WP_Error('taramoney_authentication', 'Unverified TaraMoney notification.');
        }
        $order = wc_get_order($this->webhook_order_id());
        if (!$order || !$order->needs_payment()) {
            return true;
        }
        $attempt = $order->get_meta('_olkoo_tara_attempt', true);
        if (!$this->queue_verification($order->get_id(), $attempt['reference'], 0, 0)) {
            return new WP_Error('taramoney_verification_queue', 'TaraMoney verification is temporarily unavailable.');
        }
        return true;
    }

    private function queue_verification($order_id, $reference, $step, $delay) {
        if (!function_exists('as_schedule_single_action') || !function_exists('as_next_scheduled_action')) {
            return false;
        }
        $args = array((int) $order_id, $reference, $step);
        $group = 'olkoo-taramoney';
        if (as_next_scheduled_action(self::VERIFY_HOOK, $args, $group) !== false) {
            return true;
        }
        return as_schedule_single_action(time() + $delay, self::VERIFY_HOOK, $args, $group, true) > 0
            || as_next_scheduled_action(self::VERIFY_HOOK, $args, $group) !== false;
    }

    /** Keep scheduling independent of browser return and provider delivery. */
    public static function run_verification_job($order_id, $reference, $step) {
        $gateway = new self();
        $state = $gateway->reconcile((int) $order_id, $reference);
        $delays = array(60, 300, 900, 3600, 14400, 43200, 43200);
        if ($state === 'retry' && isset($delays[$step])) {
            if (!$gateway->queue_verification($order_id, $reference, $step + 1, $delays[$step])) {
                $gateway->log_error('Unable to schedule TaraMoney verification retry', array('order_id' => $order_id));
            }
        } elseif ($state === 'retry') {
            $gateway->log_error('TaraMoney verification needs manual reconciliation', array('order_id' => $order_id));
        }
    }

    private function usable_checkout_link($value) {
        $link = is_string($value) ? trim($value) : '';
        $parts = $link !== '' && filter_var($link, FILTER_VALIDATE_URL) ? wp_parse_url($link) : false;
        return $parts && strtolower($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) ? $link : null;
    }

    private function current_attempt($order, $reference) {
        if (!$order || $order->get_payment_method() !== $this->id || !$order->needs_payment() || $order->is_paid()) {
            return null;
        }
        $attempt = $order->get_meta('_olkoo_tara_attempt', true);
        if (!is_array($attempt) || ($attempt['reference'] ?? null) !== $reference
            || ($attempt['business'] ?? null) !== (string) $this->business_id
            || ($attempt['test_mode'] ?? null) !== (bool) $this->test_mode
            || strtoupper($order->get_currency()) !== 'XAF'
            || ($attempt['currency'] ?? null) !== 'XAF'
            || $this->whole_xaf($order->get_total()) !== ($attempt['amount'] ?? null)) {
            return null;
        }
        return $attempt;
    }

    private function whole_xaf($amount) {
        if (!is_scalar($amount) || !preg_match('/^[0-9]{1,12}(?:\.0+)?$/D', (string) $amount)) {
            return null;
        }
        $value = (int) $amount;
        return $value > 0 ? $value : null;
    }

    private function reconcile($order_id, $reference) {
        if (empty($this->api_key) || empty($this->business_id)) {
            return 'retry';
        }
        $attempt = $this->current_attempt(wc_get_order($order_id), $reference);
        if (!$attempt) {
            return 'stop';
        }
        $response = $this->api_client->post('transactions/status', array(
            'apiKey' => $this->api_key,
            'businessId' => $this->business_id,
            'productId' => $reference,
        ));
        $body = !is_wp_error($response) && is_array($response['data'] ?? null) ? $response['data'] : array();
        $payment = is_string($body['payload'] ?? null) ? json_decode($body['payload'], true) : null;
        if (is_array($payment)) {
            if (($payment['productId'] ?? null) !== $reference
                || ($payment['businessId'] ?? null) !== $attempt['business']
                || (isset($payment['currency']) && strtoupper((string) $payment['currency']) !== 'XAF')) {
                return 'retry';
            }
            if (strtoupper((string) ($body['status'] ?? '')) !== 'SUCCESS'
                || strtoupper((string) ($payment['status'] ?? '')) !== 'SUCCESS'
                || $this->whole_xaf($payment['amount'] ?? null) !== $attempt['amount']
                || !is_string($payment['paymentId'] ?? null) || trim($payment['paymentId']) === '') {
                return 'retry';
            }
            $payment_id = $payment['paymentId'];
        } else {
            $payment_id = $this->find_verified_paid_collection($reference, $attempt);
            if ($payment_id === null) {
                return 'retry';
            }
        }

        // WooCommerce handles fulfillment/stock. Serialize this gateway's
        // writers so overlapping jobs do not call payment_complete twice.
        $lock = $this->order_lock($order_id);
        if (!$lock) {
            return 'retry';
        }
        try {
            $order = wc_get_order($order_id);
            if (!$this->current_attempt($order, $reference)) {
                return 'stop';
            }
            return $order->payment_complete($payment_id) ? 'stop' : 'retry';
        } finally {
            $this->release_order_lock($lock);
        }
    }

    private function find_verified_paid_collection($reference, $attempt) {
        $response = $this->api_client->post('paid/transactionlist', array(
            'apiKey' => $this->api_key, 'businessId' => $attempt['business'], 'start' => 0, 'size' => 100,
        ));
        $items = !is_wp_error($response) ? ($response['data']['transactionList'] ?? null) : null;
        if (!is_array($items)) {
            return null;
        }
        foreach ($items as $item) {
            if (!is_array($item) || ($item['productId'] ?? null) !== $reference) {
                continue;
            }
            if (strtoupper((string) ($item['collectionStatus'] ?? '')) !== 'PAID'
                || (isset($item['businessId']) && $item['businessId'] !== $attempt['business'])
                || (isset($item['currency']) && strtoupper((string) $item['currency']) !== 'XAF')
                || $this->whole_xaf($item['dailyAmount'] ?? null) !== $attempt['amount']
                || !is_string($item['identifier'] ?? null) || trim($item['identifier']) === '') {
                return null;
            }
            return $item['identifier'];
        }
        return null;
    }

    private function order_lock($order_id) {
        global $wpdb;
        $key = 'olkoo_tara_' . substr(hash('sha256', DB_NAME . '/' . $wpdb->prefix . '/' . $order_id), 0, 48);
        return '1' === (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $key)) ? $key : null;
    }

    private function release_order_lock($key) {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
    }

    /**
     * Get order product name
     *
     * @param WC_Order $order
     * @return string
     */
    private function get_order_product_name($order) {
        $items = $order->get_items();

        if (count($items) === 1) {
            $item = reset($items);
            return $item->get_name();
        }

        return sprintf(__('Order #%s', 'olkoo-payment-os'), $order->get_order_number());
    }

    /**
     * Get order description
     *
     * @param WC_Order $order
     * @return string
     */
    private function get_order_description($order) {
        $items = $order->get_items();
        $item_names = array();

        foreach ($items as $item) {
            $item_names[] = $item->get_name() . ' x ' . $item->get_quantity();
        }

        return implode(', ', $item_names);
    }

    /**
     * Get order product image
     *
     * @param WC_Order $order
     * @return string
     */
    private function get_order_product_image($order) {
        $items = $order->get_items();

        if (empty($items)) {
            return '';
        }

        $item = reset($items);
        $product = $item->get_product();

        if (!$product) {
            return '';
        }

        $image_id = $product->get_image_id();

        if (!$image_id) {
            return '';
        }

        $image_url = wp_get_attachment_image_url($image_id, 'medium');

        return $image_url ? $image_url : '';
    }
}
