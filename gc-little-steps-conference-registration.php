<?php
/*
Plugin Name: GC Little Steps Conference Registration
Description: Connects Elementor conference registration forms with WooCommerce conference ticket orders and payment tracking.
Version: 1.1.1
Author: Greencode
*/



/**
 * Site-specific conference registration integration.
 *
 * This plugin connects Elementor registration forms
 * to matching WooCommerce conference ticket products.
 *
 * Main flow:
 * 1. Elementor form is submitted.
 * 2. A unique submission_uid is injected into the hidden Elementor field.
 * 3. The number of requested tickets is calculated from the form fields:
 *    - parti_2 = "כן" means 2 participants/tickets.
 *    - parti_3 = "כן" means 3 participants/tickets.
 *    - otherwise the default is 1 ticket.
 * 4. The WooCommerce ticket product is added to cart with the calculated quantity.
 * 5. After successful payment, the matching Elementor submission is updated with:
 *    - orderNo
 *    - paid_quantity
 *
 * Assumptions:
 * - Elementor Pro is active.
 * - WooCommerce is active.
 * - Supported form names and product IDs are defined in gc_get_conference_configs().
 * - The Elementor form contains these hidden fields:
 *   - submission_uid
 *   - orderNo
 *   - paid_quantity
 * - The Elementor form contains radio fields:
 *   - parti_2
 *   - parti_3
 * - The "yes" value in participant fields is exactly: "כן".
 *
 * This is a site-specific plugin and is not intended as a generic reusable plugin.
 */

if (!defined('ABSPATH')) {
    exit;
}

define('GC_FIELD_SUBMISSION_UID', 'submission_uid');
define('GC_FIELD_ORDER_NO', 'orderNo');
define('GC_FIELD_PAID_QUANTITY', 'paid_quantity');

function gc_get_conference_configs()
{
    return [
        'subscribe_to_conferance' => [
            'form_name' => 'subscribe_to_conferance',
            'product_id' => 19859,
            'title' => 'מפגש בקר צעדים קטנים',
            'start' => '20261102T160000',
            'end' => '20261102T193000',
            'details' => "תודה על הרשמתך לכנס צעדים קטנים.\n\nבמתחם כפר המכביה יש חניה בתשלום של 50 ש\"ח ליום שלם. לבעלי תו נכה החניה חינם.",
            'location' => 'מלון כפר המכביה, רמת גן',
        ],
        'subscribe_to_conferance_3_11' => [
            'form_name' => 'subscribe_to_conferance_3_11',
            'product_id' => 19914,
            'title' => 'כנס צעדים קטנים',
            'start' => '20261103T083000',
            'end' => '20261103T170000',
            'details' => "תודה על הרשמתך לכנס צעדים קטנים.\n\nבמתחם כפר המכביה יש חניה בתשלום של 50 ש\"ח ליום שלם. לבעלי תו נכה החניה חינם.",
            'location' => 'מלון כפר המכביה, רמת גן',
        ],
    ];
}

function gc_get_conference_config_by_form_name($form_name)
{
    $configs = gc_get_conference_configs();
    return $configs[$form_name] ?? null;
}

function gc_get_conference_config_by_product_id($product_id)
{
    foreach (gc_get_conference_configs() as $config) {
        if ((int) $config['product_id'] === (int) $product_id) {
            return $config;
        }
    }
    return null;
}

function gc_get_conference_config_by_order($order)
{
    foreach ($order->get_items() as $item) {
        $config = gc_get_conference_config_by_product_id($item->get_product_id());
        if ($config) {
            return $config;
        }
    }
    return null;
}



// Simple logging function for debugging purposes
function gc_conference_log($message, $data = null)
{

    $log_dir = WP_CONTENT_DIR . '/logs';

    if (!file_exists($log_dir)) {
        wp_mkdir_p($log_dir);
    }

    $log_file = $log_dir . '/log_conference.txt';

    $timestamp = current_time('Y-m-d H:i:s');

    $log_entry = "\n[$timestamp] ";

    if (is_array($message) || is_object($message)) {
        $log_entry .= print_r($message, true);
    } else {
        $log_entry .= $message;
    }

    if ($data !== null) {
        $log_entry .= "\n";
        $log_entry .= print_r($data, true);
    }

    $log_entry .= "\n-------------------------\n";

    file_put_contents($log_file, $log_entry, FILE_APPEND);
}


// Helper function to calculate requested quantity based on form fields

function gc_get_requested_quantity($fields)
{
    $quantity = 1;

    $parti_2 = $fields['parti_2']['value'] ?? '';
    $parti_3 = $fields['parti_3']['value'] ?? '';

    if ($parti_2 === 'כן') {
        $quantity = 2;
    }

    if ($parti_3 === 'כן') {
        $quantity = 3;
    }

    return $quantity;
}



// Helper function to check if an order contains a conference ticket
function gc_order_has_conference_ticket($order)
{
    foreach ($order->get_items() as $item) {
        if (gc_get_conference_config_by_product_id($item->get_product_id())) {
            return true;
        }
    }

    return false;
}

// Helper function to generate Google Calendar event URL for the conference
function gc_get_conference_google_calendar_url($config)
{
    if (!$config) {
        return '';
    }

    return add_query_arg([
        'action' => 'TEMPLATE',
        'text' => $config['title'],
        'dates' => $config['start'] . '/' . $config['end'],
        'details' => $config['details'],
        'location' => $config['location'],
    ], 'https://calendar.google.com/calendar/render');
}

//Service-like / business logic functions 
// Helper function to find Elementor submission by submission_uid
function gc_find_elementor_submission_by_uid($submission_uid)
{
    global $wpdb;

    $table = $wpdb->prefix . 'e_submissions_values';

    $result = $wpdb->get_row(
        $wpdb->prepare(
            "
            SELECT *
            FROM $table
            WHERE `key` = %s
            AND `value` = %s
            LIMIT 1
            ",
            'submission_uid',
            $submission_uid
        ),
        ARRAY_A
    );

    gc_conference_log('Elementor submission lookup result', $result);

    return $result;
}

// Helper function to update Elementor submission values by submission ID
function gc_update_elementor_submission_values($elementor_submission_id, $data)
{
    global $wpdb;

    $table = $wpdb->prefix . 'e_submissions_values';

    foreach ($data as $key => $value) {
        $updated = $wpdb->update(
            $table,
            ['value' => $value],
            [
                'submission_id' => $elementor_submission_id,
                'key' => $key,
            ],
            ['%s'],
            ['%d', '%s']
        );

        gc_conference_log('Updated Elementor submission field', [
            'submission_id' => $elementor_submission_id,
            'key' => $key,
            'value' => $value,
            'updated' => $updated,
        ]);
    }
}

// Main function to update Elementor submission by submission_uid with new data
function gc_update_elementor_submission_by_uid($submission_uid, $data)
{
    if (!$submission_uid) {
        gc_conference_log('ERROR: missing submission_uid in update function', $data);
        return false;
    }



    gc_conference_log('Update Elementor submission by UID', [
        'submission_uid' => $submission_uid,
        'data' => $data,
    ]);


    $submission_row = gc_find_elementor_submission_by_uid($submission_uid);

    if (!$submission_row) {
        gc_conference_log('ERROR: Elementor submission not found by UID', [
            'submission_uid' => $submission_uid,
        ]);

        return false;
    }


    $elementor_submission_id = (int) $submission_row['submission_id'];

    gc_update_elementor_submission_values($elementor_submission_id, $data);


    return true;
}



// Hooks / entry points





add_action('elementor_pro/forms/validation', 'gc_add_submission_uid_before_save', 10, 2);

function gc_add_submission_uid_before_save($record, $ajax_handler)
{
    $form_name = $record->get_form_settings('form_name');

    if (!gc_get_conference_config_by_form_name($form_name)) {
        return;
    }

    $submission_id = uniqid('sub_', true);

    $record->update_field(GC_FIELD_SUBMISSION_UID, 'value', $submission_id);
    $record->update_field(GC_FIELD_SUBMISSION_UID, 'raw_value', $submission_id);
}



add_action('elementor_pro/forms/new_record', 'gc_handle_conference_ticket_form', 10, 2);

function gc_handle_conference_ticket_form($record, $ajax_handler)
{
    $form_name = $record->get_form_settings('form_name');
    $config = gc_get_conference_config_by_form_name($form_name);

    if (!$config) {
        return;
    }

    gc_conference_log('Form submitted', ['form_name' => $form_name]);

    $fields = $record->get('fields');
    $quantity = gc_get_requested_quantity($fields);
    $product_id = $config['product_id'];

    $submission_id = $fields[GC_FIELD_SUBMISSION_UID]['value'] ?? '';
    gc_conference_log('Submission ID from hidden field', $submission_id);

    if (!$submission_id) {
        gc_conference_log('ERROR: submission_uid is empty in new_record');
        return;
    }

    if (!WC()->cart) {
        wc_load_cart();
    }

    WC()->cart->empty_cart();

    gc_conference_log('Calculated requested quantity', $quantity);

    WC()->cart->add_to_cart($product_id, $quantity, 0, [], [
        'submission_id' => $submission_id,
        'requested_quantity' => $quantity,
    ]);

    $ajax_handler->add_response_data('redirect_url', wc_get_checkout_url());
}




add_action('woocommerce_checkout_create_order', 'gc_save_conference_submission_id_to_order', 10, 2);

function gc_save_conference_submission_id_to_order($order, $data)
{

    foreach (WC()->cart->get_cart() as $cart_item) {

        if (!empty($cart_item['submission_id'])) {
            $order->update_meta_data('_conference_submission_id', $cart_item['submission_id']);
        }

        if (!empty($cart_item['requested_quantity'])) {
            $order->update_meta_data('_conference_requested_quantity', $cart_item['requested_quantity']);
        }
    }


    gc_conference_log('Saving submission ID to order', [
        'order_id' => $order->get_id(),
        'submission_id' => $cart_item['submission_id'] ?? '',
        'requested_quantity' => $cart_item['requested_quantity'] ?? '',
    ]);
}



add_action('woocommerce_thankyou', 'gc_log_conference_order_after_payment', 10, 1);

function gc_log_conference_order_after_payment($order_id)
{
    if (!$order_id) {
        return;
    }

    $order = wc_get_order($order_id);

    if (!$order) {
        return;
    }

    $submission_id = $order->get_meta('_conference_submission_id');
    $requested_quantity = $order->get_meta('_conference_requested_quantity');

    $paid_quantity = 0;

    foreach ($order->get_items() as $item) {
        $paid_quantity += $item->get_quantity();
    }

    gc_conference_log('Conference order completed flow', [
        'order_id' => $order_id,
        'order_number' => $order->get_order_number(),
        'submission_id' => $submission_id,
        'requested_quantity' => $requested_quantity,
        GC_FIELD_PAID_QUANTITY => $paid_quantity,
    ]);
}


add_action('woocommerce_admin_order_data_after_billing_address', 'gc_show_conference_data_in_admin_order');

function gc_show_conference_data_in_admin_order($order)
{
    $submission_id = $order->get_meta('_conference_submission_id');
    $requested_quantity = $order->get_meta('_conference_requested_quantity');

    if (!$submission_id && !$requested_quantity) {
        return;
    }

    $paid_quantity = 0;

    foreach ($order->get_items() as $item) {
        $paid_quantity += $item->get_quantity();
    }

    echo '<div class="conference-order-data">';
    echo '<h3>נתוני הרשמה לכנס</h3>';
    echo '<p><strong>Submission ID:</strong> ' . esc_html($submission_id) . '</p>';
    echo '<p><strong>כמות לפי הטופס:</strong> ' . esc_html($requested_quantity) . '</p>';
    echo '<p><strong>כמות ששולמה בפועל:</strong> ' . esc_html($paid_quantity) . '</p>';
    echo '</div>';
}



add_action('woocommerce_order_status_processing', 'gc_update_conference_submission_after_payment');
add_action('woocommerce_order_status_completed', 'gc_update_conference_submission_after_payment');
add_action('woocommerce_payment_complete', 'gc_update_conference_submission_after_payment');

function gc_update_conference_submission_after_payment($order_id)
{
    $order = wc_get_order($order_id);

    if (!$order) {
        return;
    }

    if ($order->get_meta('_conference_elementor_submission_updated')) {
        gc_conference_log('Elementor submission already updated for order', [
            'order_id' => $order_id,
        ]);
        return;
    }

    $submission_uid = $order->get_meta('_conference_submission_id');

    if (!$submission_uid) {
        gc_conference_log('ERROR: missing submission_uid on paid order', [
            'order_id' => $order_id,
        ]);
        return;
    }

    $paid_quantity = 0;

    foreach ($order->get_items() as $item) {
        $paid_quantity += $item->get_quantity();
    }

    gc_conference_log('Ready to update Elementor submission after paid order', [
        'order_id' => $order_id,
        'order_number' => $order->get_order_number(),

        'submission_uid' => $submission_uid,
        GC_FIELD_PAID_QUANTITY  => $paid_quantity,
    ]);

    $updated = gc_update_elementor_submission_by_uid($submission_uid, [
        GC_FIELD_ORDER_NO => $order->get_order_number(),
        GC_FIELD_PAID_QUANTITY => $paid_quantity,
    ]);

    if ($updated) {
        $order->update_meta_data('_conference_elementor_submission_updated', 1);
        $order->save();

        gc_conference_log('Marked Elementor submission as updated on order', [
            'order_id' => $order_id,
        ]);
    }
}


add_filter('woocommerce_available_payment_gateways', 'gc_disable_bacs_for_conference_ticket');

function gc_disable_bacs_for_conference_ticket($gateways)
{
    if (is_admin()) {
        return $gateways;
    }

    if (!WC()->cart) {
        return $gateways;
    }

    foreach (WC()->cart->get_cart() as $cart_item) {
        if (gc_get_conference_config_by_product_id($cart_item['product_id'])) {
            unset($gateways['bacs']); // העברה בנקאית
            break;
        }
    }

    return $gateways;
}



add_action('woocommerce_thankyou', 'gc_show_add_to_calendar_on_thankyou', 20);

function gc_show_add_to_calendar_on_thankyou($order_id)
{
    if (!$order_id) {
        return;
    }

    $order = wc_get_order($order_id);
    $config = $order ? gc_get_conference_config_by_order($order) : null;

    if (!$order || !$config) {
        return;
    }

    $url = gc_get_conference_google_calendar_url($config);
    if (!$url) {
        return;
    }

    echo '<p style="margin-top:20px;">';
    echo '<a 
        href="' . esc_url($url) . '" 
        target="_blank"
        style="
            display:inline-block;
            background:#1e73be;
            color:#ffffff;
            padding:12px 20px;
            text-decoration:none;
            border-radius:6px;
            font-size:18px;
            font-weight:bold;
        "
    >
    📅 הוספה ליומן
    </a>';
    echo '</p>';
}


add_action('woocommerce_email_after_order_table', 'gc_add_calendar_link_to_customer_email', 20, 4);

function gc_add_calendar_link_to_customer_email($order, $sent_to_admin, $plain_text, $email)
{
    if ($sent_to_admin || !gc_order_has_conference_ticket($order)) {
        return;
    }

    $config = gc_get_conference_config_by_order($order);
    $url = gc_get_conference_google_calendar_url($config);
    if (!$url) {
        return;
    }

    echo '<p style="margin-top:20px;">';
    echo '<a 
        href="' . esc_url($url) . '" 
        target="_blank"
        style="
            display:inline-block;
            background:#1e73be;
            color:#ffffff;
            padding:12px 20px;
            text-decoration:none;
            border-radius:6px;
            font-size:18px;
            font-weight:bold;
        "
    >
    📅 הוספה ליומן
    </a>';
    echo '</p>';
    echo '<p>תודה על הרשמתך. נתראה בכנס.</p>';
}
