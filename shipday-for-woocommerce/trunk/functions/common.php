<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Legacy helper API is used across the plugin codebase.

/** Global Variables */
$debug_url = '';
$shipday_debug_flag = false;

/** Functions */
function get_shipday_api_url(): string {
	return 'https://api.shipday.com/orders';
}

function get_shipday_pickup_api_url(): string {
	return 'https://api.shipday.com/pickup-orders';
}

function get_shipday_debug_api_url(): string {
	global $debug_url;
	return $debug_url;
}

function get_shipday_rest_key_install_url() {
	return 'https://api.shipday.com/woocommerce/install';
}

function shipday_handle_null($text) {
	return !isset($text) ? "" : $text;
}

function get_shipday_api_key() {
	$key = get_option('wc_settings_tab_shipday_api_key');
	return shipday_handle_null($key);
}

function get_shipday_sync_status() {
	$key = get_option('wc_settings_tab_shipday_sync');
	return shipday_handle_null($key) == 'yes';
}

function reset_shipday_sync_status() {
	update_option('wc_settings_tab_shipday_sync', 'no');
}

function get_shipday_pickup_enabled() {
	$key = get_option('wc_settings_tab_shipday_enable_pickup');
	return shipday_handle_null($key) == 'yes';
}

/**
 * Returns the order type meta chosen at checkout, or null when there is none.
 * Marketplace suborders do not carry it, so it is then read from their parent order.
 * The keys and their precedence over the shipping method match the Shipday integration service.
 */
function shipday_get_order_type_meta( $order ) {
	while ( $order instanceof WC_Order ) {
		foreach ( array( '_shipday_order_type', 'delivery_type', 'order_type' ) as $key ) {
			$value = $order->get_meta( $key );
			if ( is_string( $value ) && '' !== $value ) {
				return array( 'key' => $key, 'value' => $value );
			}
		}
		$order = $order->get_parent_id() ? wc_get_order( $order->get_parent_id() ) : null;
	}
	return null;
}

function get_shipday_webhook_enabled() {
	$key = get_option('wc_settings_tab_shipday_enable_webhook');
	return shipday_handle_null($key) == 'yes';
}

function get_shipday_order_manager() {
	$key = get_option('wc_settings_tab_shipday_order_manage', 'admin_manage');
	return shipday_handle_null($key);
}

/** WCFM reports products without a vendor (admin products) with an empty store ID. */
function shipday_is_wcfm_admin_store( $store_id ) {
	return empty( $store_id );
}

/** Returns the Shipday API key for a WCFM store, or '' when the vendor has not saved one. */
function shipday_get_wcfm_api_key( $store_id ) {
	if ( 'admin_manage' === get_shipday_order_manager() || shipday_is_wcfm_admin_store( $store_id ) ) {
		return get_shipday_api_key();
	}
	// The meta is an empty string for vendors who never saved their settings.
	$vendor_data = get_user_meta( $store_id, 'wcfmmp_profile_settings', true );
	return $vendor_data['shipday']['api_key'] ?? '';
}

/** Detect Dokan parent orders through WooCommerce so HPOS is supported. */
function shipday_dokan_has_suborders( $order ) {
	if ( wc_string_to_bool( $order->get_meta( 'has_sub_order', true ) ) ) {
		return true;
	}

	return ! empty( wc_get_orders( array(
		'parent' => $order->get_id(),
		'type'   => 'shop_order',
		'limit'  => 1,
		'return' => 'ids',
	) ) );
}

/** Select the order level to send, without changing Dokan's accounting orders. */
function shipday_should_skip_dokan_order( $order ) {
	if ( ! $order ) {
		return true;
	}

	if ( 'admin_manage' === get_shipday_order_manager() ) {
		return $order->get_parent_id() > 0;
	}

	return shipday_dokan_has_suborders( $order );
}

function remove_emoji($string)
{
	// Match Enclosed Alphanumeric Supplement
	$regex_alphanumeric = '/[\x{1F100}-\x{1F1FF}]/u';
	$clear_string = preg_replace($regex_alphanumeric, '', $string);

	// Match Miscellaneous Symbols and Pictographs
	$regex_symbols = '/[\x{1F300}-\x{1F5FF}]/u';
	$clear_string = preg_replace($regex_symbols, '', $clear_string);

	// Match Emoticons
	$regex_emoticons = '/[\x{1F600}-\x{1F64F}]/u';
	$clear_string = preg_replace($regex_emoticons, '', $clear_string);

	// Match Transport And Map Symbols
	$regex_transport = '/[\x{1F680}-\x{1F6FF}]/u';
	$clear_string = preg_replace($regex_transport, '', $clear_string);

	// Match Supplemental Symbols and Pictographs
	$regex_supplemental = '/[\x{1F900}-\x{1F9FF}]/u';
	$clear_string = preg_replace($regex_supplemental, '', $clear_string);

	// Match Miscellaneous Symbols
	$regex_misc = '/[\x{2600}-\x{26FF}]/u';
	$clear_string = preg_replace($regex_misc, '', $clear_string);

	// Match Dingbats
	$regex_dingbats = '/[\x{2700}-\x{27BF}]/u';
	$clear_string = preg_replace($regex_dingbats, '', $clear_string);

	return $clear_string;
}

function shipday_remote_post( $url, array $args = array() ) {
	$request_args = wp_parse_args(
		$args,
		array(
			'method'      => 'POST',
			'timeout'     => 20,
			'redirection' => 5,
			'httpversion' => '1.1',
			'blocking'    => true,
		)
	);

	$response = wp_safe_remote_post( esc_url_raw( $url ), $request_args );

	if ( is_wp_error( $response ) ) {
		return array(
			'http_code' => 0,
			'body'      => $response->get_error_message(),
			'error'     => $response->get_error_code(),
		);
	}

	return array(
		'http_code' => (int) wp_remote_retrieve_response_code( $response ),
		'body'      => wp_remote_retrieve_body( $response ),
		'headers'   => wp_remote_retrieve_headers( $response ),
	);
}

?>
