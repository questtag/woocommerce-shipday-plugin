<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname(__DIR__). '/functions/logger.php';
require_once dirname(__DIR__). '/functions/common.php';
require_once dirname(__DIR__). '/dispatch_post/post_fun.php';
require_once dirname(__DIR__). '/dispatch_post/payload_post.php';

require_once dirname(__DIR__). '/order_data/Woo_Order_Shipday.php';
require_once dirname(__DIR__). '/order_data/Dokan_Order_Shipday.php';
require_once dirname(__DIR__). '/order_data/WCFM_Order_Shipday.php';
require_once dirname(__DIR__). '/order_data/FoodStore_Order_Shipday.php';

require_once dirname(__DIR__). '/payload/Woo_Payload.php';
require_once dirname(__DIR__). '/payload/Dokan_Payload.php';
require_once dirname(__DIR__). '/payload/FoodStore_Payload.php';
require_once dirname(__DIR__). '/payload/WCFM_Payload.php';

require_once dirname(__DIR__). '/date-modifiers/order_delivery_date.php';

class Shipday_Order_Management {
    private static $persistance_time = 60*60*24*30;

    public static function init() {
		add_action('woocommerce_order_status_processing', __CLASS__.'::process_and_send');
        add_action( 'woocommerce_order_status_cancelled', __CLASS__ . '::handle_cancel' );

	}
    public static function map_to_transient($order_id) {
        return 'shipday_order_posted'.$order_id;
    }

    public static function is_duplicate($order_id) {
        return get_transient(self::map_to_transient($order_id));
    }

    public static function register_as_posted($order_id) {
        set_transient(self::map_to_transient($order_id), true, self::$persistance_time);
    }

    public static function unregister_as_posted($order_id) {
        set_transient(self::map_to_transient($order_id), false, self::$persistance_time);
    }

    public static function handle_cancel( $order_id) {
        if ( is_plugin_active( 'dokan-lite/dokan.php' ) && shipday_should_skip_dokan_order( wc_get_order( $order_id ) ) ) {
            return;
        }

        shipday_logger('info', $order_id.': Shipday Order Management Process cancelled order');
        self::unregister_as_posted($order_id);
        $order_payload = is_plugin_active( 'dokan-lite/dokan.php' ) && 'vendor_manage' === get_shipday_order_manager()
            ? new Dokan_Payload( $order_id )
            : new Woo_Payload( $order_id );
        $payload = $order_payload->getPayload();
        $payload['event'] = 'cancelled';
        shipday_logger('info', 'Sending woo cancel payload. '.$payload['message']);
        send_cancel_payload($payload);
    }

	// Runs during checkout, so nothing thrown here may reach the customer. Throwable also
	// covers PHP errors, which are not Exceptions.
	public static function process_and_send($order_id) {
        try {
            self::send_order($order_id);
        } catch (Throwable $error) {
            self::unregister_as_posted($order_id);
            shipday_logger('error', $order_id.': Order was not sent to Shipday : '.$error->getMessage());
        }
	}

	private static function send_order($order_id) {
        if ( is_plugin_active( 'dokan-lite/dokan.php' ) && shipday_should_skip_dokan_order( wc_get_order( $order_id ) ) ) {
            return;
        }

        try {
            //if (get_shipday_webhook_enabled()) {
                if (self::is_duplicate($order_id)) {
                    shipday_logger('info', $order_id.': Duplicate order, skipping shipday order management process');
                    return ;
                }
                self::send_payload($order_id);
                self::register_as_posted($order_id);
                return;
            //}
        } catch (Throwable $exception) {
            shipday_logger('error', 'New webhook failed : '.$exception->getMessage());
        }

        shipday_logger('INFO', "Fall back to old shipday-api for sending order");

        if (self::is_duplicate($order_id)) return ;
        self::register_as_posted($order_id);
        shipday_logger('info', $order_id.': Shipday Order Management Process started');
		if ( is_plugin_active( 'dokan-lite/dokan.php' ) )
            $order_data_object = 'admin_manage' === get_shipday_order_manager()
                ? new Woo_Order_Shipday( $order_id )
                : new Dokan_Order_Shipday( $order_id );
		elseif ( is_plugin_active( 'wc-multivendor-marketplace/wc-multivendor-marketplace.php' ) )
			$order_data_object = new WCFM_Order_Shipday( $order_id ) ;
        elseif (is_plugin_active('food-store/food-store.php')){
            $order_data_object = new FoodStore_Order_Shipday($order_id);
        } else
			$order_data_object = new Woo_Order_Shipday( $order_id );

        if ($order_data_object->prevent_order_sync()) {
            shipday_logger('info', $order_id.': Not a shipday order');
            return;
        }

        $is_pickup = $order_data_object-> is_pickup_order();
        
        if ($is_pickup && !get_shipday_pickup_enabled()) {
            shipday_logger('info', $order_id . ': Order filtered out as pickup order (pickup orders disabled)');
            return;
        }

        $order_type = $is_pickup ? 'pickup' : 'delivery';
        shipday_logger('info', $order_id.': Shipday Order Management Process post sending starts for ' . $order_type . ' order' );
        
        $payloads = array();
        $success = false;
        
        try {
            $payloads = $order_data_object->get_payloads();
        } catch (Throwable $exception) {
            shipday_logger('error', $order_id.': Shipday Order Management Process get_payloads failed');
        }
        
        try {
            if ($is_pickup && get_shipday_pickup_enabled()) {
                shipday_logger('info', $order_id.': Sending pickup order to Shipday pickup API');
                $success = shipday_post_pickup_orders($payloads);
            } else {
                shipday_logger('info', $order_id.': Sending delivery order to Shipday delivery API');
                $success = shipday_post_orders($payloads);
            }
        } catch (Throwable $exception) {
            shipday_logger('info', $order_id.': Shipday Order Management Process post sending failed for ' . $order_type . ' order');
        }
        
        if ($success) {
            shipday_logger('info', $order_id.': Shipday Order Management Process post successfully sent for ' . $order_type . ' order');
        } else {
            shipday_logger('info', $order_id.': Shipday Order Management Process post sending failed for ' . $order_type . ' order');
            self::unregister_as_posted($order_id);
        }

	}

    public static function send_payload($order_id) {
        if ( is_plugin_active( 'dokan-lite/dokan.php' )) {
            if ( shipday_should_skip_dokan_order( wc_get_order( $order_id ) ) ) {
                return;
            }

            // Admin fulfillment uses one normal WooCommerce payload containing
            // the parent's full item list and the main store's pickup address.
            $order_payload = 'admin_manage' === get_shipday_order_manager()
                ? new Woo_Payload( $order_id )
                : new Dokan_Payload( $order_id );
            $payload = $order_payload->getPayload();
            send_single_vendor_payload($payload);
            shipday_logger('info', 'Sent dokan payload. '.$payload['message']);
        }
        elseif ( is_plugin_active( 'wc-multivendor-marketplace/wc-multivendor-marketplace.php' )) {
            $wcfm = new WCFM_Payload($order_id);
            $payload = $wcfm->getPayload();
            send_multi_vendor_payload($payload);
            shipday_logger('info', 'Sent WCFM payload. '.$payload['message']);
        }
        elseif (is_plugin_active('food-store/food-store.php')){
            $foodStore = new FoodStore_Payload($order_id);
            $payload = $foodStore->getPayload();
            shipday_logger('info', 'Sent food-store payload. '.$payload['message']);
            send_single_vendor_payload($payload);
        } else {
            $woo = new Woo_Payload($order_id);
            $payload = $woo->getPayload();
            shipday_logger('info', 'Sent woo payload. '.$payload['message']);
            send_single_vendor_payload($payload);
        }
    }
}
