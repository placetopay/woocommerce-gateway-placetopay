<?php

namespace PlacetoPay\PaymentMethod\Order;

use WC_Order;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * Adds the promotion WebCheckout applied to the order totals the buyer sees.
 * Uses the order totals filter so it works in classic templates and in the block order confirmation.
 */
class PromotionTotals
{
    /**
     * @param array $totals
     * @param WC_Order $order
     * @return array
     */
    public static function addRows($totals, $order): array
    {
        $totals = (array) $totals;

        if (!$order instanceof WC_Order) {
            return $totals;
        }

        $promotion = OrderMeta::promotion($order);

        if (!$promotion) {
            return $totals;
        }

        $currency = ['currency' => $order->get_currency()];

        $totals['p2p_promotion_discount'] = [
            'label' => __('Promotion discount:', 'woocommerce-gateway-translations'),
            'value' => '-' . wc_price($promotion['discount'], $currency),
        ];

        $totals['p2p_promotion_paid'] = [
            'label' => __('Total paid:', 'woocommerce-gateway-translations'),
            'value' => wc_price($promotion['paid'], $currency),
        ];

        return $totals;
    }
}
