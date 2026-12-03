<?php

namespace E2E;

use WC_Order;
use WC_Payment_Gateway;
use WC_Product_Simple;

/**
 * Access to the local store from the runner process (WordPress is loaded in this process):
 * prepares the store and reads the state of orders and products to check the results.
 */
class Store
{
    const PRODUCT_SKU = 'e2e-verification-product';

    const PRODUCT_PRICE = 10000;

    const PRODUCT_STOCK = 10;

    const CUSTOMER_LOGIN = 'e2e-verification-customer';

    const CUSTOMER_PASSWORD = 'e2e-verification-password';

    /**
     * @var string
     */
    private $gatewayId;

    /**
     * @var string
     */
    private $backupFile;

    public function __construct(string $gatewayId, string $stateDir)
    {
        $this->gatewayId = $gatewayId;
        $this->backupFile = "{$stateDir}/settings-backup-{$gatewayId}.json";
    }

    public function gatewayId(): string
    {
        return $this->gatewayId;
    }

    public function gateway(): WC_Payment_Gateway
    {
        $gateways = WC()->payment_gateways()->payment_gateways();

        if (!isset($gateways[$this->gatewayId])) {
            throw new \RuntimeException(
                "Gateway {$this->gatewayId} is not registered, is the plugin active? Registered: "
                . implode(', ', array_keys($gateways))
            );
        }

        return $gateways[$this->gatewayId];
    }

    /**
     * Saves the merchant settings once, so an interrupted run never loses them.
     */
    public function backupSettings(): void
    {
        if (!is_file($this->backupFile)) {
            file_put_contents($this->backupFile, json_encode(get_option($this->settingsOption(), [])));
        }
    }

    public function restoreSettings(): void
    {
        if (!is_file($this->backupFile)) {
            return;
        }

        update_option($this->settingsOption(), json_decode((string) file_get_contents($this->backupFile), true));
        unlink($this->backupFile);
    }

    public function configure(array $settings): void
    {
        $current = json_decode((string) file_get_contents($this->backupFile), true) ?: [];

        update_option($this->settingsOption(), array_merge($current, $settings));
        $this->flush();
    }

    public function productId(): int
    {
        $productId = wc_get_product_id_by_sku(self::PRODUCT_SKU);
        $product = $productId ? wc_get_product($productId) : new WC_Product_Simple();

        $product->set_name('E2E verification product');
        $product->set_sku(self::PRODUCT_SKU);
        $product->set_status('publish');
        $product->set_catalog_visibility('hidden');
        $product->set_virtual(true);
        $product->set_regular_price((string) self::PRODUCT_PRICE);
        $product->set_manage_stock(true);
        $product->set_stock_quantity(self::PRODUCT_STOCK);
        $product->save();

        // Orders of previous scenarios still being paid hold stock ("hold stock" minutes), it would run out.
        global $wpdb;
        $wpdb->delete($wpdb->prefix . 'wc_reserved_stock', ['product_id' => $product->get_id()]);

        return $product->get_id();
    }

    public function stock(int $productId): int
    {
        $this->flush();

        return (int) wc_get_product($productId)->get_stock_quantity();
    }

    public function customerId(): int
    {
        $user = get_user_by('login', self::CUSTOMER_LOGIN);
        $userId = $user ? $user->ID : wp_insert_user([
            'user_login' => self::CUSTOMER_LOGIN,
            'user_pass' => self::CUSTOMER_PASSWORD,
            'user_email' => 'e2e-verification@example.test',
            'role' => 'customer',
        ]);

        if (is_wp_error($userId)) {
            throw new \RuntimeException('The E2E customer could not be created: ' . $userId->get_error_message());
        }

        // Setting the password logs the buyer out of the browser (WordPress destroys the sessions of the user).
        $user = get_userdata((int) $userId);
        if (!wp_check_password(self::CUSTOMER_PASSWORD, $user->user_pass, $user->ID)) {
            wp_set_password(self::CUSTOMER_PASSWORD, $user->ID);
        }

        return (int) $userId;
    }

    public function resetCart(int $customerId): void
    {
        global $wpdb;

        $wpdb->delete($wpdb->prefix . 'woocommerce_sessions', ['session_key' => (string) $customerId]);
        delete_user_meta($customerId, '_woocommerce_persistent_cart_' . get_current_blog_id());

        // Without a saved address the buyer fills the whole checkout form.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND (meta_key LIKE 'billing\_%%' OR meta_key LIKE 'shipping\_%%')",
            $customerId
        ));

        $this->flush();
    }

    /**
     * Orders of the E2E customer left waiting by previous runs (pending payments), they would block the checkout
     * when the store does not allow paying with pending orders. Only orders of the E2E customer are touched.
     */
    public function cancelOrdersAwaitingPayment(int $customerId): void
    {
        $orders = wc_get_orders([
            'customer_id' => $customerId,
            'status' => ['pending', 'on-hold'],
            'limit' => -1,
        ]);

        foreach ($orders as $order) {
            $order->update_status('cancelled', 'E2E verification: order of a previous run closed.');
        }

        // Cancelling restores the stock those orders held, the scenario starts again from the initial stock.
        $this->productId();
    }

    const OTHER_GATEWAY_ID = 'bacs';

    /**
     * A default saved card of another gateway, WooCommerce uses it as the default payment method of the buyer.
     */
    public function addSavedCardOfAnotherGateway(int $customerId): void
    {
        $this->removeSavedCardsOfAnotherGateway($customerId);

        $token = new \WC_Payment_Token_CC();
        $token->set_gateway_id(self::OTHER_GATEWAY_ID);
        $token->set_token('e2e-token');
        $token->set_card_type('visa');
        $token->set_last4('4242');
        $token->set_expiry_month('12');
        $token->set_expiry_year('2030');
        $token->set_user_id($customerId);
        $token->set_default(true);
        $token->save();

        // The Transbank plugin lists only the saved cards of its environment, in stores where it is installed.
        add_metadata('payment_token', $token->get_id(), 'environment', 'TEST');
    }

    public function removeSavedCardsOfAnotherGateway(int $customerId): void
    {
        foreach (\WC_Payment_Tokens::get_customer_tokens($customerId, self::OTHER_GATEWAY_ID) as $token) {
            \WC_Payment_Tokens::delete($token->get_id());
        }
    }

    public function paymentMethod(int $orderId): string
    {
        $this->flush();

        return wc_get_order($orderId)->get_payment_method();
    }

    /**
     * The coming soon mode shows a "coming soon" page instead of the store to the buyer.
     */
    public function disableComingSoon(): void
    {
        update_option('woocommerce_coming_soon', 'no');
    }

    public function orderStatusLabel(string $status): string
    {
        $class = get_class($this->gateway());

        return (string) $class::getOrderStatusLabels($status);
    }

    public function gatewayTitle(): string
    {
        return (string) $this->gateway()->get_title();
    }

    /**
     * The message the checkout validator of the installed plugin shows to the buyer.
     *
     * @param string $type pending_order or maximum_amount
     */
    public function checkoutMessage(string $type, float $total = 0): string
    {
        // A new gateway instance reads the settings of the scenario.
        $class = get_class($this->gateway());
        $validator = $this->callPrivate(new $class(), 'checkoutValidator');
        $message = $type === 'pending_order'
            ? $this->callPrivate($validator, 'pendingOrderMessage')
            : ($this->callPrivate($validator, 'amountErrors', $total)[0] ?? '');

        return trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $message)));
    }

    public function rejectedNotice(): string
    {
        $class = get_class($this->gateway());

        return $class::rejectedPaymentMessage();
    }

    public function orderTotal(int $orderId): float
    {
        return (float) wc_get_order($orderId)->get_total();
    }

    public function order(int $orderId): OrderSnapshot
    {
        $this->flush();
        $order = wc_get_order($orderId);

        if (!$order instanceof WC_Order) {
            throw new \RuntimeException("Order {$orderId} not found");
        }

        $notes = array_map(function ($note) {
            return wp_strip_all_tags($note->content);
        }, wc_get_order_notes(['order_id' => $orderId, 'order' => 'ASC']));

        return new OrderSnapshot(
            $orderId,
            $order->get_status(),
            (string) $order->get_meta('_p2p_status'),
            (string) $order->get_meta('_p2p_request_id'),
            (string) $order->get_meta('_p2p_authorization'),
            (string) $order->get_transaction_id(),
            $notes
        );
    }

    /**
     * Same per-order processing the cron runs, limited to one order so other orders of the store are not touched.
     */
    public function runCron(int $orderId): void
    {
        $order = $this->order($orderId);
        $class = get_class($this->gateway());
        $class::processPendingOrder($orderId, $order->requestId);
    }

    /**
     * Same check WooCommerce runs in wc_cancel_unpaid_orders() when the hold stock time is over,
     * limited to one order so other unpaid orders of the store are not cancelled.
     */
    public function runUnpaidOrderCancellation(int $orderId): void
    {
        $this->flush();
        $order = wc_get_order($orderId);
        $cancel = apply_filters('woocommerce_cancel_unpaid_order', 'checkout' === $order->get_created_via(), $order);

        if ($cancel) {
            $order->update_status('cancelled', __('Unpaid order cancelled - time limit reached.', 'woocommerce'));
        }
    }

    public function pluginVersion(): string
    {
        $class = get_class($this->gateway());

        return defined("{$class}::VERSION") ? (string) constant("{$class}::VERSION") : 'unknown';
    }

    /**
     * The white label builds rename the notification route, it is read from the installed gateway.
     */
    public function notificationUrl(): string
    {
        $class = get_class($this->gateway());

        return rest_url($class::getPaymentEndpoint());
    }

    public function processUrl(int $orderId): string
    {
        $this->flush();

        return urldecode((string) wc_get_order($orderId)->get_meta('_p2p_process_url'));
    }

    /**
     * The notification the payment service sends for the current state of the session. The service of the
     * test environment cannot reach a local store, so the runner sends it signed with the store credentials.
     */
    public function notification(int $orderId, ?string $signature = null): array
    {
        $requestId = $this->order($orderId)->requestId;
        $status = $this->gateway()->client()->query($requestId)->status();
        $tranKey = (string) (get_option($this->settingsOption(), [])['tran_key'] ?? '');

        return [
            'status' => $status->toArray(),
            'requestId' => (int) $requestId,
            'reference' => (string) $orderId,
            'signature' => $signature
                ?? 'sha256:' . hash('sha256', $requestId . $status->status() . $status->date() . $tranKey),
        ];
    }

    public function approvedNote(): string
    {
        return __('Payment approved', 'woocommerce-gateway-translations');
    }

    public function checkoutUrl(): string
    {
        return wc_get_checkout_url();
    }

    public function billingAddress(): array
    {
        return [
            'first_name' => 'Verification',
            'last_name' => 'Customer',
            'company' => '',
            'address_1' => 'Calle 1 # 2-3',
            'address_2' => '',
            'city' => 'Ciudad',
            'state' => WC()->countries->get_base_state(),
            'postcode' => '110111',
            'country' => WC()->countries->get_base_country(),
            'email' => 'e2e-verification@example.test',
            'phone' => '3001234567',
        ];
    }

    /**
     * @return mixed
     */
    private function callPrivate(object $object, string $method, ...$arguments)
    {
        $reflection = new \ReflectionMethod($object, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($object, ...$arguments);
    }

    private function settingsOption(): string
    {
        return "woocommerce_{$this->gatewayId}_settings";
    }

    private function flush(): void
    {
        wp_cache_flush();
    }
}

class OrderSnapshot
{
    /** @var int */
    public $id;

    /** @var string */
    public $status;

    /** @var string */
    public $paymentStatus;

    /** @var string */
    public $requestId;

    /** @var string */
    public $authorization;

    /** @var string */
    public $transactionId;

    /** @var string[] */
    public $notes;

    public function __construct(
        int $id,
        string $status,
        string $paymentStatus,
        string $requestId,
        string $authorization,
        string $transactionId,
        array $notes
    ) {
        $this->id = $id;
        $this->status = $status;
        $this->paymentStatus = $paymentStatus;
        $this->requestId = $requestId;
        $this->authorization = $authorization;
        $this->transactionId = $transactionId;
        $this->notes = $notes;
    }

    public function notesContaining(string $text): int
    {
        return count(array_filter($this->notes, function ($note) use ($text) {
            return stripos($note, $text) !== false;
        }));
    }
}
