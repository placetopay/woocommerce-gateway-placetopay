<?php

namespace E2E;

/**
 * Scenarios of VERIFICATION.md. The buyer uses a real browser: adds the E2E product (stock 10) to the
 * cart, fills the checkout form, selects the gateway, pays on the checkout page of the payment service
 * test environment and goes back to the store. The runner checks the page the buyer sees and the order,
 * the stock and the notes in the store.
 */
class Scenarios
{
    const STOCK = Store::PRODUCT_STOCK;

    /**
     * @var Store
     */
    private $store;

    /**
     * @var Browser
     */
    private $browser;

    /**
     * @var int
     */
    private $productId;

    /**
     * @var array<int, array{scenario: string, check: string, result: string, detail: string}>
     */
    private $results = [];

    /**
     * @var string
     */
    private $current = '';

    public function __construct(Store $store, Browser $browser)
    {
        $this->store = $store;
        $this->browser = $browser;
    }

    /**
     * @return array<string, callable>
     */
    public function all(): array
    {
        return [
            'approved_on_return' => [$this, 'approvedOnReturn'],
            'approved_then_notification' => [$this, 'approvedThenNotification'],
            'approved_by_notification_only' => [$this, 'approvedByNotificationOnly'],
            'approved_by_cron_only' => [$this, 'approvedByCronOnly'],
            'rejected_then_retry' => [$this, 'rejectedThenRetry'],
            'pending_payment' => [$this, 'pendingPayment'],
            'partial_payment_then_balance' => [$this, 'partialPaymentThenBalance'],
            'buyer_cancels_payment' => [$this, 'buyerCancelsPayment'],
            'unpaid_order_with_open_session' => [$this, 'unpaidOrderWithOpenSession'],
            'notification_invalid_signature' => [$this, 'notificationInvalidSignature'],
            'pending_orders_blocked' => [$this, 'pendingOrdersBlocked'],
            'maximum_amount_blocked' => [$this, 'maximumAmountBlocked'],
            'saved_card_of_another_gateway' => [$this, 'savedCardOfAnotherGateway'],
            'approved_return_to_my_orders' => [$this, 'approvedReturnToMyOrders'],
        ];
    }

    public function run(string $name, callable $scenario, array $settings): void
    {
        $this->current = $name;
        $this->store->configure($settings);
        $this->productId = $this->store->productId();
        $this->store->resetCart($this->store->customerId());
        $this->browser->resetSession();

        try {
            $scenario();
        } catch (SkipScenario $skip) {
            $this->record('scenario', 'SKIP', $skip->getMessage());
        } catch (\Throwable $exception) {
            $this->record('scenario finished without errors', 'FAIL', $exception->getMessage());
        }
    }

    public function results(): array
    {
        return $this->results;
    }

    public function approvedOnReturn(): void
    {
        $orderId = $this->startPayment();

        $page = $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current);

        $this->checkApprovedPage($orderId, $page);
        $this->checkApproved($orderId);

        $order = $this->store->order($orderId);
        $this->check('approved transaction saved as transaction id', $order->transactionId !== '', $order->transactionId);
    }

    public function approvedThenNotification(): void
    {
        $orderId = $this->startPayment();

        $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current);
        $response = $this->notify($orderId);

        $this->check('notification accepted', $this->notificationSuccess($response) === true, $response);
        $this->checkApproved($orderId);
    }

    public function approvedByNotificationOnly(): void
    {
        $orderId = $this->startPayment();

        $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current, ['noReturn' => true]);
        $this->check('order still pending before the notification', $this->store->order($orderId)->status === 'pending', $this->store->order($orderId)->status);

        $response = $this->notify($orderId);

        $this->check('notification accepted', $this->notificationSuccess($response) === true, $response);
        $this->checkApproved($orderId);
    }

    public function approvedByCronOnly(): void
    {
        $orderId = $this->startPayment();

        $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current, ['noReturn' => true]);
        $this->store->runCron($orderId);

        $this->checkApproved($orderId);
    }

    public function rejectedThenRetry(): void
    {
        $orderId = $this->startPayment();

        $page = $this->browser->pay($this->store->processUrl($orderId), 'rejected', $this->current);
        $order = $this->store->order($orderId);

        $this->check('buyer sent back to the checkout', $this->samePath($page['storeRedirect'] ?? '', $this->store->checkoutUrl()), $page['storeRedirect'] ?? '');
        $this->checkNotice($page, $this->store->rejectedNotice());
        $this->check('order failed', $order->status === 'failed', $order->status);
        $this->check('rejection reason in the notes', $order->notesContaining('rechaz') > 0, implode(' | ', $order->notes));
        $this->check('stock not reduced', $this->stock() === self::STOCK, (string) $this->stock());
        $this->check('cart kept to retry', $this->browser->cartItems() === 1, (string) $this->browser->cartItems());

        $retryOrderId = $this->placeOrder("{$this->current}-retry", false);
        $page = $this->browser->pay($this->store->processUrl($retryOrderId), 'approved', "{$this->current}-retry-paid");

        $this->checkApprovedPage($retryOrderId, $page);
        $this->checkApproved($retryOrderId);
    }

    public function pendingPayment(): void
    {
        $orderId = $this->startPayment();

        $page = $this->browser->pay($this->store->processUrl($orderId), 'pending', $this->current);
        $order = $this->store->order($orderId);

        $this->check('buyer sent to the order received page', strpos($page['storeRedirect'] ?? '', 'order-received') !== false, $page['storeRedirect'] ?? '');
        $this->checkOrderPage($orderId, $page, 'on-hold');
        $this->check('order on hold while the payment is confirmed', $order->status === 'on-hold', $order->status);
        $this->check('stock reserved for the pending payment', $this->stock() === self::STOCK - 1, (string) $this->stock());

        $response = $this->notify($orderId);
        $this->check('notification of the pending payment accepted', $this->notificationSuccess($response) === true, $response);

        $this->store->runCron($orderId);
        $order = $this->store->order($orderId);
        $this->check('cron keeps the order on hold or resolves it', in_array($order->status, ['on-hold', 'processing', 'failed'], true), $order->status);
        $this->check('stock consistent with the result', $this->stock() === ($order->status === 'failed' ? self::STOCK : self::STOCK - 1), "{$order->status}, stock {$this->stock()}");
    }

    public function partialPaymentThenBalance(): void
    {
        $orderId = $this->startPayment();
        $paid = (int) (Store::PRODUCT_PRICE / 2);

        $page = $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current, ['amount' => $paid]);
        $order = $this->store->order($orderId);
        $details = $page['orderPage']['details'] ?? [];
        $this->info('order page', $details);

        $this->check('order pending to pay the balance', $order->status === 'pending', $order->status);
        $this->check('payment status APPROVED_PARTIAL', $order->paymentStatus === 'APPROVED_PARTIAL', $order->paymentStatus);
        $this->check('stock reduced with the first payment', $this->stock() === self::STOCK - 1, (string) $this->stock());
        $this->check('order page shows the amount paid', $this->hasAmount($details, $paid), json_encode($details));
        $this->check('order page shows the balance', $this->hasAmount($details, $this->store->orderTotal($orderId) - $paid), json_encode($details));

        $page = $this->browser->pay($this->store->processUrl($orderId), 'approved', "{$this->current}-balance");

        $this->checkApprovedPage($orderId, $page);
        $this->checkApproved($orderId);
    }

    public function buyerCancelsPayment(): void
    {
        $orderId = $this->startPayment();

        $page = $this->browser->cancel($this->store->processUrl($orderId), $this->current);
        $order = $this->store->order($orderId);

        $this->check('buyer sent back to the checkout', $this->samePath($page['storeRedirect'] ?? '', $this->store->checkoutUrl()), $page['storeRedirect'] ?? '');
        $this->checkNotice($page, $this->store->rejectedNotice());
        $this->check('order failed', $order->status === 'failed', $order->status);
        $this->check('stock not reduced', $this->stock() === self::STOCK, (string) $this->stock());
        $this->check('cart kept to retry', $this->browser->cartItems() === 1, (string) $this->browser->cartItems());
    }

    public function unpaidOrderWithOpenSession(): void
    {
        $orderId = $this->startPayment();

        $this->store->runUnpaidOrderCancellation($orderId);
        $order = $this->store->order($orderId);

        $this->check('order not cancelled while the session can be paid', $order->status === 'pending', $order->status);
        $this->check('stock not reduced', $this->stock() === self::STOCK, (string) $this->stock());
    }

    public function notificationInvalidSignature(): void
    {
        $orderId = $this->startPayment();

        $response = $this->notify($orderId, 'sha256:' . str_repeat('0', 64));
        $order = $this->store->order($orderId);

        $this->check('notification rejected', $this->notificationSuccess($response) === false, $response);
        $this->check('order unchanged', $order->status === 'pending', $order->status);
    }

    public function pendingOrdersBlocked(): void
    {
        $this->store->cancelOrdersAwaitingPayment($this->store->customerId());
        $orderId = $this->startPayment();

        $this->browser->pay($this->store->processUrl($orderId), 'pending', $this->current);
        $this->check('first order on hold', $this->store->order($orderId)->status === 'on-hold', $this->store->order($orderId)->status);

        $this->checkBlocked("{$this->current}-second", true, $this->store->checkoutMessage('pending_order'));
    }

    /**
     * The buyer has a default saved card of another gateway (WooCommerce preselects it) and pays with this one:
     * the order must keep this gateway as its payment method.
     */
    public function savedCardOfAnotherGateway(): void
    {
        $customerId = $this->store->customerId();
        $this->store->addSavedCardOfAnotherGateway($customerId);

        try {
            $orderId = $this->startPayment();
            $this->check('payment method of the order while paying', $this->store->paymentMethod($orderId) === $this->store->gatewayId(), $this->store->paymentMethod($orderId));

            $status = $this->browser->cartUpdate();
            $this->check('cart updated by the buyer while paying', $status === 200, (string) $status);
            $this->check('payment method kept after the cart update', $this->store->paymentMethod($orderId) === $this->store->gatewayId(), $this->store->paymentMethod($orderId));

            $status = $this->browser->checkoutRefresh();
            $this->check('checkout opened by the buyer while paying', $status === 200, (string) $status);
            $this->check('payment method kept after the checkout is opened', $this->store->paymentMethod($orderId) === $this->store->gatewayId(), $this->store->paymentMethod($orderId));

            $page = $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current);

            $this->checkApprovedPage($orderId, $page);
            $this->checkApproved($orderId);
            $this->check('payment method of the approved order', $this->store->paymentMethod($orderId) === $this->store->gatewayId(), $this->store->paymentMethod($orderId));
        } finally {
            $this->store->removeSavedCardsOfAnotherGateway($customerId);
        }
    }

    /**
     * The redirect page setting sends the buyer to the orders of My account instead of the order received page,
     * where WooCommerce does not empty the cart.
     */
    public function approvedReturnToMyOrders(): void
    {
        $orderId = $this->startPayment();

        $this->browser->pay($this->store->processUrl($orderId), 'approved', $this->current);

        $this->checkApproved($orderId);
        $items = $this->browser->cartItems();
        $this->check('cart emptied after the payment', $items === 0, (string) $items);
    }

    public function maximumAmountBlocked(): void
    {
        $total = Store::PRODUCT_PRICE * 1.19;
        $this->checkBlocked($this->current, true, $this->store->checkoutMessage('maximum_amount', $total));
    }

    /**
     * The buyer places the order and reaches the checkout page of the payment service.
     */
    private function startPayment(): int
    {
        $orderId = $this->placeOrder($this->current);
        $order = $this->store->order($orderId);

        $this->check('while paying: payment session created', $order->requestId !== '', $order->requestId);
        $this->check('while paying: order pending', $order->status === 'pending', $order->status);
        $this->check('while paying: stock not reduced', $this->stock() === self::STOCK, (string) $this->stock());
        $this->check('while paying: cart kept', $this->browser->cartItems() === 1, (string) $this->browser->cartItems());

        return $orderId;
    }

    /**
     * @param bool $addToCart false when the buyer pays again with the products already in the cart.
     */
    private function placeOrder(string $screenshot, bool $addToCart = true): int
    {
        $result = $this->browser->checkout(
            $this->store->checkoutUrl(),
            $addToCart ? $this->productId : null,
            $this->store->gatewayId(),
            $this->store->billingAddress(),
            "{$screenshot}-checkout"
        );

        $this->check('gateway offered in the checkout', in_array($this->store->gatewayId(), $result['methods'] ?? [], true), implode(', ', $result['methods'] ?? []));

        $orderId = (int) ($result['orderId'] ?? 0);

        if (!empty($result['processUrl'])) {
            // Only the lightbox needs the receipt page, the runs use redirection.
            $this->check('buyer sent straight to the payment service', empty($result['receiptPage']), 'went through the receipt page');
        }

        if (empty($result['processUrl']) || !$orderId) {
            throw new \RuntimeException('The order did not reach the payment service: ' . implode(' | ', $result['notices'] ?? []));
        }

        $requestId = $this->store->order($orderId)->requestId;
        $this->check('buyer sent to the payment service with the session of the order', strpos($result['processUrl'], "/{$requestId}/") !== false, $result['processUrl']);

        return $orderId;
    }

    private function checkBlocked(string $screenshot, bool $addToCart, string $expectedMessage): void
    {
        $result = $this->browser->checkout(
            $this->store->checkoutUrl(),
            $addToCart ? $this->productId : null,
            $this->store->gatewayId(),
            $this->store->billingAddress(),
            "{$screenshot}-checkout"
        );

        $notices = $result['notices'] ?? [];
        $this->info('checkout notices', $notices);

        $this->check('buyer does not reach the payment service', empty($result['processUrl']), $result['processUrl'] ?? '');
        $this->check('checkout shows the reason to the buyer', $expectedMessage !== '' && count(array_filter($notices, function ($notice) use ($expectedMessage) {
            return strpos($notice, $expectedMessage) !== false;
        })) > 0, "expected \"{$expectedMessage}\", shown " . json_encode($notices, JSON_UNESCAPED_UNICODE));
    }

    private function checkApprovedPage(int $orderId, array $page): void
    {
        $this->check('buyer sent to the order received page', strpos($page['storeRedirect'] ?? '', 'order-received') !== false, $page['storeRedirect'] ?? '');
        $this->checkOrderPage($orderId, $page, 'processing');
    }

    /**
     * Payment details of the order received page against the order.
     */
    private function checkOrderPage(int $orderId, array $page, string $status): void
    {
        $orderPage = $page['orderPage'] ?? null;

        if (!$orderPage) {
            $this->check('order received page shown', false, $page['finalUrl'] ?? '');

            return;
        }

        $details = $orderPage['details'];
        $order = $this->store->order($orderId);
        $values = array_values($details);
        $this->info('order page', ['notice' => $orderPage['notice']] + $details);

        $this->check('order page: message for the payment status', $orderPage['notice'] !== '', $orderPage['notice']);
        $this->check('order page: order status', in_array($this->store->orderStatusLabel($status), $values, true), json_encode($details));
        $this->check('order page: order number', in_array((string) $orderId, $values, true), json_encode($details));
        $this->check('order page: total', $this->hasAmount($details, $this->store->orderTotal($orderId)), json_encode($details));
        $this->check('order page: payment method', in_array($this->store->gatewayTitle(), $values, true), json_encode($details));

        if ($status === 'processing') {
            $this->check('order page: authorization of the payment', $order->authorization !== '' && in_array($order->authorization, $values, true), json_encode($details));
        }
    }

    private function checkNotice(array $page, string $expected): void
    {
        $notices = $page['notices'] ?? [];
        $this->info('notices', $notices);

        $this->check('buyer sees why the payment was not completed', count(array_filter($notices, function ($notice) use ($expected) {
            return strpos($notice, $expected) !== false;
        })) > 0, json_encode($notices));
    }

    private function checkApproved(int $orderId): void
    {
        $order = $this->store->order($orderId);

        $this->check("order {$orderId} processing", $order->status === 'processing', $order->status);
        $this->check('stock reduced once', $this->stock() === self::STOCK - 1, (string) $this->stock());
        $this->check('one approval note', $order->notesContaining($this->store->approvedNote()) === 1, implode(' | ', $order->notes));
    }

    /**
     * Sends the notification of the payment service to the store, the response body is returned.
     */
    private function notify(int $orderId, ?string $signature = null): string
    {
        $response = wp_remote_post($this->store->notificationUrl(), [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => wp_json_encode($this->store->notification($orderId, $signature)),
            'timeout' => 60,
        ]);

        return is_wp_error($response) ? $response->get_error_message() : wp_remote_retrieve_body($response);
    }

    private function notificationSuccess(string $response): ?bool
    {
        $data = json_decode($response, true);

        return isset($data['success']) ? (bool) $data['success'] : null;
    }

    private function hasAmount(array $details, float $amount): bool
    {
        $digits = preg_replace('/\D/', '', number_format($amount, wc_get_price_decimals(), '', ''));

        foreach ($details as $value) {
            if (preg_replace('/\D/', '', (string) $value) === $digits) {
                return true;
            }
        }

        return false;
    }

    private function stock(): int
    {
        return $this->store->stock($this->productId);
    }

    private function samePath(string $url, string $expected): bool
    {
        return rtrim((string) parse_url($url, PHP_URL_PATH), '/') === rtrim((string) parse_url($expected, PHP_URL_PATH), '/');
    }

    private function info(string $label, array $data): void
    {
        $this->record($label, 'INFO', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function check(string $check, bool $passed, string $detail = ''): void
    {
        $this->record($check, $passed ? 'PASS' : 'FAIL', $passed ? '' : $detail);
    }

    private function record(string $check, string $result, string $detail): void
    {
        $this->results[] = [
            'scenario' => $this->current,
            'check' => $check,
            'result' => $result,
            'detail' => $detail,
        ];
    }
}
