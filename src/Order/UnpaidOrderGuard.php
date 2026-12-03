<?php

namespace PlacetoPay\PaymentMethod\Order;

use Dnetix\Redirection\Entities\Status;
use Dnetix\Redirection\PlacetoPay;
use Exception;
use PlacetoPay\PaymentMethod\Logger\GatewayLogger;
use PlacetoPay\PaymentMethod\Payment\PaymentResultHandler;
use WC_Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class UnpaidOrderGuard
{
    const OPEN_SESSION_STATUSES = [
        Status::ST_OK,
        Status::ST_PENDING,
        Status::ST_PENDING_VALIDATION,
        Status::ST_APPROVED_PARTIAL,
        Status::ST_FAILED,
    ];

    /**
     * @var PaymentResultHandler
     */
    private $results;

    /**
     * @var GatewayLogger
     */
    private $logger;

    /**
     * @var callable(): PlacetoPay
     */
    private $client;

    /**
     * @var string
     */
    private $paymentMethod;

    public function __construct(
        PaymentResultHandler $results,
        GatewayLogger $logger,
        callable $client,
        string $paymentMethod
    ) {
        $this->results = $results;
        $this->logger = $logger;
        $this->client = $client;
        $this->paymentMethod = $paymentMethod;
    }

    public function shouldCancel(bool $cancel, WC_Order $order): bool
    {
        if (!$cancel || $order->get_payment_method() !== $this->paymentMethod) {
            return $cancel;
        }

        $requestId = (string) OrderMeta::get($order, OrderMeta::REQUEST_ID);

        if ($requestId === '') {
            return $cancel;
        }

        try {
            $transactionInfo = ($this->client)()->query($requestId);
        } catch (Exception $exception) {
            $this->logger->log('Unpaid order kept, the session could not be queried', 'cron', 'error', [
                'event' => 'order.unpaid_query_failed',
                'order_id' => $order->get_id(),
                'request_id' => $requestId,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }

        $this->results->handle($order, $transactionInfo, true);

        $sessionStatus = $transactionInfo->status()->status();
        $cancel = $order->has_status('pending') && !in_array($sessionStatus, self::OPEN_SESSION_STATUSES, true);

        $this->logger->log('Unpaid order checked before cancelling', 'cron', 'info', [
            'event' => 'order.unpaid_checked',
            'order_id' => $order->get_id(),
            'request_id' => $requestId,
            'session_status' => $sessionStatus,
            'order_status' => $order->get_status(),
            'cancel' => $cancel,
        ]);

        return $cancel;
    }
}
