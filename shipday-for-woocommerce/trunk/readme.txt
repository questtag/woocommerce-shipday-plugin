=== Shipday Local Delivery for WooCommerce ===
Contributors: shipdayinc, shhrrtnvr, shammo, hadi
Tags: local delivery, delivery tracking, woocommerce delivery, driver app, datetime picker
Requires at least: 5.8
Tested up to: 7.0
WC requires at least: 7.0.0
WC tested up to: 9.8.2
Requires PHP: 7.4
Stable tag: 2.4.4
License: GPLv2 or later

Shipday adds local delivery and pickup workflows, dispatch sync, and checkout date/time selection to WooCommerce.

== Description ==
Support fast, efficient, and affordable local deliveries for your WooCommerce store with Shipday. Our intuitive mobile apps and web dashboard make it easy for you to automatically dispatch on-demand or scheduled orders, identify the best delivery route, and track drivers in real time.

You can use your own delivery drivers or leverage a third-party delivery service like **DoorDash** and **Uber** (only available in the US)—all from one unified platform. It’s free to start and works anywhere in the world with internet connectivity.

Shipday integrates directly with WooCommerce. When a customer places a delivery order on your WooCommerce store, the order is automatically sent to Shipday for dispatch, route planning, and live delivery tracking. We support both single-vendor stores and multi-vendor marketplaces built with **Dokan** and **WCFM**.

### Delivery date & time slots on the checkout page

Give your customers full control over **when** they receive their order.

With Shipday’s datetime configuration, now you can show a **delivery date and time slot selector directly on the WooCommerce checkout page**. Customers simply pick an available delivery day and time window before placing their order, and their selection is sent to Shipday together with the order details.

As a merchant, you can:

- Configure which **days of the week** are available for delivery (e.g. weekdays only, or specific days).
- Define flexible **time slots** (e.g. 10:00 AM – 11:00 AM, 12:00 PM – 03:00 PM, etc.).
- Manage everything through a **simple calendar-style UI**, without touching code.

👉 **This delivery date & time slot functionality is included for free with Shipday – there is no additional charge to use it.**

If you already use a dedicated date/time plugin, Shipday is also compatible with popular WooCommerce date and time picker solutions, so you can keep your existing checkout UX and still benefit from real-time dispatch and tracking via Shipday.

### Ideal for fast local delivery

Shipday is ideal for managing fast on-demand or scheduled deliveries for your online business, including:

- Restaurant delivery
- Prepared meal delivery
- Quick convenience delivery
- Grocery delivery
- 15-minute / rapid grocery delivery
- Pharmacy delivery
- Other food deliveries
- Flower delivery
- Local courier delivery
- And many other local delivery use cases we see every day

### Key benefits

- **All-in-one dispatch app**
  View incoming orders with pickup and delivery information, automatically or manually dispatch drivers, and see real-time driver locations on a live map.

- **Easy driver management with the driver app**
  With the Shipday driver app, drivers receive order notifications instantly, navigate to pickup and drop-off, communicate with customers via text or phone, and capture proof of delivery with photos or signatures.

- **Real-time delivery tracking for customers**
  Shipday sends customers a live delivery tracking link via SMS, so they can follow their driver on a map and see up-to-the-minute ETAs—reducing “Where is my order?” calls and improving customer satisfaction.

- **Flexible delivery setup**
  Use only your own drivers, only third-party fleets (like DoorDash or Uber in supported regions), or a mix of both—Shipday helps you orchestrate everything from one place.

### Works with your favorite WooCommerce plugins

Currently we are compatible with the following plugins (among others):

👉 [WooCommerce](https://wordpress.org/plugins/woocommerce/)
👉 [Food Store – Online Food Delivery & Pickup](https://wordpress.org/plugins/food-store/)
👉 [Dokan](https://wordpress.org/plugins/dokan-lite/)
👉 [WCFM Marketplace](https://wordpress.org/plugins/wc-multivendor-marketplace/)
👉 [Delivery & Pickup Date Time for WooCommerce](https://wordpress.org/plugins/woo-delivery/)
👉 [Order Delivery Date for WooCommerce](https://wordpress.org/plugins/order-delivery-date-for-woocommerce/)
👉 [WooCommerce Delivery Area Pro](https://www.woodeliveryarea.com/) – for delivery date & time only.

### What is Shipday?

[Shipday](https://www.shipday.com/) is an all-in-one local delivery platform used by thousands of businesses in 50+ countries. It helps you automate local deliveries in minutes with:

- Real-time driver tracking and route optimization
- Automated dispatch and delivery scheduling
- Branded live tracking links for customers
- Powerful yet easy-to-use web and mobile apps

Whether you’re running your own in-house delivery operation or a third-party courier service for other businesses, this plugin connects WooCommerce with Shipday so you can manage everything from one place.

If you need assistance or have any questions, contact us at <support@shipday.com>. You can also read our [terms of use](https://www.shipday.com/terms).


== Screenshots ==



== Installation ==
You can install shipday plugin directly from wordpress plugin repository or manually upload to your site. Follow one of the following process.
#### Wordpress Plugin directory
1. In your wordpress admin dashboard, go to plugins and select add new plugins.
2. Search for shipday in the search bar and install it.
3. Activate the plugin.
4. Go to Woocommerce settings tabs and select Shipday plugin tab.
5. Enter your API key which is found in your dispatch accounts setting page.
6. Confirm settings and you are done.


#### Manual upload
1. Upload `woocommerce-shipday` to the `/wp-content/plugins/` directory
2. Activate the plugin through the 'Plugins' menu in WordPress
3. Configure the options on the WooCommerce settings shipday tab.See in the screenshot https://prnt.sc/uxkksw
3. Done


== Changelog ==

= 2.4.4 =
* Fix delivery fee missing on delivery orders when the store has pickup locations.
* Fix checkout error on WCFM stores where vendors manage their own orders.
* Prevent order sync errors from interrupting checkout.

= 2.4.3 =
* Fix delivery fee being charged on pickup orders.
* Fix pickup orders from Dokan vendors syncing to Shipday as deliveries.
* Send admin-managed Dokan orders to Shipday as a single order.

= 2.4.2 =
* Add configurable order preparation time to checkout time slot availability.
* Add off-day date ranges that disable delivery and pickup dates at checkout.

= 2.4.0 =
* Delivery fee feature

= 2.2.0 =
* Spanish language support
* Datetime support in the order checkout
* New admin configuration page
