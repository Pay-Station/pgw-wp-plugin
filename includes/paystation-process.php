<?php

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Handle response from PayStation gateway
add_action('woocommerce_api_wc_gateway_paystation', 'paystation_payment_response_handler');

// Recover callbacks whose query string got mangled, e.g. when PayStation appends
// "?status=..." to a callback URL that already contains a query string.
add_action('init', 'paystation_maybe_handle_mangled_callback', 9);

function paystation_maybe_handle_mangled_callback() {
    if (!isset($_GET['wc-api']) || !function_exists('wc_get_order')) {
        return;
    }

    $wc_api = sanitize_text_field(wp_unslash($_GET['wc-api']));

    // Normal wc-api request: let WooCommerce's API router fire the action.
    if ($wc_api === 'wc_gateway_paystation') {
        return;
    }

    if (strpos($wc_api, 'wc_gateway_paystation?') !== 0) {
        return;
    }

    parse_str(substr($wc_api, strpos($wc_api, '?') + 1), $params);
    foreach ($params as $key => $value) {
        if (!isset($_GET[$key])) {
            $_GET[$key] = $value;
        }
    }

    paystation_payment_response_handler();
}

function paystation_get_callback_param($key) {
    if (isset($_GET[$key]) && $_GET[$key] !== '') {
        return sanitize_text_field(wp_unslash($_GET[$key]));
    }

    if (isset($_POST[$key]) && $_POST[$key] !== '') {
        return sanitize_text_field(wp_unslash($_POST[$key]));
    }

    return '';
}

function paystation_payment_response_handler() {
    $status         = strtolower(paystation_get_callback_param('status'));
    $invoice_number = paystation_get_callback_param('invoice_number');
    $trx_id         = paystation_get_callback_param('trx_id');

    if (empty($invoice_number)) {
        wp_die(esc_html__('Invalid payment response.', 'paystation_payment_gateway'));
    }

    // Extract WooCommerce Order ID from invoice_number: e.g., WP941-1741945382-33410
    $invoice_parts = explode('-', $invoice_number);
    $order_id      = absint(end($invoice_parts));
    $order         = $order_id ? wc_get_order($order_id) : false;

    if (!$order) {
        error_log("PayStation Gateway: Order not found for invoice: {$invoice_number}");
        wp_die(esc_html__('Order not found.', 'paystation_payment_gateway'));
    }

    // Check Transaction Status
    $response = wp_remote_post('https://api.paystation.com.bd/transaction-status', array(
        'method' => 'POST',
        'body' => array(
            'invoice_number' => $invoice_number,
        ),
        'headers' => array(
            'merchantId' => get_option('merchant_id'),
        ),
        'timeout' => 60,
    ));

    $result = array();
    if (!is_wp_error($response)) {
        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        if (is_array($decoded)) {
            $result = $decoded;
        }
    }

    $status_code = isset($result['status_code']) ? (string) $result['status_code'] : '';
    $trx_status  = isset($result['data']['trx_status']) ? strtolower((string) $result['data']['trx_status']) : '';

    $payment_successful = $status_code === '200'
        && in_array($trx_status, array('successful', 'success', 'completed'), true);

    if ($payment_successful) {
        if (!$order->is_paid()) {
            $order->payment_complete($trx_id);
            $order->update_status('completed');
            $order->add_order_note("Payment completed via PayStation. Transaction ID: {$trx_id}");
        }

        // Redirect to thank you page with status query
        $redirect_url = add_query_arg(
            'status',
            $trx_status,
            $order->get_checkout_order_received_url()
        );
    } else {
        if (!$order->is_paid()) {
            $is_cancelled = in_array($status, array('canceled', 'cancelled', 'cancel'), true);
            $order->update_status(
                $is_cancelled ? 'cancelled' : 'failed',
                'PayStation payment failed or cancelled.'
            );
        }

        // Retrieve fail_url from WordPress options
        $redirect_url = get_option('paystation_fail_url', '');

        if (empty($redirect_url)) {
            $redirect_url = function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/');

            if (function_exists('wc_add_notice') && !empty(WC()->session)) {
                wc_add_notice(__('Payment failed or was cancelled. Please try again.', 'paystation_payment_gateway'), 'error');
            }
        }
    }

    if (empty($redirect_url)) {
        $redirect_url = home_url('/');
    }

    wp_redirect($redirect_url);
    exit;
}
