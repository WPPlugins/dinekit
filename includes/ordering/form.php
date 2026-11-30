<?php
/**
 * Public ordering page — a container + embedded config; assets/js/dinekit-order.js
 * builds the menu, configurator, cart and checkout, and posts to /checkout.
 *
 * @package DineKit
 */

namespace DineKit\Ordering\Form;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the ordering page.
 *
 * @param int    $menu_id Optional menu to limit to.
 * @param string $heading Heading.
 * @return string
 */
function render( $menu_id = 0, $heading = '', $layout = '' ) {
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	require_once DINEKIT_DIR . 'includes/settings.php';
	require_once DINEKIT_DIR . 'includes/tax.php';

	$settings = \DineKit\Ordering\get_settings();
	$s        = \DineKit\Settings\get();
	// The page's own layout="…" wins; otherwise the one chosen in Orders → Settings.
	if ( ! in_array( $layout, array( 'list', 'grid' ), true ) ) {
		$layout = 'grid' === ( $settings['order_layout'] ?? 'list' ) ? 'grid' : 'list';
	}

	wp_enqueue_style( 'dinekit-order' );
	wp_enqueue_script( 'dinekit-order' );

	$brand      = \DineKit\Settings\order_style_vars();
	$brand_attr = $brand ? ' style="' . esc_attr( $brand ) . '"' : '';

	// On-site card payment when Stripe is connected. Loads Stripe.js (their domain,
	// required for PCI SAQ-A) only on this ordering page, only when payable.
	require_once DINEKIT_DIR . 'includes/integrations.php';
	$pay_live = \DineKit\Integrations\stripe_ready();
	if ( $pay_live ) {
		wp_enqueue_script( 'dinekit-stripe' );
	}

	// Table QR ordering: ?dinekit_table=<token> puts the page in dine-in table mode.
	require_once DINEKIT_DIR . 'includes/table-order.php';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read; the token is the credential.
	$table_token = isset( $_GET['dinekit_table'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['dinekit_table'] ) ) ) : '';
	$table_id    = $table_token ? \DineKit\TableOrder\table_by_token( $table_token ) : 0;

	// A page used only for table QR codes takes no collection orders: without a
	// valid table code the guest is asked to scan. Staff still see the menu, as
	// a preview that cannot send an order.
	$page_id    = (int) get_queried_object_id();
	$page_id    = $page_id ? $page_id : (int) get_the_ID();
	$table_only = ! $table_id && $page_id && \DineKit\Ordering\table_only_page_id() === $page_id;
	$preview    = false;
	if ( $table_only ) {
		require_once DINEKIT_DIR . 'includes/access.php';
		if ( ! \DineKit\Access\can_access() ) {
			return '<div class="dinekit-order dinekit-order--off dinekit-order--scan"' . $brand_attr . '><p>' .
				esc_html__( 'Please scan the QR code on your table to order.', 'dinekit' ) . '</p></div>';
		}
		$preview = true;
	}
	if ( $table_id && empty( $settings['table_enabled'] ) ) {
		return '<div class="dinekit-order dinekit-order--off"' . $brand_attr . '><p>' .
			esc_html__( 'Table ordering is closed at the moment. Please ask a member of staff.', 'dinekit' ) . '</p></div>';
	}
	if ( ! $table_id && ! $preview && empty( $settings['enabled'] ) ) {
		return '<div class="dinekit-order dinekit-order--off"' . $brand_attr . '><p>' .
			esc_html__( 'Online ordering is currently closed.', 'dinekit' ) . '</p></div>';
	}

	// Languages: the page is built in ?dinekit_lang=xx when that is one the
	// guest can choose; the script can then switch without a reload.
	require_once DINEKIT_DIR . 'includes/languages.php';
	$lang      = \DineKit\Languages\current();
	$lang_list = array();
	foreach ( \DineKit\Languages\guest_languages() as $code => $name ) {
		$lang_list[] = array(
			'code' => $code,
			'name' => $name,
			'dir'  => \DineKit\Languages\is_rtl( $code ) ? 'rtl' : 'ltr',
		);
	}

	$config = wp_json_encode(
		array(
			'restUrl'        => esc_url_raw( rest_url( 'dinekit/v1/' ) ),
			'nonce'          => wp_create_nonce( 'wp_rest' ),
			'tableMode'      => (bool) $table_id,
			'tableToken'     => $table_id ? $table_token : '',
			'tableName'      => $table_id ? (string) get_the_title( $table_id ) : '',
			'tablePay'       => ! empty( $settings['table_qr_pay'] ),
			'currency'       => (string) $s['currency'],
			'currencyPos'    => 'after' === $s['currencyPosition'] ? 'after' : 'before',
			'prepMins'       => (int) $settings['prep_mins'],
			'preorderDays'   => $table_id ? 0 : (int) $settings['preorder_days'],
			'todayIso'       => wp_date( 'Y-m-d' ),
			// Slot VALUES stay H:i; labels follow the site's Time format (a US
			// site shows "7:30 pm", not "19:30").
			'timeFormat'     => (string) get_option( 'time_format' ),
			'minOrder'       => (float) $settings['min_order'],
			'publishableKey' => $pay_live ? \DineKit\Integrations\active_publishable() : '',
			'payNow'         => $pay_live,
			// Dishes as a list or a picture grid; badges in one colour or one each.
			'layout'         => $layout,
			'badgeStyle'     => 'varied' === (string) ( $s['menu_badge_style'] ?? '' ) ? 'varied' : 'accent',
			// Collection guests may choose to pay when they collect.
			'payLater'       => $pay_live && ! $table_id && ! empty( $settings['pay_later'] ),
			// After a card does not go through, offer paying on collection instead.
			'payLaterSwitch' => $pay_live && ! $table_id && ! empty( $settings['pay_later'] ),
			// Ask for a tip when the guest pays by card now (Orders, Settings).
			'tips'           => $pay_live && ! empty( $settings['online_tips'] ) && ( ! $table_id || ! empty( $settings['table_qr_pay'] ) ),
			// Members may spend their points (proved with an emailed code).
			'spendPoints'    => ! $table_id && ! empty( $settings['loyalty_spend'] ),
			// Offer loyalty points at checkout.
			'loyalty'        => ! $table_id && ! empty( $settings['loyalty_online'] ),
			'delivery'       => $table_id ? false : ! empty( $settings['delivery_enabled'] ),
			'deliveryFee'    => (float) $settings['delivery_fee'],
			'deliveryMin'    => (float) $settings['delivery_min'],
			'deliveryMins'   => (int) $settings['delivery_mins'],
			'deliveryArea'   => (string) $settings['delivery_area'],
			// Zones by postcode: the checkout asks for the postcode and looks up the fee.
			'deliveryZones'  => ! $table_id && ! empty( $settings['delivery_enabled'] ) && ! empty( $settings['delivery_zones'] ),
			'menu'           => \DineKit\Ordering\orderable_menu( $menu_id ),
			// Tax added on top of prices (null when prices include tax).
			'tax'            => \DineKit\Tax\client_config(),
			'i18n'           => strings(),
			// Extra languages the guest can switch to (empty when there are none).
			'menuId'         => (int) $menu_id,
			// Sent back with the order: the server only takes dishes from this menu.
			'menuSig'        => $preview ? '' : \DineKit\Ordering\menu_sig( $menu_id, $table_id ? 'table' : 'collection' ),
			'lang'           => $lang,
			'languages'      => $lang_list,
			'langSource'     => \DineKit\Languages\source_name(),
			'langFirst'      => (string) \DineKit\Languages\config()['first'],
			'langChoose'     => __( 'Language', 'dinekit' ),
		),
		JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
	);

	// A heading the restaurant typed itself is left alone when the guest
	// switches language; DineKit's own default follows the language.
	$own_heading = '' !== $heading && __( 'Order online', 'dinekit' ) !== $heading;
	if ( '' === $heading ) {
		$heading = __( 'Order online', 'dinekit' );
	}
	$dir_attr = '' !== $lang ? ' lang="' . esc_attr( $lang ) . '"' . ( \DineKit\Languages\is_rtl( $lang ) ? ' dir="rtl"' : '' ) : '';

	return '<div class="dinekit-order dinekit-order--' . esc_attr( $layout ) . ( 'varied' === (string) ( $s['menu_badge_style'] ?? '' ) ? ' dinekit-order--badges-varied' : '' ) . '" data-dinekit-order="' . esc_attr( $config ) . '"' . $brand_attr . $dir_attr . '>' .
		'<h2 class="dinekit-order__heading"' . ( $own_heading ? ' data-dk-own="1"' : '' ) . '>' . esc_html( $heading ) . '</h2>' .
		( $preview ? '<p class="dinekit-order__preview">' . esc_html__( 'Staff preview. Guests who open this page without scanning a table QR code are asked to scan one, and orders cannot be sent from here.', 'dinekit' ) . '</p>' : '' ) .
		'<div class="dinekit-order__app"><p class="dinekit-order__loading">' . esc_html__( 'Loading menu…', 'dinekit' ) . '</p></div>' .
		'</div>';
}

/**
 * Every phrase the order page's script shows, in this request's language.
 *
 * @return array<string,string>
 */
function strings() {
	require_once DINEKIT_DIR . 'includes/settings.php';
	require_once DINEKIT_DIR . 'includes/localisation.php';
	$s             = \DineKit\Settings\get();
	$postcode_word = \DineKit\L10n\postcode_label( (string) $s['country'] );
	return array(
		'tax'           => __( 'Tax', 'dinekit' ),
		'plusTax'       => __( '+ tax', 'dinekit' ),
		'add'           => __( 'Add', 'dinekit' ),
		'unavailable'   => __( 'Currently unavailable', 'dinekit' ),
		/* translators: %s: the table name. */
		'orderingAt'    => __( 'Ordering at %s', 'dinekit' ),
		/* translators: %s: the order total, e.g. £12.50. */
		'kitchenAmt'    => __( 'Send to kitchen · %s', 'dinekit' ),
		'sentToKitchen' => __( 'Sent to the kitchen!', 'dinekit' ),
		'tableThanks'   => __( 'Your order is on its way. Order more whenever you like — pay at the table when you’re done.', 'dinekit' ),
		'orderMore'     => __( 'Order more', 'dinekit' ),
		/* translators: %s: the price of the dish as configured, e.g. £8.50. */
		'addToOrderAmt' => __( 'Add to order · %s', 'dinekit' ),
		'yourOrder'     => __( 'Your order', 'dinekit' ),
		'empty'         => __( 'Your basket is empty.', 'dinekit' ),
		'checkout'      => __( 'Checkout', 'dinekit' ),
		'viewOrder'     => __( 'View order', 'dinekit' ),
		/* translators: %1$d: number of items in the basket (one). %2$s: basket total, e.g. £8.50. */
		'cartOne'       => __( '%1$d item · Total %2$s', 'dinekit' ),
		/* translators: %1$d: number of items in the basket. %2$s: basket total, e.g. £24.00. */
		'cartMany'      => __( '%1$d items · Total %2$s', 'dinekit' ),
		'close'         => __( 'Close', 'dinekit' ),
		'increase'      => __( 'Increase quantity', 'dinekit' ),
		'decrease'      => __( 'Decrease quantity', 'dinekit' ),
		'size'          => __( 'Size', 'dinekit' ),
		'fulfilment'    => __( 'Collection or delivery', 'dinekit' ),
		/* translators: %s: the order total, e.g. £12.50. */
		'placeOrderAmt' => __( 'Place order · %s', 'dinekit' ),
		'total'         => __( 'Total', 'dinekit' ),
		/* translators: %s: the minimum order amount, e.g. £15.00. */
		'minOrderAmt'   => __( 'Minimum order %s', 'dinekit' ),
		'collection'    => __( 'Collection', 'dinekit' ),
		'delivery'      => __( 'Delivery', 'dinekit' ),
		'deliveryTime'  => __( 'Delivery time', 'dinekit' ),
		'address'       => sprintf(
			/* translators: %s: the local word for a postal code (e.g. ZIP code, Postcode). */
			__( 'Delivery address (incl. %s)', 'dinekit' ),
			$postcode_word
		),
		'deliveryFee'   => __( 'Delivery', 'dinekit' ),
		'subtotal'      => __( 'Subtotal', 'dinekit' ),
		'needAddress'   => __( 'Please enter your delivery address.', 'dinekit' ),
		'deliverMsg'    => __( 'We’ll deliver it to you.', 'dinekit' ),
		/* translators: {mins} is replaced in the browser with the delivery estimate in minutes. */
		'deliveryEta'   => __( 'Delivered in about {mins} min', 'dinekit' ),
		'asap'          => __( 'As soon as possible', 'dinekit' ),
		/* translators: %s: a collection or delivery time, e.g. 6:30 pm. */
		'slotFullAt'    => __( '%s — fully booked', 'dinekit' ),
		'day'           => __( 'Day', 'dinekit' ),
		'today'         => __( 'Today', 'dinekit' ),
		'tomorrow'      => __( 'Tomorrow', 'dinekit' ),
		'closedDay'     => __( 'We’re closed that day', 'dinekit' ),
		'closedNow'     => __( 'Closed now', 'dinekit' ),
		/* translators: %s: list of allergens, e.g. "Gluten (wheat), Milk". */
		'contains'      => __( 'Contains: %s', 'dinekit' ),
		/* translators: %s: list of allergens a dish may contain traces of. */
		'mayContain'    => __( 'May contain: %s', 'dinekit' ),
		'name'          => __( 'Name', 'dinekit' ),
		'email'         => __( 'Email', 'dinekit' ),
		'phone'         => __( 'Phone', 'dinekit' ),
		'notes'         => __( 'Notes (allergies, requests…)', 'dinekit' ),
		'back'          => __( 'Back to menu', 'dinekit' ),
		'needContact'   => __( 'Please enter your name and an email or phone.', 'dinekit' ),
		'placed'        => __( 'Order placed!', 'dinekit' ),
		'received'      => __( 'Order received!', 'dinekit' ),
		'receivedMsg'   => __( 'The restaurant is checking your order now — we’ll email you as soon as it’s accepted.', 'dinekit' ),
		/* translators: %s: the order number. */
		'orderNumberIs' => __( 'Your order number is #%s', 'dinekit' ),
		'collectMsg'    => __( 'We’ll have it ready for collection.', 'dinekit' ),
		'genericError'  => __( 'Sorry, something went wrong. Please try again.', 'dinekit' ),
		'networkError'  => __( 'Network error — please try again.', 'dinekit' ),
		'remove'        => __( 'Remove', 'dinekit' ),
		'choose'        => __( 'Choose', 'dinekit' ),
		/* translators: %s: the name of a choice group, e.g. Sauce. */
		'optionalGroup' => __( '%s (optional)', 'dinekit' ),
		/* translators: %s: an ingredient the guest can leave out, e.g. Onion. */
		'without'       => __( 'No %s', 'dinekit' ),
		/* translators: %s: an ingredient left out, shown in a comma-separated list under the dish. */
		'withoutLower'  => __( 'no %s', 'dinekit' ),
		/* translators: %s: the lowest price of a dish with several sizes, e.g. £8.50. */
		'fromPrice'     => __( 'from %s', 'dinekit' ),
		/* translators: %s: the dish name. */
		'addDish'       => __( 'Add %s', 'dinekit' ),
		'price'         => __( 'Price', 'dinekit' ),
		'payTitle'      => __( 'Pay for your order', 'dinekit' ),
		'payNow'        => __( 'Pay now', 'dinekit' ),
		'payChoice'     => __( 'How would you like to pay?', 'dinekit' ),
		'payCard'       => __( 'Pay now by card', 'dinekit' ),
		'payCollect'    => __( 'Pay when I collect', 'dinekit' ),
		'loyaltyJoin'   => __( 'Collect loyalty points with this order', 'dinekit' ),
		'loyaltyHelp'   => __( 'We keep your points against the email or phone number you give here.', 'dinekit' ),
		/* translators: %s: number of loyalty points. */
		'pointsNote'    => __( 'Loyalty points you will collect once this order is paid: %s', 'dinekit' ),
		'followOrder'   => __( 'Follow your order', 'dinekit' ),
		'postcode'      => __( 'Postcode', 'dinekit' ),
		'postcodeHelp'  => __( 'So we can check that we deliver to you, and what it costs.', 'dinekit' ),
		'needPostcode'  => __( 'Please enter your postcode, so we can check that we deliver to you.', 'dinekit' ),
		/* translators: %s: the minimum order amount for this delivery area, e.g. £20.00. */
		'zoneMin'       => __( 'Minimum order for delivery to you: %s', 'dinekit' ),
		/* translators: %s: the amount to pay, e.g. £12.50. */
		'payNowAmount'  => __( 'Pay now · %s', 'dinekit' ),
		'paying'        => __( 'Processing…', 'dinekit' ),
		'payError'      => __( 'Payment could not be completed. Please try again.', 'dinekit' ),
		'laterSwitch'   => __( 'Pay when I collect instead', 'dinekit' ),
		'tipTitle'      => __( 'Add a tip?', 'dinekit' ),
		'tipNone'       => __( 'No tip', 'dinekit' ),
		'tipOther'      => __( 'Other', 'dinekit' ),
		'tipAmount'     => __( 'Tip amount', 'dinekit' ),
		'tipLine'       => __( 'Tip', 'dinekit' ),
		'ptsOpen'       => __( 'Use my loyalty points', 'dinekit' ),
		'ptsHelp'       => __( 'We will email a code to the address on your membership. Enter your email above first.', 'dinekit' ),
		'ptsSend'       => __( 'Email me a code', 'dinekit' ),
		'ptsCode'       => __( 'Code from the email', 'dinekit' ),
		'ptsCheck'      => __( 'Use points', 'dinekit' ),
		'ptsNeedEmail'  => __( 'Please enter your email first.', 'dinekit' ),
		/* translators: 1: number of points, 2: their value. */
		'ptsHave'       => __( 'You have %1$s points, worth %2$s.', 'dinekit' ),
		'ptsUse'        => __( 'Points to use', 'dinekit' ),
		'ptsNone'       => __( 'You have no points to use yet.', 'dinekit' ),
		'ptsLine'       => __( 'Loyalty points', 'dinekit' ),
		'laterDone'     => __( 'You will pay when you collect. We have emailed you a link in case you would rather pay online before then.', 'dinekit' ),
		'paid'          => __( 'Payment received — thank you!', 'dinekit' ),
		'held'          => __( 'Card authorised — we’ll confirm your order shortly, then take payment.', 'dinekit' ),
		'payLoadError'  => __( 'The card form could not load, so we can’t take payment online right now. Your order has not been charged — please contact the restaurant.', 'dinekit' ),
		'charges'       => __( 'Charges', 'dinekit' ),
		/* translators: Lower-case morning marker in a time such as 9:30 am. */
		'am'            => _x( 'am', 'time of day, lower case', 'dinekit' ),
		/* translators: Lower-case afternoon/evening marker in a time such as 6:30 pm. */
		'pm'            => _x( 'pm', 'time of day, lower case', 'dinekit' ),
		/* translators: Upper-case morning marker in a time such as 9:30 AM. */
		'amUpper'       => _x( 'AM', 'time of day, upper case', 'dinekit' ),
		/* translators: Upper-case afternoon/evening marker in a time such as 6:30 PM. */
		'pmUpper'       => _x( 'PM', 'time of day, upper case', 'dinekit' ),
	);
}
