<?php
/**
 * Local integration regression test. Requires active WooCommerce and Dokan.
 * Run: wp --skip-plugins=shipday-for-woocommerce eval-file tests/dokan-order-routing.php
 * All HTTP and email are intercepted; database fixtures are rolled back.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WooCommerce' ) || ! function_exists( 'dokan' ) ) {
    throw new RuntimeException( 'Run with WP-CLI against a local WooCommerce + Dokan installation.' );
}

global $wpdb, $shipday_plugin_version, $shipday_integration_url, $single_vendor_webhook_url,
    $multi_vendor_webhook_url, $cancel_webhook_url, $shipday_debug_flag, $debug_url;
$mode = 'admin_manage';
$requests = array();
$force_fallback = false;
$assertions = 0;
$fixture_ids = array();
$user_ids = array();
$original_manager = get_option( 'wc_settings_tab_shipday_order_manage' );
$original_order_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_items" );

// Install the network barrier before loading Shipday or creating any fixtures.
add_filter( 'pre_http_request', function ( $response, $args, $url ) use ( &$requests, &$force_fallback ) {
    if ( false !== strpos( $url, 'shipday.com' ) && 'POST' === ( $args['method'] ?? '' ) ) {
        if ( $force_fallback && false !== strpos( $url, 'integration.shipday.com' ) ) {
            throw new RuntimeException( 'Simulated webhook exception to exercise the direct API fallback.' );
        }
        $requests[] = array( 'url' => $url, 'args' => $args, 'payload' => json_decode( $args['body'], true ) );
    }
    return array( 'headers' => array(), 'body' => '{}', 'response' => array( 'code' => 200, 'message' => 'OK' ) );
}, PHP_INT_MAX, 3 );
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_option_wc_settings_tab_shipday_order_manage', function () use ( &$mode ) { return $mode; } );
add_filter( 'pre_option_wc_settings_tab_shipday_api_key', function () { return 'test-admin-key'; } );
add_filter( 'pre_option_wc_settings_tab_shipday_enable_pickup', function () { return 'yes'; } );
add_filter( 'pre_option_woocommerce_default_country', function () { return 'US:CA'; } );
add_filter( 'pre_option_woocommerce_store_address', function () { return '100 Test Warehouse Street'; } );
add_filter( 'pre_option_woocommerce_store_city', function () { return 'Test City'; } );
add_filter( 'pre_option_woocommerce_store_postcode', function () { return '90001'; } );

require_once dirname( __DIR__ ) . '/shipday-for-woocommerce/trunk/shipday-for-woocommerce.php';
Shipday_Order_Management::init();

$check = function ( $condition, $description ) use ( &$assertions ) {
    if ( ! $condition ) {
        throw new RuntimeException( 'FAIL: ' . $description );
    }
    ++$assertions;
    echo 'PASS: ' . $description . PHP_EOL;
};
$forget_sent = function ( $orders ) {
    foreach ( $orders as $order ) {
        delete_transient( Shipday_Order_Management::map_to_transient( $order->get_id() ) );
    }
};
$make_order = function ( $products, $pickup = false ) use ( &$fixture_ids ) {
    $order = new WC_Order();
    $order->set_status( 'pending' );
    $order->set_billing_first_name( 'Shipday' );
    $order->set_billing_last_name( 'Test' );
    $order->set_billing_country( 'US' );
    $order->set_billing_state( 'CA' );
    $order->set_billing_city( 'Test City' );
    $order->set_billing_address_1( '200 Test Customer Street' );
    $order->set_billing_postcode( '90001' );
    $order->set_billing_email( 'shipday-test@example.invalid' );
    $order->set_billing_phone( '+15555550100' );
    $order->set_payment_method( 'cod' );
    foreach ( $products as $index => $product ) {
        $order->add_product( $product, $index + 1 );
    }
    // Dokan matches shipping methods to child orders by their seller_id metadata.
    $vendors = array_unique( array_map( function ( $product ) {
        return (int) get_post_field( 'post_author', $product->get_id() );
    }, $products ) );
    foreach ( $vendors as $vendor_id ) {
        $shipping = new WC_Order_Item_Shipping();
        $shipping->set_method_id( $pickup ? 'local_pickup' : 'flat_rate' );
        $shipping->set_method_title( $pickup ? 'Local pickup' : 'Delivery' );
        $shipping->add_meta_data( 'seller_id', $vendor_id );
        $order->add_item( $shipping );
    }
    $order->calculate_totals();
    $order->save();
    $fixture_ids[] = $order->get_id();
    return $order;
};

// Refuse to leave fixtures behind on a database with nontransactional tables.
foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ) as $table ) {
    if ( null !== $table->Engine && 'InnoDB' !== $table->Engine ) {
        throw new RuntimeException( 'Rollback tests require InnoDB: ' . $table->Name );
    }
}
$wpdb->query( 'START TRANSACTION' );
try {
    $products = array();
    foreach ( array( 'A', 'B' ) as $label ) {
        $vendor_id = wp_insert_user( array(
            'user_login' => 'shipday-routing-' . strtolower( $label ) . '-' . wp_generate_password( 10, false ),
            'user_pass' => wp_generate_password( 30 ),
            'user_email' => 'shipday-routing-' . strtolower( $label ) . '@example.invalid',
            'role' => 'seller',
        ) );
        $check( ! is_wp_error( $vendor_id ), 'Create isolated vendor ' . $label );
        $user_ids[] = $vendor_id;
        update_user_meta( $vendor_id, 'shipday_api_key', 'test-vendor-' . $label );
        update_user_meta( $vendor_id, 'dokan_profile_settings', array(
            'store_name' => 'Test Vendor ' . $label,
            'phone' => '+15555550101',
            'address' => array( 'street_1' => 'Vendor ' . $label . ' Street', 'street_2' => '', 'city' => 'Test City', 'zip' => '90001', 'state' => 'CA', 'country' => 'US' ),
        ) );
        // Vendor A has two distinct products; Vendor B has one.
        for ( $i = 0; $i < ( 'A' === $label ? 2 : 1 ); ++$i ) {
            $product = new WC_Product_Simple();
            $product->set_name( 'Test Product ' . $label . $i );
            $product->set_status( 'draft' );
            $product->set_regular_price( 10 );
            $product->save();
            $fixture_ids[] = $product->get_id();
            wp_update_post( array( 'ID' => $product->get_id(), 'post_author' => $vendor_id ) );
            $products[] = $product;
        }
    }

    $parent = $make_order( $products );
    dokan()->order->maybe_split_orders( $parent->get_id() );
    $children = wc_get_orders( array( 'parent' => $parent->get_id(), 'limit' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) );
    $check( 2 === count( $children ), 'Dokan creates one suborder per vendor, not per item' );
    $orders = array_merge( array( wc_get_order( $parent->get_id() ) ), $children );
    foreach ( $children as $child ) { $fixture_ids[] = $child->get_id(); }

    // Exercise the actual processing hooks, including Dokan status propagation.
    $parent->update_status( 'processing' );
    $check( 1 === count( $requests ), 'Admin processing emits exactly one request' );
    $combined = $requests[0]['payload'];
    $check( $parent->get_id() === $combined['order']['id'], 'Admin sends the parent order ID' );
    $check( 3 === count( $combined['order']['line_items'] ), 'Admin payload contains all three vendor items' );
    $check( 6 === array_sum( array_column( $combined['order']['line_items'], 'quantity' ) ), 'Admin preserves all item quantities' );
    $check( (float) $parent->get_total() === (float) $combined['order']['total'], 'Admin preserves parent total' );
    $check( 'test-admin-key' === $combined['api_key'], 'Admin uses the admin key' );
    $check( '100 Test Warehouse Street' === $combined['restaurant']['address']['street_1'], 'Admin uses the main store pickup address' );
    $check( 'single-vendor' === $combined['signature']['type'] && empty( $combined['has_suborders'] ), 'Combined payload does not request vendor splitting' );
    foreach ( $children as $child ) {
        $check( ! Shipday_Order_Management::is_duplicate( $child->get_id() ), 'Skipped admin suborders are not marked as sent' );
    }
    Shipday_Order_Management::process_and_send( $parent->get_id() );
    $check( 1 === count( $requests ), 'Repeated processing does not resend the admin parent' );

    $mode = 'vendor_manage';
    $requests = array();
    $forget_sent( $orders );
    foreach ( $orders as $order ) { Shipday_Order_Management::process_and_send( $order->get_id() ); }
    $check( 2 === count( $requests ), 'Vendor mode emits exactly two requests and skips the parent' );
    $item_counts = array();
    $keys = array();
    foreach ( $requests as $request ) {
        $payload = $request['payload'];
        $item_counts[] = count( $payload['order']['line_items'] );
        $keys[] = $payload['api_key'];
        $check( $parent->get_id() === $payload['order']['parent_id'], 'Vendor payload references the parent order' );
        $check( 0 === strpos( $payload['restaurant']['address']['street_1'], 'Vendor ' ), 'Vendor uses their own pickup address' );
    }
    sort( $item_counts ); sort( $keys );
    $check( array( 1, 2 ) === $item_counts, 'Same-vendor products remain together' );
    $check( array( 'test-vendor-A', 'test-vendor-B' ) === $keys, 'Each vendor uses their own key' );
    $check( ! Shipday_Order_Management::is_duplicate( $parent->get_id() ), 'Skipped vendor parent is not marked as sent' );
    foreach ( $children as $child ) { Shipday_Order_Management::process_and_send( $child->get_id() ); }
    $check( 2 === count( $requests ), 'Repeated processing does not resend vendor orders' );

    // Check the low-level entry point and HPOS child queries without the meta flag.
    $parent->delete_meta_data( 'has_sub_order' ); $parent->save();
    $check( shipday_dokan_has_suborders( wc_get_order( $parent->get_id() ) ), 'Child lookup works without legacy posts or Dokan metadata' );
    $requests = array();
    Shipday_Order_Management::send_payload( $parent->get_id() );
    $check( empty( $requests ), 'Direct vendor send also skips parent orders' );
    $mode = 'admin_manage';
    Shipday_Order_Management::send_payload( $children[0]->get_id() );
    $check( empty( $requests ), 'Direct admin send also skips vendor orders' );

    foreach ( array( 'admin_manage' => 1, 'vendor_manage' => 2 ) as $setting => $expected ) {
        $mode = $setting; $requests = array();
        foreach ( $orders as $order ) { Shipday_Order_Management::handle_cancel( $order->get_id() ); }
        $check( $expected === count( $requests ), $setting . ' cancellations follow the selected order level' );
        foreach ( $requests as $request ) {
            $check( 'cancelled' === $request['payload']['event'], 'Cancellation event is preserved' );
            $check( 'admin_manage' === $setting
                ? 'test-admin-key' === $request['payload']['api_key']
                : in_array( $request['payload']['api_key'], array( 'test-vendor-A', 'test-vendor-B' ), true ),
                'Cancellation uses the selected account key' );
        }
    }

    foreach ( array( false, true ) as $pickup ) {
        $single = $make_order( array_slice( $products, 0, 2 ), $pickup );
        dokan()->order->maybe_split_orders( $single->get_id() );
        foreach ( array( 'admin_manage', 'vendor_manage' ) as $setting ) {
            $mode = $setting; $requests = array();
            delete_transient( Shipday_Order_Management::map_to_transient( $single->get_id() ) );
            Shipday_Order_Management::process_and_send( $single->get_id() );
            $check( 1 === count( $requests ) && 2 === count( $requests[0]['payload']['order']['line_items'] ), $setting . ' single-vendor ' . ( $pickup ? 'pickup' : 'delivery' ) . ' keeps items together' );
        }
    }

    // Simulate an integration exception to verify the legacy delivery/pickup path.
    $force_fallback = true;
    foreach ( array( false, true ) as $pickup ) {
        $fallback_parent = $make_order( $products, $pickup );
        dokan()->order->maybe_split_orders( $fallback_parent->get_id() );
        $fallback_children = wc_get_orders( array( 'parent' => $fallback_parent->get_id(), 'limit' => -1 ) );
        $fallback_orders = array_merge( array( $fallback_parent ), $fallback_children );
        foreach ( $fallback_children as $child ) { $fixture_ids[] = $child->get_id(); }
        foreach ( array( 'admin_manage' => 1, 'vendor_manage' => 2 ) as $setting => $expected ) {
            $mode = $setting; $requests = array(); $forget_sent( $fallback_orders );
            foreach ( $fallback_orders as $order ) { Shipday_Order_Management::process_and_send( $order->get_id() ); }
            $check( $expected === count( $requests ), $setting . ' fallback ' . ( $pickup ? 'pickup' : 'delivery' ) . ' sends the correct number of orders' );
            $all_items = array();
            foreach ( $requests as $request ) {
                $all_items = array_merge( $all_items, $request['payload']['orderItem'] );
                $check( ( $pickup ? get_shipday_pickup_api_url() : get_shipday_api_url() ) === $request['url'], 'Fallback uses the correct fulfillment endpoint' );
                $check( 'Basic ' . ( 'admin_manage' === $setting ? 'test-admin-key' : 'test-vendor-' . ( 2 === count( $request['payload']['orderItem'] ) ? 'A' : 'B' ) ) === $request['args']['headers']['Authorization'], 'Fallback uses the correct account key' );
            }
            $check( 3 === count( $all_items ), 'Fallback preserves all items exactly once' );
        }
    }
} finally {
    $wpdb->query( 'ROLLBACK' );
    foreach ( $fixture_ids as $id ) {
        clean_post_cache( $id );
        wp_cache_delete( $id, 'orders' );
        wp_cache_delete( Shipday_Order_Management::map_to_transient( $id ), 'transient' );
    }
    foreach ( $user_ids as $id ) { clean_user_cache( $id ); }
}
remove_all_filters( 'pre_option_wc_settings_tab_shipday_order_manage' );
$check( $original_manager === get_option( 'wc_settings_tab_shipday_order_manage' ), 'Store management setting is unchanged' );
$check( $original_order_count === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_items" ), 'All test order items were rolled back' );
foreach ( $user_ids as $id ) {
    $check( ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d", $id ) ), 'Test vendor was rolled back' );
}
echo 'SUCCESS: ' . $assertions . ' assertions passed; no requests left this process.' . PHP_EOL;
