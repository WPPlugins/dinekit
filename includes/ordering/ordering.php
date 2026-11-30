<?php
/**
 * Ordering module — commission-free takeaway/collection orders.
 *
 * Orders are dinekit_order posts. Line totals are ALWAYS recomputed server-side from
 * the item's stored price + modifier prices — the client's numbers are never
 * trusted. CPT/meta only, no custom tables.
 *
 * @package DineKit
 */

namespace DineKit\Ordering;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SETTINGS = 'dinekit_order_settings';
const COUNTER  = 'dinekit_order_counter';
// "Paused until I switch it back on": a time far enough away to mean that.
const PAUSED_OPEN_ENDED = 4102444800;

/**
 * Boot the module.
 *
 * @return void
 */
function init() {
	add_action( 'init', __NAMESPACE__ . '\\register' );
	add_action( 'init', __NAMESPACE__ . '\\register_frontend' );
	add_shortcode( 'dinekit_order', __NAMESPACE__ . '\\order_shortcode' );
	require_once DINEKIT_DIR . 'includes/ordering/rest.php';
	Rest\init();

	// Nightly self-healing: yesterday's leftovers (a tab nobody settled, a
	// booking nobody completed, a cleaning flag nobody tapped) must never
	// light today's floor. Real services forget things — the software tidies.
	add_action( 'init', __NAMESPACE__ . '\\schedule_sweep' );
	add_action( 'dinekit_daily_sweep', __NAMESPACE__ . '\\sweep_stale_service' );
	// Payment records that could not be written when the money was taken.
	add_action( 'dinekit_ledger_repair', __NAMESPACE__ . '\\repair_ledger' );
	add_action( 'dinekit_daily_sweep', __NAMESPACE__ . '\\repair_ledger' );
	// Online orders nobody paid for are cancelled after the restaurant's time.
	add_action( 'dinekit_expire_unpaid', __NAMESPACE__ . '\\expire_unpaid' );
	add_action( 'dinekit_daily_sweep', __NAMESPACE__ . '\\expire_unpaid_sweep' );
	// Tell integrations when an order is created or its status changes.
	add_action( 'added_post_meta', __NAMESPACE__ . '\\watch_status_added', 10, 4 );
	add_action( 'update_postmeta', __NAMESPACE__ . '\\watch_status_before', 10, 4 );
	add_action( 'updated_post_meta', __NAMESPACE__ . '\\watch_status_after', 10, 4 );
	add_action( 'dinekit_order_status_changed', __NAMESPACE__ . '\\on_status_ready', 10, 2 );
}

/**
 * A postcode as it is compared: capitals, letters and digits only
 * ("gl50 1aa" and "GL501AA" are the same; so are "110 00" and "11000").
 *
 * @param mixed $code Raw postcode or the start of one.
 * @return string
 */
function postcode_key( $code ) {
	return strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $code ) );
}

/**
 * Delivery zones as the restaurant typed them, cleaned. Up to 20; a zone
 * needs a name and at least one postcode start.
 *
 * @param mixed $raw Raw list.
 * @return array<int,array<string,mixed>>
 */
function clean_zones( $raw ) {
	$out = array();
	foreach ( is_array( $raw ) ? $raw : array() as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$name = mb_substr( sanitize_text_field( (string) ( $row['name'] ?? '' ) ), 0, 60 );
		// Separated by commas (or semicolons, or new lines). Not by spaces: a
		// postcode start may have one in it ("GL50 2", "110 00").
		$list  = is_array( $row['codes'] ?? null ) ? $row['codes'] : preg_split( '/[,;\r\n]+/', (string) ( $row['codes'] ?? '' ) );
		$codes = array();
		foreach ( (array) $list as $code ) {
			$key = namespace\postcode_key( $code );
			if ( '' !== $key && strlen( $key ) <= 10 && ! in_array( $key, $codes, true ) ) {
				$codes[] = $key;
			}
		}
		if ( '' === $name || ! $codes ) {
			continue;
		}
		$id    = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $row['id'] ?? '' ) ) );
		$out[] = array(
			'id'    => '' !== $id ? substr( $id, 0, 12 ) : 'z' . substr( md5( $name . count( $out ) ), 0, 8 ),
			'name'  => $name,
			'codes' => array_slice( $codes, 0, 60 ),
			'fee'   => round( max( 0, (float) ( $row['fee'] ?? 0 ) ), 2 ),
			'min'   => round( max( 0, (float) ( $row['min'] ?? 0 ) ), 2 ),
		);
		if ( count( $out ) >= 20 ) {
			break;
		}
	}
	return $out;
}

/**
 * The delivery zone a postcode falls in: the zone whose postcode start
 * matches the most characters. Null when zones are set up and none matches;
 * false when the restaurant uses no zones (one flat fee for everyone).
 *
 * @param string $postcode Postcode as the guest typed it.
 * @return array<string,mixed>|null|false
 */
function zone_for( $postcode ) {
	$zones = (array) ( namespace\get_settings()['delivery_zones'] ?? array() );
	if ( ! $zones ) {
		return false;
	}
	$key  = namespace\postcode_key( $postcode );
	$best = null;
	$len  = 0;
	if ( '' !== $key ) {
		foreach ( $zones as $zone ) {
			foreach ( (array) $zone['codes'] as $code ) {
				if ( strlen( $code ) > $len && 0 === strpos( $key, $code ) ) {
					$best = $zone;
					$len  = strlen( $code );
				}
			}
		}
	}
	return $best;
}

/**
 * Until when online ordering is paused (unix time), or 0 when it is not.
 *
 * @return int
 */
function paused_until() {
	$until = (int) ( namespace\get_settings()['paused_until'] ?? 0 );
	return $until > time() ? $until : 0;
}

/**
 * An order has been marked Ready: tell the guest by email, when the
 * restaurant switched that on. Covers every screen that can mark it ready.
 *
 * @param int    $id         Order id.
 * @param string $new_status The status now.
 * @return void
 */
function on_status_ready( $id, $new_status ) {
	if ( 'ready' !== $new_status || empty( namespace\get_settings()['ready_email'] ) ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/ordering/emails.php';
	Emails\ready( (int) $id );
}

/**
 * Orders created during this request, waiting to be announced (by reference).
 *
 * @return int[]
 */
function &created_orders() {
	static $ids = array();
	return $ids;
}

/**
 * An order got its first status: it is new. It is announced when the request
 * ends, so the action sees the whole order, not a half-saved one.
 *
 * @param int    $meta_id Meta id.
 * @param int    $post_id Post id.
 * @param string $key     Meta key.
 * @param mixed  $value   Value.
 * @return void
 */
function watch_status_added( $meta_id, $post_id, $key, $value ) {
	unset( $meta_id, $value );
	if ( 'dinekit_order_status' !== $key || 'dinekit_order' !== get_post_type( $post_id ) ) {
		return;
	}
	$ids =& created_orders();
	if ( empty( $ids ) ) {
		add_action( 'shutdown', __NAMESPACE__ . '\\announce_created', 0 );
	}
	$ids[] = (int) $post_id;
}

/**
 * Announce the orders created during this request.
 *
 * @return void
 */
function announce_created() {
	$waiting =& created_orders();
	$ids     = array_unique( $waiting );
	$waiting = array();
	foreach ( $ids as $id ) {
		if ( 'dinekit_order' !== get_post_type( $id ) ) {
			continue; // Deleted again before the request ended.
		}
		/**
		 * Fires once for every new order (online, QR, till or staff app), at
		 * the end of the request that created it.
		 *
		 * @param int $id Order id.
		 */
		do_action( 'dinekit_order_created', (int) $id );
	}
}

/**
 * Remember an order's status just before it is changed.
 *
 * @param int    $meta_id Meta id.
 * @param int    $post_id Post id.
 * @param string $key     Meta key.
 * @param mixed  $value   New value.
 * @return void
 */
function watch_status_before( $meta_id, $post_id, $key, $value ) {
	unset( $meta_id, $value );
	if ( 'dinekit_order_status' === $key ) {
		$GLOBALS['dinekit_order_status_was'][ (int) $post_id ] = (string) get_post_meta( $post_id, 'dinekit_order_status', true );
	}
}

/**
 * An order's status has changed.
 *
 * @param int    $meta_id Meta id.
 * @param int    $post_id Post id.
 * @param string $key     Meta key.
 * @param mixed  $value   New value.
 * @return void
 */
function watch_status_after( $meta_id, $post_id, $key, $value ) {
	unset( $meta_id );
	if ( 'dinekit_order_status' !== $key || 'dinekit_order' !== get_post_type( $post_id ) ) {
		return;
	}
	$old = (string) ( $GLOBALS['dinekit_order_status_was'][ (int) $post_id ] ?? '' );
	unset( $GLOBALS['dinekit_order_status_was'][ (int) $post_id ] );
	if ( $old === (string) $value ) {
		return;
	}
	/**
	 * Fires when an order's status changes (new, open, sent, preparing, ready,
	 * served, completed, cancelled).
	 *
	 * @param int    $id         Order id.
	 * @param string $new_status The status now.
	 * @param string $old_status The status before.
	 */
	do_action( 'dinekit_order_status_changed', (int) $post_id, (string) $value, $old );
}

/**
 * Keep the daily sweep scheduled.
 *
 * @return void
 */
function schedule_sweep() {
	if ( ! wp_next_scheduled( 'dinekit_daily_sweep' ) ) {
		wp_schedule_event( time() + 600, 'daily', 'dinekit_daily_sweep' );
	}
}

/**
 * Close out anything left over from previous days: open dine-in tabs become
 * completed (logged as auto-closed), seated bookings from past days complete,
 * and cleaning flags older than 12 hours clear. Today's live service is
 * never touched.
 *
 * @return void
 */
function sweep_stale_service() {
	$today = current_time( 'Y-m-d' );

	// Tabs and counter orders from previous days still "open" on the floor.
	$orders = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded nightly sweep.
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'date_query'     => array(
				array(
					'before' => $today . ' 00:00:00',
				),
			),
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- daily cron, bounded set.
				array(
					'key'     => 'dinekit_order_channel',
					'value'   => array( 'dine_in', 'takeaway' ),
					'compare' => 'IN',
				),
			),
		)
	);
	foreach ( $orders as $oid ) {
		$status   = (string) get_post_meta( $oid, 'dinekit_order_status', true );
		$takeaway = 'takeaway' === (string) get_post_meta( $oid, 'dinekit_order_channel', true );
		if ( $takeaway && 'open' === $status ) {
			// A counter order rung up but never sent or paid: nothing happened. One
			// with money on it stays open so its balance can still be collected, and
			// one from just before midnight may have its customer still at the counter.
			$tenders = json_decode( (string) get_post_meta( $oid, 'dinekit_order_tenders', true ), true );
			$unpaid  = empty( $tenders ) && 'unpaid' === (string) get_post_meta( $oid, 'dinekit_order_payment', true );
			if ( $unpaid && (int) get_post_time( 'U', true, $oid ) < time() - 12 * HOUR_IN_SECONDS ) {
				update_post_meta( $oid, 'dinekit_order_status', 'cancelled' );
				log_event( $oid, __( 'Auto-closed by the nightly sweep — never sent or paid', 'dinekit' ) );
			}
			continue;
		}
		if ( $takeaway && 'sent' !== $status && 'completed' !== $status ) {
			continue; // Phone orders in their own kitchen flow are not the sweep's business.
		}
		if ( ! in_array( $status, array( 'completed', 'cancelled' ), true ) ) {
			update_post_meta( $oid, 'dinekit_order_status', 'completed' );
			log_event( $oid, __( 'Auto-closed by the nightly sweep — left open from a previous day', 'dinekit' ) );
		}
		if ( 'cancelled' !== $status ) {
			namespace\finish_kitchen_lines( $oid ); // Yesterday's tickets leave the board.
		}
	}

	// Seated bookings from previous days.
	$bookings = get_posts(
		array(
			'post_type'      => 'dinekit_booking',
			'post_status'    => 'publish',
			'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded nightly sweep.
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- daily cron, bounded set.
				array(
					'key'   => 'dinekit_status',
					'value' => 'seated',
				),
				array(
					'key'     => 'dinekit_date',
					'value'   => $today,
					'compare' => '<',
				),
			),
		)
	);
	foreach ( $bookings as $bid ) {
		update_post_meta( $bid, 'dinekit_status', 'completed' );
	}

	// Cleaning flags nobody tapped (older than 12h).
	$tables = get_posts(
		array(
			'post_type'      => 'dinekit_table',
			'post_status'    => 'publish',
			'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded nightly sweep.
			'no_found_rows'  => true,
			'fields'         => 'ids',
		)
	);
	foreach ( $tables as $tid ) {
		$since = (string) get_post_meta( $tid, 'dinekit_cleaning', true );
		if ( '' !== $since && strtotime( $since ) < strtotime( current_time( 'mysql' ) ) - 12 * HOUR_IN_SECONDS ) {
			delete_post_meta( $tid, 'dinekit_cleaning' );
		}
	}
}

/**
 * Register the ordering page assets.
 *
 * @return void
 */
function register_frontend() {
	wp_register_style( 'dinekit-order', DINEKIT_URL . 'assets/css/order.css', array(), DINEKIT_VERSION );
	wp_register_script( 'dinekit-order', DINEKIT_URL . 'assets/js/dinekit-order.js', array(), DINEKIT_VERSION, true );

	// Stripe.js (their domain, PCI SAQ-A) — shared with bookings; register once.
	if ( ! wp_script_is( 'dinekit-stripe', 'registered' ) ) {
		wp_register_script( 'dinekit-stripe', 'https://js.stripe.com/v3/', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion,WordPress.WP.EnqueuedResourceParameters.NotInFooter -- Stripe requires their unversioned URL.
	}
}

/**
 * The orderable menu: published items (optionally within a menu) grouped by
 * section, each with prices + modifiers. Items without a price can't be ordered.
 *
 * @param int $menu_id Optional dinekit_menu term id to limit to.
 * @return array<int,array<string,mixed>>
 */
function orderable_menu( $menu_id = 0 ) {
	$args = array(
		'post_type'      => 'dinekit_menu_item',
		'post_status'    => 'publish',
		'posts_per_page' => 500,
		'orderby'        => 'menu_order',
		'order'          => 'ASC',
		'no_found_rows'  => true,
	);
	if ( $menu_id ) {
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		$args['tax_query'] = array(
			array(
				'taxonomy' => 'dinekit_menu',
				'field'    => 'term_id',
				'terms'    => (int) $menu_id,
			),
		);
	}
	require_once DINEKIT_DIR . 'includes/items.php';
	// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	$args['meta_query'] = \DineKit\Items\exclude_archived_meta_query();
	$query              = new \WP_Query( $args );

	require_once DINEKIT_DIR . 'includes/post-types.php';
	require_once DINEKIT_DIR . 'includes/frontend/render.php';
	$allergen_map = \DineKit\Render\allergen_map();
	$sections     = array();
	$unsectioned  = array();
	require_once DINEKIT_DIR . 'includes/tax.php';
	$tax_on_top = \DineKit\Tax\exclusive();
	foreach ( $query->posts as $post ) {
		$prices = get_post_meta( $post->ID, 'dinekit_prices', true );
		$prices = is_array( $prices ) ? array_values( $prices ) : array();
		if ( empty( $prices ) ) {
			continue;
		}
		$mods     = \DineKit\Meta\resolved_modifiers( $post->ID );
		$thumb_id = get_post_thumbnail_id( $post );
		$item     = array(
			'id'        => (int) $post->ID,
			'title'     => $post->post_title,
			'desc'      => wp_strip_all_tags( (string) $post->post_content ),
			'prices'    => $prices,
			'modifiers' => array_values( $mods ),
			'image'     => $thumb_id ? array( 'thumb' => (string) wp_get_attachment_image_url( $thumb_id, 'medium' ) ) : null,
			// 86'd (out of stock) — staff can see + toggle it; the public feed
			// filters these out before rendering the order page.
			'available' => 'out' !== (string) get_post_meta( $post->ID, 'dinekit_stock', true ),
		);
		// The dish's badge ("New", "Chef's pick"), as on the menu, with the
		// same colour slot the menu gives it.
		$badge = trim( (string) get_post_meta( $post->ID, 'dinekit_badge', true ) );
		if ( '' !== $badge ) {
			$item['badge']    = $badge;
			$item['badgeHue'] = abs( crc32( strtolower( $badge ) ) ) % 6;
			// The restaurant's own colour for this badge (Design), if picked.
			require_once DINEKIT_DIR . 'includes/settings.php';
			$badge_css = \DineKit\Settings\badge_style( $badge, 'dko' );
			if ( '' !== $badge_css ) {
				$item['badgeStyle'] = $badge_css;
			}
		}
		// The dish's tax rate, so the order page and the till can show the tax
		// that will be added on top. Only when prices are before tax.
		if ( $tax_on_top ) {
			$item['tax'] = \DineKit\Tax\item_rate_id( $post->ID );
		}
		// Allergens and dietary tags, worded exactly as on the menu, so a diner
		// can check a dish before paying (FSA: available before ordering).
		$item += namespace\item_allergen_info( $post, $allergen_map );

		// Sections are per-menu: group under the first section that belongs to
		// THIS menu (or a shared/legacy one). Other menus' sections don't leak.
		$terms = get_the_terms( $post, 'dinekit_section' );
		$sec   = null;
		if ( is_array( $terms ) && $terms ) {
			foreach ( $terms as $t ) {
				if ( ! $menu_id || \DineKit\PostTypes\section_allowed_in_menu( $t->term_id, $menu_id ) ) {
					$sec = $t;
					break;
				}
			}
		}
		if ( $sec ) {
			if ( ! isset( $sections[ $sec->term_id ] ) ) {
				$sections[ $sec->term_id ] = array(
					'id'    => (int) $sec->term_id,
					'name'  => $sec->name,
					'order' => (int) get_term_meta( $sec->term_id, 'dinekit_order', true ),
					// The section's own colour from the Menu Builder ('' = none).
					'color' => (string) sanitize_hex_color( (string) get_term_meta( $sec->term_id, 'dinekit_section_color', true ) ),
					'items' => array(),
				);
			}
			$sections[ $sec->term_id ]['items'][] = $item;
		} else {
			$unsectioned[] = $item;
		}
	}

	$list = array_values( $sections );
	usort(
		$list,
		static function ( $a, $b ) {
			return $a['order'] <=> $b['order'];
		}
	);
	if ( $unsectioned ) {
		$list[] = array(
			'id'    => 0,
			// A fully flat menu (no sections at all) needs no group header;
			// "More" only makes sense as the tail after real sections.
			'name'  => $list ? __( 'More', 'dinekit' ) : '',
			'order' => 9999,
			'items' => $unsectioned,
		);
	}
	// A guest reading in another language sees the translated words; the ids,
	// positions and prices underneath are the same, so the basket and the
	// server's price check are unaffected. Staff screens never set a language.
	if ( function_exists( '\DineKit\Languages\translate_menu' ) ) {
		$list = \DineKit\Languages\translate_menu( $list );
	}
	return $list;
}

/**
 * [dinekit_order] shortcode.
 *
 * @param array<string,string>|string $atts Attributes.
 * @return string
 */
function order_shortcode( $atts ) {
	require_once DINEKIT_DIR . 'includes/ordering/form.php';
	$atts = shortcode_atts(
		array(
			'menu'    => 0,
			'heading' => __( 'Order online', 'dinekit' ),
			// list | grid: overrides the layout chosen in Orders → Settings for this page.
			'layout'  => '',
		),
		$atts,
		'dinekit_order'
	);
	return Form\render( (int) $atts['menu'], (string) $atts['heading'], strtolower( (string) $atts['layout'] ) );
}

/**
 * Manage permission.
 *
 * @return bool
 */
function can_manage() {
	return current_user_can( 'manage_options' );
}

/**
 * Order statuses.
 *
 * @return array<string,string>
 */
function statuses() {
	return array(
		'open'             => __( 'Open tab', 'dinekit' ),
		'sent'             => __( 'Sent to kitchen', 'dinekit' ),
		'new'              => __( 'New', 'dinekit' ),
		'preparing'        => __( 'Preparing', 'dinekit' ),
		'ready'            => __( 'Ready', 'dinekit' ),
		'served'           => __( 'Served', 'dinekit' ),
		'out_for_delivery' => __( 'Out for delivery', 'dinekit' ),
		'delivered'        => __( 'Delivered', 'dinekit' ),
		'completed'        => __( 'Completed', 'dinekit' ),
		'cancelled'        => __( 'Cancelled', 'dinekit' ),
	);
}

/**
 * Register the order post type + meta.
 *
 * @return void
 */
function register() {
	register_post_type(
		'dinekit_order',
		array(
			'labels'       => array(
				'name'          => __( 'Orders', 'dinekit' ),
				'singular_name' => __( 'Order', 'dinekit' ),
			),
			'description'  => __( 'Commission-free customer orders.', 'dinekit' ),
			'public'       => false,
			'show_ui'      => false,
			'show_in_menu' => false,
			'show_in_rest' => false,
			'supports'     => array( 'title' ),
			'rewrite'      => false,
			'has_archive'  => false,
			'map_meta_cap' => true,
		)
	);

	$meta = array(
		'dinekit_order_number'          => 'integer',
		'dinekit_order_items'           => 'string',  // JSON of recomputed lines.
		'dinekit_order_total'           => 'string',  // Decimal string.
		'dinekit_order_status'          => 'string',
		'dinekit_order_name'            => 'string',
		'dinekit_order_email'           => 'string',
		'dinekit_order_phone'           => 'string',
		'dinekit_order_notes'           => 'string',
		'dinekit_order_when'            => 'string',  // 'asap' or H:i.
		'dinekit_order_when_date'       => 'string',  // Y-m-d when scheduled for a future day ('' = today).
		'dinekit_order_checked'         => 'string',  // ISO time the floor last checked the table.
		'dinekit_order_slot'            => 'string',  // Kitchen capacity slot key (Y-m-d H:i bucket).
		'dinekit_order_payment'         => 'string',  // unpaid | pending | authorized | paid | refunded | released | on_collection.
		'dinekit_order_source'          => 'string',
		'dinekit_order_pi'              => 'string',  // Stripe PaymentIntent id.
		'dinekit_order_archived'        => 'integer', // 1 = archived (never hard-deleted).
		'dinekit_order_history'         => 'string',  // JSON: [{t:ISO, e:event}] audit trail.
		'dinekit_order_refund_due'      => 'integer', // 1 = a refund is owed but failed automatically.
		'dinekit_order_tax_sale'        => 'string',  // JSON: the original sale's tax, written once, never changed.
		'dinekit_order_ledger_missing'  => 'integer', // 1 = a payment's record still has to be written (repair_ledger()).
		'dinekit_order_email_log'       => 'string',  // JSON: [{t,to,type,ok}] email sends.
		'dinekit_order_printed'         => 'string',  // ISO time the ticket was last printed.
		'dinekit_order_fulfilment'      => 'string',  // collection | delivery.
		'dinekit_order_address'         => 'string',  // Delivery address (when delivery).
		'dinekit_order_fee'             => 'string',  // Delivery fee (decimal string).
		'dinekit_order_channel'         => 'string',  // online | takeaway | dine_in | delivery (POS).
		'dinekit_order_table_id'        => 'integer', // Dine-in table (POS); reuses dinekit_table.
		'dinekit_order_covers'          => 'integer', // Dine-in party size (POS).
		'dinekit_order_tenders'         => 'string',  // JSON: [{type,amount,t}] payments taken (POS).
		'dinekit_order_service'         => 'string',  // Service charge (decimal string).
		'dinekit_order_tip'             => 'string',  // Tip (decimal string).
		'dinekit_order_discount'        => 'string',  // Discount (decimal string) = sum of the adjustments.
		'dinekit_order_adjustments'     => 'string',  // JSON: discounts, complimentary items, loyalty (see adjustments()).
		'dinekit_order_removed_lines'   => 'string',  // JSON: items taken off the bill, who and when.
		'dinekit_order_kitchen_cancels' => 'string', // JSON: sent dishes cancelled, shown on the Kitchen Display.
		'dinekit_order_pay_token'       => 'string',  // Public pay-by-QR token.
		'dinekit_order_member'          => 'integer', // Loyalty member on the tab.
		'dinekit_order_redeem'          => 'integer', // Points redeemed on this order.
		'dinekit_order_loyalty_done'    => 'integer', // 1 once points have been awarded.
	);
	foreach ( $meta as $key => $type ) {
		register_post_meta(
			'dinekit_order',
			$key,
			array(
				'type'              => $type,
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => 'integer' === $type ? 'absint' : 'sanitize_text_field',
				'auth_callback'     => __NAMESPACE__ . '\\can_manage',
			)
		);
	}
}

/**
 * Ordering settings (merged over defaults).
 *
 * @return array<string,mixed>
 */
function get_settings() {
	$defaults = array(
		'enabled'          => true,  // Collection and delivery orders from the order page.
		'table_enabled'    => true,  // Table QR orders (separate since 1.2.39).
		'auto_accept'      => false, // false = receive & hold (accept/reject); true = auto-accept on arrival.
		// Trading window. Opening Hours is the single source of truth: by default we
		// take orders whenever the venue is open, right up to closing time.
		'hours_gate'       => true,  // Refuse orders when Opening Hours say closed.
		'last_orders_mins' => 0,     // Stop taking orders N mins before close (0 = until close).
		'prep_mins'        => 30,    // Minimum lead time before collection.
		'min_order'        => 0,     // Minimum order value (0 = none).
		'slot_mins'        => 15,    // Kitchen time-slot length, minutes (for capacity throttling).
		'slot_max'         => 0,     // Max orders per slot (0 = unlimited / off).
		'preorder_days'    => 0,     // Days ahead a diner may schedule an order (0 = today only).
		'closed_orders'    => 'none', // While closed: 'none' = no orders until we open; 'later' = orders for later times today.
		'kds_lead_mins'    => 60,    // Show a TIMED order on the kitchen screen N min before its slot (0 = all day).
		'emails_enabled'   => true,  // Send customer + kitchen order emails.
		'notify_email'     => '',    // Kitchen recipient (empty = site admin).
		'printer_email'    => '',    // Email-to-print device address (auto-print tickets).
		// Delivery (non-tracked). Live driver/Maps tracking is a later expansion.
		'delivery_enabled' => false, // Offer delivery alongside collection.
		'delivery_fee'     => 0,     // Flat delivery fee.
		'delivery_min'     => 0,     // Minimum food subtotal for delivery (0 = none).
		'delivery_mins'    => 45,    // Estimated delivery lead time.
		'delivery_area'    => '',    // Free-text note about the delivery area/zones.
		'delivery_zones'   => array(), // Zones by postcode, each with its own fee and minimum. Empty = one flat fee.
		'table_qr_pay'     => false, // Table QR orders: false = add to tab (pay later), true = pay upfront.
		'vouchers'         => true,  // Staff may record a voucher payment at the till.
		'online_tips'      => false, // Ask guests for a tip when they pay by card online or by QR.
		'unpaid_mins'      => 30,    // An online order not paid by card within this many minutes is cancelled.
		'service_pct'      => 12.5,  // Default dine-in service charge %, editable at the till (saves back here).
		'cash_rounding'    => 0,     // Round each cash payment to this step (0 = off; 0.05, 0.1, 0.5, 1, 5 or 10).
		'pay_later'        => false, // With card payments on: also let collection guests pay when they collect.
		'order_layout'     => 'list', // How dishes are laid out on the order page: list | grid (picture grid).
		'ready_email'      => false, // Email the guest when their collection order is marked Ready.
		'paused_until'     => 0,     // Online ordering is paused until this time (unix; 0 = not paused).
		// Loyalty. The defaults are the rates DineKit always used.
		'loyalty_earn'     => 1,     // Points earned for every 1 of currency spent.
		'loyalty_redeem'   => 20,    // Points that are worth 1 of currency off a bill.
		'loyalty_online'   => false, // Offer points at the online checkout.
		'loyalty_spend'    => false, // Members may spend points at the online checkout (code by email).
		// Venues with more than one menu or order page pick which one each
		// channel uses. 0 = automatic (all menus / the oldest order page).
		'pos_menu'         => 0,     // Menu Take Order and New Order show.
		'online_page'      => 0,     // Page shared as "your online ordering page".
		'table_page'       => 0,     // Page table QR codes open.
	);
	$stored = get_option( SETTINGS, array() );
	if ( ! is_array( $stored ) ) {
		return $defaults;
	}
	$merged = array_merge( $defaults, $stored );
	// Before 1.2.39 one switch closed both kinds of order; a restaurant that
	// had it off keeps table QR ordering off too until it chooses otherwise.
	if ( ! array_key_exists( 'table_enabled', $stored ) ) {
		$merged['table_enabled'] = ! empty( $merged['enabled'] );
	}
	return $merged;
}

/**
 * The page table QR codes open, when it is only for table orders: a page
 * chosen for table QR codes that is not also the online ordering page.
 * Opened without a valid table code, it asks the guest to scan instead of
 * taking a collection order. 0 when table codes and collection share a page.
 *
 * @return int
 */
function table_only_page_id() {
	require_once DINEKIT_DIR . 'includes/sample.php';
	$s = namespace\get_settings();
	if ( empty( $s['table_page'] ) ) {
		return 0;
	}
	$table  = \DineKit\Sample\order_page( 'table' );
	$online = \DineKit\Sample\order_page( 'online' );
	if ( ! $table || (int) $table['id'] !== (int) $s['table_page'] ) {
		return 0;
	}
	return $online && (int) $online['id'] === (int) $table['id'] ? 0 : (int) $table['id'];
}

/**
 * A short signature an order page sends back with its order, naming the menu
 * it showed and whether it was a table or a collection page. The server only
 * accepts dishes from that menu, so prices from one channel cannot be used on
 * the other.
 *
 * @param int    $menu_id Menu (0 = every menu).
 * @param string $channel table|collection.
 * @return string
 */
function menu_sig( $menu_id, $channel ) {
	return substr( wp_hash( 'dinekit_menu|' . ( 'table' === $channel ? 'table' : 'collection' ) . '|' . (int) $menu_id ), 0, 24 );
}

/**
 * Check that every dish in an order is on the menu of the page it came from.
 *
 * @param array<string,mixed> $computed recompute() result.
 * @param mixed               $menu_id  Menu the page says it showed.
 * @param mixed               $sig      Its menu_sig().
 * @param string              $channel  table|collection.
 * @return \WP_Error|null
 */
function menu_error( $computed, $menu_id, $sig, $channel ) {
	$menu_id = absint( $menu_id );
	$sig     = is_string( $sig ) ? $sig : '';
	if ( '' === $sig || ! hash_equals( namespace\menu_sig( $menu_id, $channel ), $sig ) ) {
		// A page cached before 1.2.39 sends no signature. That is only refused
		// where the channels are kept apart; elsewhere the order goes through
		// as before.
		if ( ! namespace\table_only_page_id() ) {
			return null;
		}
		return new \WP_Error( 'dinekit_order_menu', __( 'This page has changed. Please reload it and try again.', 'dinekit' ), array( 'status' => 409 ) );
	}
	if ( ! $menu_id ) {
		return null;
	}
	$on_menu = namespace\menu_item_ids( $menu_id );
	foreach ( (array) ( $computed['items'] ?? array() ) as $line ) {
		if ( ! in_array( (int) ( $line['itemId'] ?? 0 ), $on_menu, true ) ) {
			return new \WP_Error( 'dinekit_order_menu', __( 'Some dishes in your basket are not on this menu. Please reload the page and try again.', 'dinekit' ), array( 'status' => 400 ) );
		}
	}
	return null;
}

/**
 * Every dish on a menu, its sections included (the same dishes its order page
 * lists).
 *
 * @param int $menu_id Menu.
 * @return int[]
 */
function menu_item_ids( $menu_id ) {
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_menu_item',
			'post_status'    => 'publish',
			'posts_per_page' => 1000, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- one menu's dishes.
			'fields'         => 'ids',
			'no_found_rows'  => true,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			'tax_query'      => array(
				array(
					'taxonomy' => 'dinekit_menu',
					'field'    => 'term_id',
					'terms'    => (int) $menu_id,
				),
			),
		)
	);
	return array_map( 'intval', $ids );
}

/**
 * The menu staff order from (Take Order, New Order). 0 = every menu. A menu
 * that has since been deleted falls back to every menu, never an empty till.
 *
 * @return int
 */
function pos_menu_id() {
	$s    = namespace\get_settings();
	$menu = isset( $s['pos_menu'] ) ? absint( $s['pos_menu'] ) : 0;
	return $menu && term_exists( $menu, 'dinekit_menu' ) ? $menu : 0;
}

/**
 * Are we currently accepting orders? Opening Hours decide whether the venue is
 * trading; `last_orders_mins` pulls the shutter down early. Both admin (kitchen
 * board) and the public checkout ask this, so there's one answer, not two.
 *
 * @param string $channel collection|table.
 * @return array{accepting:bool,reason:string,message:string}
 */
function accepting_orders( $channel = 'collection' ) {
	$s = namespace\get_settings();

	if ( 'table' === $channel ? empty( $s['table_enabled'] ) : empty( $s['enabled'] ) ) {
		return array(
			'accepting' => false,
			'reason'    => 'disabled',
			'message'   => 'table' === $channel
				? __( 'Table ordering is closed at the moment. Please ask a member of staff.', 'dinekit' )
				: __( 'Online ordering is currently unavailable.', 'dinekit' ),
		);
	}
	// Paused from the Orders screen (a busy kitchen).
	$until = namespace\paused_until();
	if ( $until ) {
		require_once DINEKIT_DIR . 'includes/hours.php';
		return array(
			'accepting' => false,
			'reason'    => 'paused',
			'message'   => $until >= PAUSED_OPEN_ENDED || wp_date( 'Y-m-d', $until ) !== wp_date( 'Y-m-d' )
				? __( 'We’re not taking online orders at the moment. Please try again a little later.', 'dinekit' )
				/* translators: %s: a time, e.g. 19:30. */
				: sprintf( __( 'We’re very busy, so online ordering is paused for a moment. Please try again from %s.', 'dinekit' ), wp_date( (string) get_option( 'time_format' ), $until ) ),
		);
	}
	if ( empty( $s['hours_gate'] ) ) {
		return array(
			'accepting' => true,
			'reason'    => '',
			'message'   => '',
		);
	}

	require_once DINEKIT_DIR . 'includes/hours.php';
	$status = \DineKit\Hours\status();

	if ( empty( $status['open'] ) ) {
		return array(
			'accepting' => false,
			'reason'    => 'closed',
			'message'   => __( 'We’re closed right now, so we can’t take your order.', 'dinekit' ),
		);
	}

	$cutoff_mins = (int) $s['last_orders_mins'];
	if ( $cutoff_mins > 0 && ! empty( $status['until_ts'] ) ) {
		$cutoff_ts = (int) $status['until_ts'] - ( $cutoff_mins * MINUTE_IN_SECONDS );
		if ( time() >= $cutoff_ts ) {
			return array(
				'accepting' => false,
				'reason'    => 'last_orders',
				'message'   => sprintf(
					/* translators: %s: last-orders time, e.g. "21:30". */
					__( 'Last orders were at %s. We’re no longer taking orders tonight.', 'dinekit' ),
					\DineKit\Hours\format_time( wp_date( 'H:i', $cutoff_ts ) )
				),
			);
		}
	}

	return array(
		'accepting' => true,
		'reason'    => '',
		'message'   => '',
	);
}

/**
 * The kitchen time-slot key for a requested fulfilment time. Orders are bucketed
 * into slots of `slot_mins`; ASAP orders land in the slot `prep_mins` out (when
 * the food will actually be ready). The returned key is a stable string used to
 * count how many orders target the same slot.
 *
 * @param string $when 'asap' or 'HH:MM'.
 * @param string $date Optional Y-m-d for a scheduled future-day order; '' = today.
 * @return string Slot key, e.g. "2026-07-27 19:15".
 */
function slot_key( $when, $date = '' ) {
	$s    = namespace\get_settings();
	$mins = max( 5, (int) $s['slot_mins'] );
	// phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- relative slot bucketing, not an absolute/UTC time.
	$now = current_time( 'timestamp' );
	$day = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ? $date : wp_date( 'Y-m-d' );
	if ( 'asap' === $when || ! preg_match( '/^\d{1,2}:\d{2}$/', (string) $when ) ) {
		// ASAP only makes sense today; a future day without a time lands on noon
		// so the key is at least stable (the REST layer rejects that combo anyway).
		$target = wp_date( 'Y-m-d' ) === $day ? $now + ( (int) $s['prep_mins'] * 60 ) : strtotime( $day . ' 12:00:00' );
	} else {
		$target = strtotime( $day . ' ' . $when . ':00' );
		if ( ! $target ) {
			$target = $now;
		}
	}
	$bucket = (int) floor( $target / ( $mins * 60 ) ) * ( $mins * 60 );
	return gmdate( 'Y-m-d H:i', $bucket );
}

/**
 * Which of the given fulfilment times are already at capacity.
 *
 * Answers the public order form's "don't offer a slot the kitchen can't take"
 * question. The CLIENT sends its candidate times and we map them through
 * slot_key() here — deliberately, so the bucketing rule lives in exactly one
 * place. Duplicating it in JS would drift the moment slot_mins changed.
 *
 * One query for the whole day rather than one per slot: a public endpoint that
 * fired 40 meta queries per checkout render would be a gift to anyone looking
 * for a cheap way to load the site.
 *
 * @param string[] $times Candidate times ('asap' or 'HH:MM').
 * @param string   $date  Optional Y-m-d for a scheduled day; '' = today.
 * @return string[] The subset that is full. Empty when the throttle is off.
 */
function full_slots( $times, $date = '' ) {
	$s   = namespace\get_settings();
	$max = (int) $s['slot_max'];
	if ( $max <= 0 ) {
		return array();
	}
	$counts = namespace\slot_counts_for_day( $date );
	$full   = array();
	foreach ( (array) $times as $when ) {
		$key = namespace\slot_key( $when, $date );
		if ( isset( $counts[ $key ] ) && $counts[ $key ] >= $max ) {
			$full[] = $when;
		}
	}
	return $full;
}

/**
 * The venue's open periods on a given date, honouring holiday overrides —
 * the Opening Hours week template projected onto a calendar day.
 *
 * @param string $date Y-m-d.
 * @return array<int,array{open:string,close:string}>
 */
function periods_for_date( $date ) {
	require_once DINEKIT_DIR . 'includes/hours.php';
	$data    = \DineKit\Hours\get();
	$holiday = \DineKit\Hours\holiday_for( $date );
	if ( $holiday ) {
		if ( ! empty( $holiday['closed'] ) ) {
			return array();
		}
		if ( ! empty( $holiday['periods'] ) ) {
			return (array) $holiday['periods'];
		}
		// "Open" with no hours of its own = the normal week.
	}
	$ts = strtotime( $date . ' 12:00:00' );
	if ( ! $ts ) {
		return array();
	}
	$day_key = strtolower( substr( gmdate( 'D', $ts ), 0, 3 ) );
	return isset( $data['week'][ $day_key ] ) ? (array) $data['week'][ $day_key ] : array();
}

/**
 * Is the venue open at a specific date + time (per Opening Hours)?
 *
 * @param string $date Y-m-d.
 * @param string $time HH:MM.
 * @return bool
 */
function open_at( $date, $time ) {
	foreach ( namespace\periods_for_date( $date ) as $p ) {
		if ( isset( $p['open'], $p['close'] ) && $time >= $p['open'] && $time < $p['close'] ) {
			return true;
		}
	}
	return false;
}

/**
 * Same-day collection/delivery times a guest may choose right now, as HH:MM in
 * 15-minute steps: from now + prep time, and (when ordering follows Opening
 * Hours) only inside today's open periods. The order form offers exactly these
 * and place_order() checks a submitted time against the same rule, so the
 * picker and the server cannot disagree (support ticket #27).
 *
 * @return string[]
 */
function today_slots() {
	$out = array();
	foreach ( namespace\today_windows() as $w ) {
		for ( $m = (int) ( ceil( $w[0] / 15 ) * 15 ); $m < $w[1]; $m += 15 ) {
			$out[] = sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
		}
	}
	return array_slice( array_values( array_unique( $out ) ), 0, 60 );
}

/**
 * A dish's allergens ("Gluten (wheat)"), "may contain" traces and dietary tags
 * as display labels, using the same names and Natasha's Law sources as the menu.
 *
 * @param \WP_Post         $post         Menu item.
 * @param array<int,array> $allergen_map Allergen data keyed by term id.
 * @return array{allergens:string[],traces:string[],dietary:string[]}
 */
function item_allergen_info( $post, $allergen_map ) {
	$out      = array(
		'allergens' => array(),
		'traces'    => array(),
		'dietary'   => array(),
	);
	$contains = array();
	$terms    = get_the_terms( $post, 'dinekit_allergen' );
	if ( is_array( $terms ) ) {
		$src_sel  = json_decode( (string) get_post_meta( $post->ID, 'dinekit_allergen_sources', true ), true );
		$src_sel  = is_array( $src_sel ) ? $src_sel : array();
		$src_opts = \DineKit\PostTypes\allergen_sources();
		foreach ( $terms as $a ) {
			if ( ! isset( $allergen_map[ $a->term_id ] ) ) {
				continue;
			}
			$contains[] = (int) $a->term_id;
			$label      = $allergen_map[ $a->term_id ]['name'];
			if ( ! empty( $src_sel[ $a->slug ] ) && isset( $src_opts[ $a->slug ] ) ) {
				$names = array();
				foreach ( (array) $src_sel[ $a->slug ] as $k ) {
					if ( isset( $src_opts[ $a->slug ][ $k ] ) ) {
						$names[] = $src_opts[ $a->slug ][ $k ];
					}
				}
				if ( $names ) {
					$label .= ' (' . implode( ', ', $names ) . ')';
				}
			}
			$out['allergens'][] = $label;
		}
	}
	foreach ( \DineKit\Render\trace_ids( $post->ID, $contains, $allergen_map ) as $id ) {
		$out['traces'][] = $allergen_map[ $id ]['name'];
	}
	$diet = get_the_terms( $post, 'dinekit_dietary' );
	if ( is_array( $diet ) ) {
		foreach ( $diet as $d ) {
			$out['dietary'][] = \DineKit\PostTypes\term_label( $d );
		}
	}
	return $out;
}

/**
 * What the order page should offer for today, given whether we're trading.
 *
 * While the venue is closed (Opening Hours), the restaurant chooses: take no
 * orders until it opens ('none'), or take orders for later times today
 * ('later'). After last orders, or with ordering switched off, nothing today.
 *
 * @param string $channel collection|table (a table QR order paid upfront).
 * @return array{accepting:bool,later:bool,message:string}
 */
function today_checkout_state( $channel = 'collection' ) {
	$gate = namespace\accepting_orders( $channel );
	if ( ! empty( $gate['accepting'] ) ) {
		return array(
			'accepting' => true,
			'later'     => false,
			'message'   => '',
		);
	}
	$s     = namespace\get_settings();
	$slots = 'closed' === $gate['reason'] ? namespace\today_slots() : array();
	if ( ! $slots ) {
		return array(
			'accepting' => false,
			'later'     => false,
			'message'   => $gate['message'],
		);
	}
	require_once DINEKIT_DIR . 'includes/hours.php';
	if ( 'later' === $s['closed_orders'] ) {
		return array(
			'accepting' => false,
			'later'     => true,
			'message'   => sprintf(
				/* translators: %s: earliest collection time today, e.g. "12:30". */
				__( 'We’re closed right now, but you can order for later today, from %s.', 'dinekit' ),
				\DineKit\Hours\format_time( $slots[0] )
			),
		);
	}
	// When do we open again today? The first period that starts after now.
	$now  = new \DateTimeImmutable( 'now', wp_timezone() );
	$mins = (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' );
	$next = '';
	foreach ( namespace\periods_for_date( $now->format( 'Y-m-d' ) ) as $p ) {
		if ( ! isset( $p['open'] ) || ! preg_match( '/^(\d{2}):(\d{2})$/', (string) $p['open'], $mm ) ) {
			continue;
		}
		$at = (int) $mm[1] * 60 + (int) $mm[2];
		if ( $at > $mins && ( '' === $next || $p['open'] < $next ) ) {
			$next = $p['open'];
		}
	}
	return array(
		'accepting' => false,
		'later'     => false,
		'message'   => '' === $next ? $gate['message'] : sprintf(
			/* translators: %s: opening time today, e.g. "12:00". */
			__( 'We’re closed right now. You can order from %s.', 'dinekit' ),
			\DineKit\Hours\format_time( $next )
		),
	);
}

/**
 * Is a same-day HH:MM a time a guest may order for right now?
 *
 * Same rule as today_slots(), but any minute counts (not only 15-minute
 * steps), with a few minutes' grace on the prep lead so a guest who sat on the
 * checkout form isn't refused for the slot they were shown.
 *
 * @param string $when HH:MM.
 * @return bool
 */
function valid_today_time( $when ) {
	if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', (string) $when, $mm ) ) {
		return false;
	}
	$t = (int) $mm[1] * 60 + (int) $mm[2];
	foreach ( namespace\today_windows( 10 ) as $w ) {
		if ( $t >= $w[0] && $t < $w[1] ) {
			return true;
		}
	}
	return false;
}

/**
 * Today's orderable windows as [from, to) minute-of-day pairs.
 *
 * @param int $grace Minutes knocked off the prep lead time.
 * @return array<int,array{0:int,1:int}>
 */
function today_windows( $grace = 0 ) {
	$s     = namespace\get_settings();
	$now   = new \DateTimeImmutable( 'now', wp_timezone() );
	$start = (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' ) + max( 0, (int) $s['prep_mins'] - (int) $grace );
	$end   = 24 * 60; // A same-day time can't name tomorrow.
	if ( empty( $s['hours_gate'] ) ) {
		return $start < $end ? array( array( $start, $end ) ) : array();
	}
	$out = array();
	foreach ( namespace\periods_for_date( $now->format( 'Y-m-d' ) ) as $p ) {
		if ( ! isset( $p['open'], $p['close'] ) || ! preg_match( '/^\d{2}:\d{2}$/', $p['open'] ) || ! preg_match( '/^\d{2}:\d{2}$/', $p['close'] ) ) {
			continue;
		}
		$open  = (int) substr( $p['open'], 0, 2 ) * 60 + (int) substr( $p['open'], 3, 2 );
		$close = (int) substr( $p['close'], 0, 2 ) * 60 + (int) substr( $p['close'], 3, 2 );
		if ( $close <= $open ) {
			$close = $end; // Open past midnight: today's part runs to midnight.
		}
		$from = max( $open, $start );
		if ( $from < $close ) {
			$out[] = array( $from, min( $close, $end ) );
		}
	}
	return $out;
}

/**
 * Live order counts per slot key for a day, as slot_key => count.
 *
 * @param string $date Y-m-d; defaults to today in site time.
 * @return array<string,int>
 */
function slot_counts_for_day( $date = '' ) {
	$date   = '' !== $date ? $date : wp_date( 'Y-m-d' );
	$ids    = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- one day's orders.
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => 'dinekit_order_slot',
					'value'   => $date,
					'compare' => 'LIKE',
				),
			),
		)
	);
	$counts = array();
	foreach ( $ids as $id ) {
		if ( 'cancelled' === (string) get_post_meta( $id, 'dinekit_order_status', true ) ) {
			continue;
		}
		$key = (string) get_post_meta( $id, 'dinekit_order_slot', true );
		if ( '' !== $key ) {
			$counts[ $key ] = isset( $counts[ $key ] ) ? $counts[ $key ] + 1 : 1;
		}
	}
	return $counts;
}

/**
 * How many live (non-cancelled) orders already target a given slot key.
 *
 * @param string $slot_key Slot key from slot_key().
 * @return int
 */
function slot_count( $slot_key ) {
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- one slot's orders.
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'   => 'dinekit_order_slot',
					'value' => $slot_key,
				),
			),
		)
	);
	$n   = 0;
	foreach ( $ids as $id ) {
		if ( 'cancelled' !== (string) get_post_meta( $id, 'dinekit_order_status', true ) ) {
			++$n;
		}
	}
	return $n;
}

/**
 * Save ordering settings.
 *
 * @param array<string,mixed> $data Incoming.
 * @return array<string,mixed>
 */
function save_settings( $data ) {
	$current = namespace\get_settings();
	if ( isset( $data['enabled'] ) ) {
		$current['enabled'] = (bool) $data['enabled'];
	}
	if ( isset( $data['table_enabled'] ) ) {
		$current['table_enabled'] = (bool) $data['table_enabled'];
	}
	if ( isset( $data['vouchers'] ) ) {
		$current['vouchers'] = (bool) $data['vouchers'];
	}
	if ( isset( $data['online_tips'] ) ) {
		$current['online_tips'] = (bool) $data['online_tips'];
	}
	if ( isset( $data['unpaid_mins'] ) ) {
		$current['unpaid_mins'] = in_array( (int) $data['unpaid_mins'], array( 15, 30, 60, 120, 240 ), true ) ? (int) $data['unpaid_mins'] : 30;
	}
	if ( isset( $data['auto_accept'] ) ) {
		$current['auto_accept'] = (bool) $data['auto_accept'];
	}
	if ( isset( $data['table_qr_pay'] ) ) {
		$current['table_qr_pay'] = (bool) $data['table_qr_pay'];
	}
	if ( isset( $data['hours_gate'] ) ) {
		$current['hours_gate'] = (bool) $data['hours_gate'];
	}
	if ( isset( $data['last_orders_mins'] ) ) {
		$current['last_orders_mins'] = max( 0, min( 480, absint( $data['last_orders_mins'] ) ) );
	}
	if ( isset( $data['prep_mins'] ) ) {
		$current['prep_mins'] = max( 0, min( 480, absint( $data['prep_mins'] ) ) );
	}
	if ( isset( $data['min_order'] ) ) {
		$current['min_order'] = max( 0, (float) $data['min_order'] );
	}
	if ( isset( $data['slot_mins'] ) ) {
		$current['slot_mins'] = max( 5, min( 120, absint( $data['slot_mins'] ) ) );
	}
	if ( isset( $data['slot_max'] ) ) {
		$current['slot_max'] = max( 0, min( 500, absint( $data['slot_max'] ) ) );
	}
	if ( isset( $data['preorder_days'] ) ) {
		$current['preorder_days'] = max( 0, min( 14, absint( $data['preorder_days'] ) ) );
	}
	if ( isset( $data['closed_orders'] ) ) {
		$current['closed_orders'] = 'later' === $data['closed_orders'] ? 'later' : 'none';
	}
	if ( isset( $data['kds_lead_mins'] ) ) {
		$current['kds_lead_mins'] = max( 0, min( 1440, absint( $data['kds_lead_mins'] ) ) );
	}
	if ( isset( $data['service_pct'] ) ) {
		$current['service_pct'] = max( 0, min( 100, (float) $data['service_pct'] ) );
	}
	if ( isset( $data['cash_rounding'] ) ) {
		$step                     = round( (float) $data['cash_rounding'], 2 );
		$current['cash_rounding'] = in_array( $step, cash_rounding_steps(), true ) ? $step : 0;
	}
	if ( isset( $data['pay_later'] ) ) {
		$current['pay_later'] = (bool) $data['pay_later'];
	}
	if ( isset( $data['order_layout'] ) ) {
		$current['order_layout'] = 'grid' === $data['order_layout'] ? 'grid' : 'list';
	}
	if ( isset( $data['ready_email'] ) ) {
		$current['ready_email'] = (bool) $data['ready_email'];
	}
	// Pause online ordering: for a number of minutes, until switched back on
	// (-1), or resume now (0). Only this key changes the pause.
	if ( isset( $data['pause_mins'] ) ) {
		$mins = (int) $data['pause_mins'];
		if ( $mins < 0 ) {
			$current['paused_until'] = PAUSED_OPEN_ENDED;
		} elseif ( 0 === $mins ) {
			$current['paused_until'] = 0;
		} else {
			$current['paused_until'] = time() + min( 24 * 60, $mins ) * MINUTE_IN_SECONDS;
		}
	}
	if ( isset( $data['loyalty_earn'] ) ) {
		$current['loyalty_earn'] = max( 0, min( 100, round( (float) $data['loyalty_earn'], 2 ) ) );
	}
	if ( isset( $data['loyalty_redeem'] ) ) {
		$current['loyalty_redeem'] = max( 1, min( 100000, absint( $data['loyalty_redeem'] ) ) );
	}
	if ( isset( $data['loyalty_online'] ) ) {
		$current['loyalty_online'] = (bool) $data['loyalty_online'];
	}
	if ( isset( $data['loyalty_spend'] ) ) {
		$current['loyalty_spend'] = (bool) $data['loyalty_spend'];
	}
	if ( isset( $data['emails_enabled'] ) ) {
		$current['emails_enabled'] = (bool) $data['emails_enabled'];
	}
	if ( isset( $data['notify_email'] ) ) {
		$email                   = sanitize_email( (string) $data['notify_email'] );
		$current['notify_email'] = is_email( $email ) ? $email : '';
	}
	if ( isset( $data['printer_email'] ) ) {
		$pemail                   = sanitize_email( (string) $data['printer_email'] );
		$current['printer_email'] = is_email( $pemail ) ? $pemail : '';
	}
	if ( isset( $data['delivery_enabled'] ) ) {
		$current['delivery_enabled'] = (bool) $data['delivery_enabled'];
	}
	if ( isset( $data['delivery_fee'] ) ) {
		$current['delivery_fee'] = max( 0, (float) $data['delivery_fee'] );
	}
	if ( isset( $data['delivery_min'] ) ) {
		$current['delivery_min'] = max( 0, (float) $data['delivery_min'] );
	}
	if ( isset( $data['delivery_mins'] ) ) {
		$current['delivery_mins'] = max( 0, min( 480, absint( $data['delivery_mins'] ) ) );
	}
	if ( isset( $data['delivery_area'] ) ) {
		$current['delivery_area'] = sanitize_text_field( (string) $data['delivery_area'] );
	}
	if ( isset( $data['delivery_zones'] ) ) {
		$current['delivery_zones'] = namespace\clean_zones( $data['delivery_zones'] );
	}
	if ( isset( $data['pos_menu'] ) ) {
		$menu                = absint( $data['pos_menu'] );
		$current['pos_menu'] = $menu && term_exists( $menu, 'dinekit_menu' ) ? $menu : 0;
	}
	foreach ( array( 'online_page', 'table_page' ) as $page_key ) {
		if ( isset( $data[ $page_key ] ) ) {
			$page_id              = absint( $data[ $page_key ] );
			$current[ $page_key ] = $page_id && 'page' === get_post_type( $page_id ) ? $page_id : 0;
		}
	}
	// Until the table switch is set, it follows the main one (see get_settings),
	// so turning ordering back on from the dashboard opens table orders too.
	$stored = get_option( SETTINGS, array() );
	if ( ! isset( $data['table_enabled'] ) && ( ! is_array( $stored ) || ! array_key_exists( 'table_enabled', $stored ) ) ) {
		unset( $current['table_enabled'] );
	}
	update_option( SETTINGS, $current );
	return namespace\get_settings();
}

/**
 * Append an event to an order's history audit trail (oldest first).
 *
 * @param int    $id    Order id.
 * @param string $event Human-readable event.
 * @return void
 */
function log_event( $id, $event ) {
	$log = json_decode( (string) get_post_meta( $id, 'dinekit_order_history', true ), true );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	$log[] = array(
		't' => current_time( 'c' ),
		'e' => (string) $event,
	);
	if ( count( $log ) > 100 ) {
		$log = array_slice( $log, -100 );
	}
	update_post_meta( $id, 'dinekit_order_history', wp_slash( wp_json_encode( $log ) ) );
}

/**
 * A tender (payment method) key as a lowercase word for use inside a sentence
 * ("Payment taken: cash 12.50"). DISPLAY ONLY — keep storing/comparing the raw
 * key. Matches tenderWord() in src/lib/orderLabels.js. Unknown keys fall back
 * to the raw value.
 *
 * @param string $type Tender key (cash/card/voucher/comp/account).
 * @return string
 */
function tender_word( $type ) {
	$words = array(
		'cash'    => __( 'cash', 'dinekit' ),
		'card'    => __( 'card', 'dinekit' ),
		'voucher' => __( 'voucher', 'dinekit' ),
		'comp'    => __( 'comp', 'dinekit' ),
		'account' => __( 'account', 'dinekit' ),
	);
	return isset( $words[ (string) $type ] ) ? $words[ (string) $type ] : (string) $type;
}

/**
 * A prep-station key as a lowercase word for use inside a sentence
 * ("Ticket printed (kitchen)"). DISPLAY ONLY. '' means every station.
 *
 * @param string $station Station key (kitchen/bar), or '' for all.
 * @return string
 */
function station_word( $station ) {
	$words = array(
		''        => __( 'all', 'dinekit' ),
		'kitchen' => __( 'kitchen', 'dinekit' ),
		'bar'     => __( 'bar', 'dinekit' ),
	);
	return isset( $words[ (string) $station ] ) ? $words[ (string) $station ] : (string) $station;
}

/**
 * A payment-status key as a lowercase word for use inside a sentence
 * ("Payment marked paid"). DISPLAY ONLY. Unknown keys fall back to the raw value.
 *
 * @param string $status Payment status key.
 * @return string
 */
function payment_word( $status ) {
	$words = array(
		'paid'          => __( 'paid', 'dinekit' ),
		'unpaid'        => __( 'unpaid', 'dinekit' ),
		'pending'       => __( 'pending', 'dinekit' ),
		'authorized'    => __( 'authorized', 'dinekit' ),
		'refunded'      => __( 'refunded', 'dinekit' ),
		'part_refunded' => __( 'part-refunded', 'dinekit' ),
		'released'      => __( 'released', 'dinekit' ),
		'on_collection' => __( 'on collection', 'dinekit' ),
	);
	return isset( $words[ (string) $status ] ) ? $words[ (string) $status ] : (string) $status;
}

/**
 * Accept a held order: the ONE place the accept lifecycle lives, whichever
 * screen triggered it (Orders "Accept", Kitchen Display "Start", the staff app).
 * Sets it preparing, captures an authorised card hold, prints the kitchen
 * ticket, tells the customer, and writes the activity log. Without this a
 * kitchen that runs the day from the KDS alone never took the money — the
 * Stripe hold simply expired a week later.
 *
 * Runs once per order: a second Accept (two tablets, a double tap, Accept on
 * Orders after Start on the KDS) is a no-op, so the card, ticket and email are
 * never doubled.
 *
 * Integrations (printing, POS bridges) hook in without touching core:
 * - `dinekit_before_accept_order( $id, $context )` fires before anything changes.
 * - `dinekit_order_accepted( $id, $context )` fires after the order is
 *   preparing, the payment is captured, the ticket printed and the email sent.
 * $context is 'staff' here; auto-accepted orders fire the same pair with 'auto'
 * (see fire_accepted()).
 *
 * The card hold is captured FIRST. If Stripe refuses the capture, nothing
 * else happens: the order stays New (waiting), no ticket prints, the customer
 * is not told it was accepted, `dinekit_order_accepted` does not fire, and
 * `dinekit_order_accept_failed( $id, $context, $error )` fires instead. The
 * claim is released so staff can retry Accept, or Reject to release the hold.
 *
 * @param int $id         Order id.
 * @param int $ready_mins Ready in this many minutes (0 = the restaurant's usual time).
 * @return true|\WP_Error True when accepted (or already accepted); WP_Error when the card capture failed.
 */
function accept_order( $id, $ready_mins = 0 ) {
	$id = (int) $id;
	if ( ! namespace\claim_acceptance( $id ) ) {
		return true;
	}
	/**
	 * Fires just before a held online order is accepted.
	 *
	 * @param int    $id      Order id.
	 * @param string $context 'staff' (Orders Accept, KDS Start, staff app) or 'auto'.
	 */
	do_action( 'dinekit_before_accept_order', $id, 'staff' );
	$captured = capture_payment( $id ); // Captures an authorized hold when present (no-op otherwise).
	if ( is_wp_error( $captured ) ) {
		delete_post_meta( $id, 'dinekit_order_accepted_at' ); // Let staff retry.
		/**
		 * Fires when accepting an order was stopped because the card payment
		 * could not be taken. The order stays New (waiting for acceptance).
		 *
		 * @param int       $id      Order id.
		 * @param string    $context 'staff'.
		 * @param \WP_Error $error   The capture error.
		 */
		do_action( 'dinekit_order_accept_failed', $id, 'staff', $captured );
		return new \WP_Error(
			'dinekit_capture_failed',
			/* translators: %s: payment provider error message. */
			sprintf( __( 'The card payment could not be taken (%s). The order has not been accepted — try Accept again, or reject it to release the customer’s card.', 'dinekit' ), $captured->get_error_message() ),
			array( 'status' => 402 )
		);
	}
	update_post_meta( $id, 'dinekit_order_status', 'preparing' );
	log_event( $id, __( 'Accepted', 'dinekit' ) );
	// When it will be ready: the minutes staff chose, else the restaurant's
	// usual time. Set before the email, which tells the guest.
	if ( is_readable( DINEKIT_DIR . 'includes/track.php' ) ) {
		require_once DINEKIT_DIR . 'includes/track.php';
		$ready_mins = (int) $ready_mins;
		\DineKit\Track\set_ready( $id, $ready_mins > 0 ? time() + min( 600, $ready_mins ) * MINUTE_IN_SECONDS : \DineKit\Track\default_ready_ts( $id ) );
	}
	require_once DINEKIT_DIR . 'includes/ordering/emails.php';
	Emails\printer_ticket( $id ); // Auto-print the kitchen ticket on accept.
	Emails\accepted( $id );
	require_once DINEKIT_DIR . 'includes/activity.php';
	/* translators: %d: order number. */
	\DineKit\Activity\log( 'order', sprintf( __( 'Accepted order #%d', 'dinekit' ), (int) get_post_meta( $id, 'dinekit_order_number', true ) ) );
	namespace\fire_accepted( $id, 'staff' );
	return true;
}

/**
 * Mark an order as accepted, once. Returns false when it already was, so the
 * accept lifecycle (and the hooks around it) can never run twice for one order.
 *
 * @param int $id Order id.
 * @return bool True when this call claimed the acceptance.
 */
function claim_acceptance( $id ) {
	return (bool) add_post_meta( (int) $id, 'dinekit_order_accepted_at', time(), true );
}

/**
 * Fire the public "round fired" action for integrations, once a round (dine-in
 * or counter order) has been saved to the order. The round's lines are the order lines whose
 * `firedId` equals $round_id.
 *
 * @param int    $id       Order (tab) id.
 * @param string $round_id The round's firedId.
 * @param string $context  'qr' (guest at the table) or 'staff' (POS / staff app).
 * @return void
 */
function fire_round( $id, $round_id, $context ) {
	/**
	 * Fires after a round (dine-in or counter order) has been sent to the kitchen and saved.
	 *
	 * @param int    $id       Order (tab) id.
	 * @param string $round_id The round id; its lines carry this as `firedId`.
	 * @param string $context  'qr' (guest QR table ordering) or 'staff' (POS / staff app).
	 */
	do_action( 'dinekit_round_fired', (int) $id, (string) $round_id, (string) $context );
}

/**
 * Announce that a dish the kitchen already had was cancelled. Runs once per
 * cancelled dish, after the cancellation has been saved.
 *
 * @param int   $id     Order (tab) id.
 * @param array $cancel The cancellation record.
 */
function kitchen_item_cancelled( $id, $cancel ) {
	/**
	 * Fires after a dish that was already sent to the kitchen, and not yet
	 * finished, has been cancelled and saved. Meant for kitchen printers and
	 * other systems that need their own cancellation ticket.
	 *
	 * @param int   $id     Order (tab) id.
	 * @param array $cancel {
	 *     The cancellation, the same record the Kitchen Display shows.
	 *
	 *     @type string $id      Unique id of this cancellation. Use it to avoid printing twice.
	 *     @type string $uid     Id of the cancelled line on the order.
	 *     @type string $title   Dish name.
	 *     @type int    $qty     Quantity.
	 *     @type string $size    Price variant label, or ''.
	 *     @type string $round   Round id the dish was sent in (the `firedId` given to dinekit_round_fired).
	 *     @type string $firedAt When that round was sent.
	 *     @type string $station Kitchen station, or ''.
	 *     @type string $at      When it was cancelled.
	 * }
	 */
	do_action( 'dinekit_kitchen_item_cancelled', (int) $id, (array) $cancel );
}

/**
 * Fire the public "order accepted" action for integrations.
 *
 * @param int    $id      Order id.
 * @param string $context 'staff' or 'auto'.
 * @return void
 */
function fire_accepted( $id, $context ) {
	/**
	 * Fires once an online order has been accepted: it is preparing, any card
	 * hold has been captured, the kitchen ticket printed and the customer told.
	 * Fires once per order.
	 *
	 * @param int    $id      Order id.
	 * @param string $context 'staff' (Orders Accept, KDS Start, staff app) or
	 *                        'auto' (auto-accept on arrival).
	 */
	do_action( 'dinekit_order_accepted', (int) $id, (string) $context );
}

/**
 * Is this a held online/collection order still waiting for the restaurant to
 * accept it? Dine-in tabs and QR rounds are never "accepted" — they are fired.
 *
 * @param int $id Order id.
 * @return bool
 */
function awaiting_acceptance( $id ) {
	return 'new' === (string) get_post_meta( $id, 'dinekit_order_status', true )
		&& 'dine_in' !== (string) get_post_meta( $id, 'dinekit_order_channel', true );
}

/**
 * Capture an authorized PaymentIntent hold when an order is accepted. No-op
 * unless the order is currently holding an authorized card (receive-and-hold
 * mode); immediately-charged and cash orders are left untouched.
 *
 * @param int $id Order id.
 * @return true|\WP_Error True when captured or nothing to capture; WP_Error when the capture failed.
 */
function capture_payment( $id ) {
	$pi  = (string) get_post_meta( $id, 'dinekit_order_pi', true );
	$pay = (string) get_post_meta( $id, 'dinekit_order_payment', true );
	// 'authorized' = webhook confirmed the hold; 'pending' = hold placed but the
	// webhook may not have landed yet. Either way the capture must succeed
	// before the order counts as accepted.
	if ( '' === $pi || ! in_array( $pay, array( 'authorized', 'pending' ), true ) ) {
		return true;
	}
	require_once DINEKIT_DIR . 'includes/payments.php';
	$res = \DineKit\Payments\stripe_post( 'payment_intents/' . rawurlencode( $pi ) . '/capture', array() );
	if ( is_wp_error( $res ) ) {
		// Already captured elsewhere (e.g. in the Stripe dashboard)? Then the
		// money IS taken — record it and carry on rather than block the order.
		$intent = \DineKit\Payments\stripe_get( 'payment_intents/' . rawurlencode( $pi ) );
		if ( ! is_wp_error( $intent ) && isset( $intent['status'] ) && 'succeeded' === $intent['status'] ) {
			update_post_meta( $id, 'dinekit_order_payment', 'paid' );
			log_event( $id, __( 'Card captured — payment taken', 'dinekit' ) );
			ledger_card( $id, 'payment', $pi, $intent );
			return true;
		}
		log_event( $id, sprintf( /* translators: %s: error message. */ __( 'Card capture failed: %s', 'dinekit' ), $res->get_error_message() ) );
		return $res;
	}
	update_post_meta( $id, 'dinekit_order_payment', 'paid' );
	log_event( $id, __( 'Card captured — payment taken', 'dinekit' ) );
	ledger_card( $id, 'payment', $pi, $res );
	return true;
}

/**
 * Write a card payment or refund to the payment ledger from a Stripe response.
 * The amount and currency come from Stripe's own object when it has them (what
 * the card was actually charged or refunded), else from the order.
 *
 * @param int                 $id       Order id.
 * @param string              $kind     'payment' or 'refund'.
 * @param string              $pi       PaymentIntent id the money belongs to.
 * @param mixed               $obj      Stripe PaymentIntent or Refund object (array), if any.
 * @param float               $fallback Amount to use when Stripe's object has none (0 = grand total).
 * @param string              $reason   Why (refunds).
 * @param array<string,mixed> $extra    Extra record fields (a refund's tax and lines).
 * @return void
 */
function ledger_card( $id, $kind, $pi, $obj, $fallback = 0.0, $reason = '', $extra = array() ) {
	require_once DINEKIT_DIR . 'includes/ledger.php';
	require_once DINEKIT_DIR . 'includes/payments.php';
	$obj      = is_array( $obj ) ? $obj : array();
	$currency = (string) ( $obj['currency'] ?? '' );
	if ( 'refund' === $kind && isset( $obj['amount'] ) ) {
		$units = (int) $obj['amount'];
	} elseif ( isset( $obj['amount_received'] ) && (int) $obj['amount_received'] > 0 ) {
		$units = (int) $obj['amount_received'];
	} else {
		$units = null;
	}
	if ( null !== $units && '' !== $currency ) {
		$amount = \DineKit\Payments\display_amount( $units, $currency );
	} else {
		$amount = $fallback > 0 ? $fallback : grand_total( $id );
	}
	$is_refund = 'refund' === $kind;
	\DineKit\Ledger\record(
		array(
			'order'        => $id,
			'kind'         => $kind,
			'method'       => 'card',
			'amount'       => $amount,
			'via'          => 'online',
			'currency'     => $currency,
			// A refund's own ID when Stripe gave one; a payment is keyed by its intent.
			'provider_ref' => $is_refund ? (string) ( $obj['id'] ?? '' ) : $pi,
			'links_to'     => $is_refund ? \DineKit\Ledger\payment_for( $id, $pi ) : 0,
			'reason'       => $reason,
			'tax'          => $extra['tax'] ?? null,
			'lines'        => $extra['lines'] ?? null,
			'reason_code'  => $extra['reason_code'] ?? '',
			'note'         => $extra['note'] ?? '',
		)
	);
}

/**
 * Write a refund of an in-person payment (no card processor) to the ledger. The
 * method is the one the bill was paid with, cash if it can't be told.
 *
 * @param int    $id     Order id.
 * @param float  $amount Amount refunded.
 * @param string $reason Why.
 * @param array<string,mixed> $extra Extra record fields (the refund's tax and lines).
 * @return void
 */
function ledger_manual_refund( $id, $amount, $reason = '', $extra = array() ) {
	if ( $amount <= 0 ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/ledger.php';
	// The payments still standing, with any method change applied: a removed
	// payment can't be refunded, and "voucher, corrected to cash" was cash.
	$standing = array();
	foreach ( \DineKit\Ledger\for_order( $id ) as $r ) {
		if ( 'payment' === $r['kind'] && $r['received'] ) {
			$standing[ $r['id'] ] = $r['method'];
		} elseif ( 'void' === $r['kind'] ) {
			unset( $standing[ $r['links_to'] ] );
		} elseif ( 'correction' === $r['kind'] && isset( $standing[ $r['links_to'] ] ) ) {
			$standing[ $r['links_to'] ] = $r['to_method'];
		}
	}
	$method   = $standing ? (string) end( $standing ) : 'cash';
	$links_to = $standing ? (int) key( $standing ) : 0;
	\DineKit\Ledger\record(
		array(
			'order'       => $id,
			'kind'        => 'refund',
			'method'      => $method,
			'amount'      => $amount,
			'via'         => 'manager',
			'links_to'    => $links_to,
			'reason'      => $reason,
			'tax'         => $extra['tax'] ?? null,
			'lines'       => $extra['lines'] ?? null,
			'reason_code' => $extra['reason_code'] ?? '',
			'note'        => $extra['note'] ?? '',
		)
	);
}

/**
 * On reject/cancel: release the hold if the card was only authorized (customer
 * never charged), or refund if it was already captured. Flags that the customer
 * should be notified of a refund.
 *
 * @param int                  $id  Order id.
 * @param array<string,string> $why Optional refund reason (reason_code, note) for the ledger.
 * @return void
 */
function release_or_refund( $id, $why = array() ) {
	$pi  = (string) get_post_meta( $id, 'dinekit_order_pi', true );
	$pay = (string) get_post_meta( $id, 'dinekit_order_payment', true );
	if ( '' === $pi ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/payments.php';

	if ( 'authorized' === $pay || 'pending' === $pay ) {
		$res = \DineKit\Payments\stripe_post( 'payment_intents/' . rawurlencode( $pi ) . '/cancel', array() );
		if ( ! is_wp_error( $res ) ) {
			update_post_meta( $id, 'dinekit_order_payment', 'released' );
			log_event( $id, __( 'Hold released — customer was not charged', 'dinekit' ) );
		} else {
			log_event( $id, sprintf( /* translators: %s: error message. */ __( 'Hold release failed: %s', 'dinekit' ), $res->get_error_message() ) );
		}
		return;
	}

	// 'part_refunded': some lines went back already; refund what is left.
	if ( 'paid' === $pay || 'part_refunded' === $pay ) {
		$res = \DineKit\Payments\stripe_post( 'refunds', array( 'payment_intent' => $pi ) );
		if ( ! is_wp_error( $res ) ) {
			update_post_meta( $id, 'dinekit_order_payment', 'refunded' );
			update_post_meta( $id, 'dinekit_order_refund_due', 0 );
			log_event( $id, __( 'Refunded — please let the customer know', 'dinekit' ) );
			// Stripe refunds what is left on the intent; mirror that figure.
			ledger_card( $id, 'refund', $pi, $res, max( 0, grand_total( $id ) - (float) get_post_meta( $id, 'dinekit_order_refunded', true ) ), '', array_merge( namespace\full_refund_extra( $id ), (array) $why ) );
		} else {
			update_post_meta( $id, 'dinekit_order_refund_due', 1 );
			log_event( $id, sprintf( /* translators: %s: error message. */ __( 'Refund failed (needs manual action): %s', 'dinekit' ), $res->get_error_message() ) );
		}
	}
}

/**
 * Partial refund: refund only the selected line items (e.g. one dish sent back),
 * not the whole order. The amount is recomputed server-side from those lines'
 * totals — never trusted from the client — the lines are marked refunded so they
 * can't be refunded twice, and the payment lands on 'part_refunded' (or
 * 'refunded' once every line has been). Card → a partial Stripe refund; cash /
 * no-PI → recorded for the books.
 *
 * @param int    $id          Order id.
 * @param int[]  $indexes     Line indexes to refund.
 * @param string $reason_code Optional reason key (see adjustment_reasons()).
 * @param string $note        Optional note typed by staff.
 * @return float|\WP_Error The amount refunded (0 if nothing eligible).
 */
function refund_lines( $id, $indexes, $reason_code = '', $note = '' ) {
	$items = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
	if ( ! is_array( $items ) ) {
		return 0.0;
	}
	$amount = 0.0;
	$labels = array();
	$lines  = array();
	$picked = array();
	$comps  = namespace\comp_lines( $id );
	foreach ( array_unique( array_map( 'intval', (array) $indexes ) ) as $i ) {
		// A complimentary item was never paid for, so there is nothing to give back.
		if ( isset( $items[ $i ] ) && empty( $items[ $i ]['refunded'] ) && ! isset( $comps[ (string) ( $items[ $i ]['uid'] ?? '' ) ] ) ) {
			$amount  += (float) ( $items[ $i ]['lineTotal'] ?? 0 );
			$lines[]  = $items[ $i ];
			$picked[] = $i;
			$labels[] = ( $items[ $i ]['qty'] ?? 1 ) . '× ' . ( $items[ $i ]['title'] ?? __( 'item', 'dinekit' ) );
		}
	}
	// When tax was added on top, the guest paid it on these lines too.
	require_once DINEKIT_DIR . 'includes/tax.php';
	$amount = $amount + \DineKit\Tax\lines_added( $id, $lines );
	// A discount on the bill was shared across what was charged, so these
	// lines give back the price the guest really paid for them.
	$amount = round( $amount * ( 1 - \DineKit\Tax\discount_fraction( $id ) ), 2 );
	if ( $amount <= 0 ) {
		return 0.0;
	}

	$pi   = (string) get_post_meta( $id, 'dinekit_order_pi', true );
	$pay  = (string) get_post_meta( $id, 'dinekit_order_payment', true );
	$res  = null;
	$why  = implode( ', ', $labels );
	$keys = array();
	foreach ( $picked as $i ) {
		$keys[] = isset( $items[ $i ]['uid'] ) ? (string) $items[ $i ]['uid'] : 'i' . $i;
	}
	sort( $keys );
	// A second partial refund finds the order already 'part_refunded' — the card
	// must still be refunded, not just noted.
	$card = '' !== $pi && in_array( $pay, array( 'paid', 'part_refunded' ), true );
	if ( $card ) {
		// The card is refunded FIRST. Nothing on the order changes unless Stripe
		// confirms, so a refused refund leaves the lines refundable and the tax
		// and totals untouched. The idempotency key makes a retry after a lost
		// reply return the same refund rather than make a second one.
		require_once DINEKIT_DIR . 'includes/payments.php';
		$cur = \DineKit\Payments\charge_currency();
		$res = \DineKit\Payments\stripe_post(
			'refunds',
			array(
				'payment_intent' => $pi,
				'amount'         => is_wp_error( $cur ) ? (int) round( $amount * 100 ) : \DineKit\Payments\minor_units( $amount, $cur ),
			),
			'dinekit-refund-' . $id . '-' . md5( implode( ',', $keys ) . '|' . number_format( $amount, 2, '.', '' ) )
		);
		if ( is_wp_error( $res ) ) {
			log_event( $id, sprintf( /* translators: %s: error message. */ __( 'Refund not made: Stripe declined it (%s). Nothing was changed; you can try again.', 'dinekit' ), $res->get_error_message() ) );
			return new \WP_Error( 'dinekit_refund_declined', sprintf( /* translators: %s: error message. */ __( 'Stripe did not make the refund: %s. Nothing was changed on the order, so you can try again.', 'dinekit' ), $res->get_error_message() ), array( 'status' => 402 ) );
		}
	}

	// The money has gone back (or there was no card): now record it.
	namespace\snapshot_sale_tax( $id );
	$before = \DineKit\Tax\summary( $id );
	foreach ( $picked as $i ) {
		$items[ $i ]['refunded'] = true;
	}
	update_post_meta( $id, 'dinekit_order_items', wp_slash( wp_json_encode( $items ) ) );
	$after    = \DineKit\Tax\summary( $id );
	$refunded = round( (float) get_post_meta( $id, 'dinekit_order_refunded', true ) + $amount, 2 );
	update_post_meta( $id, 'dinekit_order_refunded', $refunded );

	$all_refunded = true;
	foreach ( $items as $li ) {
		if ( empty( $li['refunded'] ) ) {
			$all_refunded = false;
			break;
		}
	}
	update_post_meta( $id, 'dinekit_order_payment', $all_refunded ? 'refunded' : 'part_refunded' );
	$extra     = array(
		'tax'         => namespace\tax_change( $before, $after ),
		'lines'       => namespace\refund_line_refs( $items, $picked ),
		'reason_code' => namespace\clean_reason( $reason_code ),
		'note'        => sanitize_text_field( (string) $note ),
	);
	$why_staff = namespace\reason_phrase( $extra['reason_code'], $extra['note'] );
	if ( '' !== $why_staff ) {
		$labels[] = $why_staff;
	}
	if ( $card ) {
		ledger_card( $id, 'refund', $pi, $res, $amount, $why, $extra );
	} else {
		ledger_manual_refund( $id, $amount, $why, $extra );
	}
	log_event(
		$id,
		sprintf(
			/* translators: 1: amount, 2: item list. */
			__( 'Refunded %1$s (%2$s)', 'dinekit' ),
			number_format( $amount, 2 ),
			implode( ', ', $labels )
		)
	);
	return $amount;
}

/**
 * The tax a refund reverses, by rate: the summary before it minus the summary
 * after it (positive amounts). Null when the order carries no tax.
 *
 * @param array<string,mixed>|null $before Tax summary before the refund.
 * @param array<string,mixed>|null $after  Tax summary after it (null = nothing left).
 * @return array<string,mixed>|null
 */
function tax_change( $before, $after ) {
	if ( ! $before ) {
		return null;
	}
	$left = array();
	foreach ( $after ? $after['rows'] : array() as $r ) {
		$left[ $r['id'] ] = $r;
	}
	$rows   = array();
	$totals = array(
		'gross' => 0.0,
		'net'   => 0.0,
		'tax'   => 0.0,
	);
	foreach ( $before['rows'] as $r ) {
		$a   = $left[ $r['id'] ] ?? null;
		$row = array(
			'id'   => $r['id'],
			'name' => $r['name'],
			'rate' => $r['rate'],
		);
		$any = false;
		foreach ( array( 'gross', 'net', 'tax' ) as $k ) {
			$v             = round( (float) $r[ $k ] - ( $a ? (float) $a[ $k ] : 0 ), 2 );
			$row[ $k ]     = number_format( $v, 2, '.', '' );
			$any           = $any || 0.0 !== $v;
			$totals[ $k ] += $v;
		}
		if ( $any ) {
			$rows[] = $row;
		}
	}
	return array(
		'rows'      => $rows,
		'exclusive' => ! empty( $before['exclusive'] ),
		'gross'     => number_format( $totals['gross'], 2, '.', '' ),
		'net'       => number_format( $totals['net'], 2, '.', '' ),
		'tax'       => number_format( $totals['tax'], 2, '.', '' ),
	);
}

/**
 * The tax and lines for a refund of everything still standing on an order.
 *
 * @param int $id Order id.
 * @return array<string,mixed>
 */
function full_refund_extra( $id ) {
	require_once DINEKIT_DIR . 'includes/tax.php';
	namespace\snapshot_sale_tax( $id );
	$items  = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
	$items  = is_array( $items ) ? $items : array();
	$picked = array();
	foreach ( $items as $i => $li ) {
		if ( empty( $li['refunded'] ) ) {
			$picked[] = (int) $i;
		}
	}
	return array(
		'tax'   => namespace\tax_change( \DineKit\Tax\summary( $id ), null ),
		'lines' => namespace\refund_line_refs( $items, $picked ),
	);
}

/**
 * Short references to the order lines a refund covers.
 *
 * @param array<int,array<string,mixed>> $items  Order lines.
 * @param int[]                          $picked Line indexes.
 * @return array<int,array<string,mixed>>
 */
function refund_line_refs( $items, $picked ) {
	$out = array();
	foreach ( $picked as $i ) {
		if ( ! isset( $items[ $i ] ) ) {
			continue;
		}
		$out[] = array(
			'index'      => (int) $i,
			'uid'        => (string) ( $items[ $i ]['uid'] ?? '' ),
			'title'      => (string) ( $items[ $i ]['title'] ?? '' ),
			'qty'        => (int) ( $items[ $i ]['qty'] ?? 1 ),
			'line_total' => number_format( (float) ( $items[ $i ]['lineTotal'] ?? 0 ), 2, '.', '' ),
		);
	}
	return $out;
}

/**
 * Keep a permanent copy of the original sale's tax, the first time an order is
 * paid in full or refunded: tax by rate (with food, charges and discount share),
 * the lines sold and the charges. Never changed afterwards, so later refunds
 * can't rewrite it. Orders paid before this existed get it rebuilt from their
 * stored lines (refunded ones included) the first time it is needed.
 *
 * @param int $order_id Order id.
 * @return void
 */
function snapshot_sale_tax( $order_id ) {
	if ( '' !== (string) get_post_meta( $order_id, 'dinekit_order_tax_sale', true ) ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/tax.php';
	$sum = \DineKit\Tax\summary( $order_id, true );
	if ( ! $sum ) {
		return;
	}
	$items = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_items', true ), true );
	$lines = array();
	foreach ( is_array( $items ) ? $items : array() as $i => $li ) {
		$lines[] = array(
			'index'      => (int) $i,
			'uid'        => (string) ( $li['uid'] ?? '' ),
			'title'      => (string) ( $li['title'] ?? '' ),
			'qty'        => (int) ( $li['qty'] ?? 1 ),
			'line_total' => number_format( (float) ( $li['lineTotal'] ?? 0 ), 2, '.', '' ),
			'tax'        => isset( $li['tax'] ) && is_array( $li['tax'] ) ? $li['tax'] : array(),
		);
	}
	$snap = array(
		'taken_at'  => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'summary'   => $sum,
		'lines'     => $lines,
		'food'      => number_format( (float) get_post_meta( $order_id, 'dinekit_order_total', true ), 2, '.', '' ),
		'service'   => number_format( (float) get_post_meta( $order_id, 'dinekit_order_service', true ), 2, '.', '' ),
		'discount'  => number_format( (float) get_post_meta( $order_id, 'dinekit_order_discount', true ), 2, '.', '' ),
		'tip'       => number_format( (float) get_post_meta( $order_id, 'dinekit_order_tip', true ), 2, '.', '' ),
		'tax_added' => number_format( ! empty( $sum['exclusive'] ) ? (float) $sum['tax'] : 0, 2, '.', '' ),
	);
	// add_post_meta( unique ) can't overwrite: the first copy is the copy.
	add_post_meta( $order_id, 'dinekit_order_tax_sale', wp_slash( wp_json_encode( $snap ) ), true );
}

/**
 * Record an email send attempt against an order (so failures are visible in the
 * admin rather than lost).
 *
 * @param int    $id   Order id.
 * @param string $to   Recipient.
 * @param string $type What was sent (e.g. 'confirmation', 'kitchen').
 * @param bool   $ok   Whether wp_mail reported success.
 * @return void
 */
function log_email( $id, $to, $type, $ok ) {
	$log = json_decode( (string) get_post_meta( $id, 'dinekit_order_email_log', true ), true );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	$log[] = array(
		't'    => current_time( 'c' ),
		'to'   => (string) $to,
		'type' => (string) $type,
		'ok'   => $ok ? 1 : 0,
	);
	if ( count( $log ) > 50 ) {
		$log = array_slice( $log, -50 );
	}
	update_post_meta( $id, 'dinekit_order_email_log', wp_slash( wp_json_encode( $log ) ) );
}

/**
 * The next sequential order number.
 *
 * @return int
 */
function next_number() {
	global $wpdb;

	// Make sure the row exists (first ever order), then increment it in ONE
	// statement. A read-then-write here handed two simultaneous first orders
	// at a table the same number. LAST_INSERT_ID(expr) hands this connection
	// back the value it just wrote, so no second read can see another
	// request's increment.
	if ( false === get_option( COUNTER ) ) {
		add_option( COUNTER, 1000, '', 'no' );
	}
	$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = LAST_INSERT_ID( CAST( option_value AS UNSIGNED ) + 1 ) WHERE option_name = %s", COUNTER ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$n    = $done ? (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $n < 1 ) {
		// Some other database: fall back to the old read-modify-write.
		$n = (int) get_option( COUNTER, 1000 ) + 1;
		update_option( COUNTER, $n );
		return $n;
	}
	// Keep WordPress's option cache honest for the rest of this request.
	wp_cache_delete( COUNTER, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	return $n;
}

/**
 * Hold a database-level named lock for one table so concurrent "first round"
 * requests find-or-create its tab one at a time. Without this two guests at a
 * fresh table who send together each see "no open tab" and each open one —
 * two bills for one table. MySQL/MariaDB only; elsewhere it is a no-op.
 *
 * @param int $table_id Table post id.
 * @return void
 */
function lock_table( $table_id ) {
	global $wpdb;
	$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', 'dinekit_table_' . (int) $table_id, 5 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Release the lock taken by lock_table().
 *
 * @param int $table_id Table post id.
 * @return void
 */
function unlock_table( $table_id ) {
	global $wpdb;
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', 'dinekit_table_' . (int) $table_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}

/**
 * Normalise a client-supplied line uid, or mint one when absent/invalid.
 *
 * @param string $uid Raw uid.
 * @return string
 */
function line_uid( $uid ) {
	$uid = substr( preg_replace( '/[^A-Za-z0-9_-]/', '', $uid ), 0, 48 );
	return '' !== $uid ? $uid : 'l' . wp_generate_password( 12, false );
}

/**
 * Recompute order lines from stored item/modifier data — the authoritative
 * price. Never trusts client-supplied prices.
 *
 * Each incoming line: { itemId, qty, priceIndex, choices:{gi:[oi]}, removed:{gi:[oi]} }.
 *
 * @param array<int,array<string,mixed>> $lines Raw client lines.
 * @return array{items:array<int,array<string,mixed>>,total:float}
 */
function recompute( $lines ) {
	$items   = array();
	$total   = 0.0;
	$invalid = array();

	foreach ( (array) $lines as $line ) {
		$item_id = isset( $line['itemId'] ) ? (int) $line['itemId'] : 0;
		$post    = get_post( $item_id );
		if ( ! $post || 'dinekit_menu_item' !== $post->post_type || 'publish' !== $post->post_status ) {
			continue;
		}
		// 86'd items can't be ordered by anyone (public, POS, or table QR).
		if ( 'out' === (string) get_post_meta( $item_id, 'dinekit_stock', true ) ) {
			continue;
		}
		// Nor can archived ones — the id may still be sitting in a stale cart.
		require_once DINEKIT_DIR . 'includes/items.php';
		if ( \DineKit\Items\is_archived( $item_id ) ) {
			continue;
		}
		$qty = max( 1, min( 20, isset( $line['qty'] ) ? (int) $line['qty'] : 1 ) );

		$prices = get_post_meta( $item_id, 'dinekit_prices', true );
		$prices = is_array( $prices ) ? $prices : array();
		$pidx   = isset( $line['priceIndex'] ) ? (int) $line['priceIndex'] : 0;
		$row    = $prices[ $pidx ] ?? ( $prices[0] ?? array() );
		$unit   = isset( $row['amount'] ) ? \DineKit\Meta\price_number( $row['amount'] ) : 0.0;
		$plabel = isset( $row['label'] ) ? (string) $row['label'] : '';

		$mods    = \DineKit\Meta\resolved_modifiers( $item_id );
		$chosen  = array();
		$removed = array();
		$picked  = array();
		$parts   = array();
		$base    = $unit;

		if ( isset( $line['choices'] ) && is_array( $line['choices'] ) ) {
			foreach ( $line['choices'] as $gi => $opt_idxs ) {
				$gi = (int) $gi;
				if ( ! isset( $mods[ $gi ] ) || 'choose' !== $mods[ $gi ]['type'] ) {
					continue;
				}
				// Each option counts once: [1,1,1] must not charge an extra three times.
				foreach ( array_unique( array_map( 'intval', (array) $opt_idxs ) ) as $oi ) {
					$opt = $mods[ $gi ]['options'][ $oi ] ?? null;
					if ( $opt ) {
						$picked[ $gi ] = ( $picked[ $gi ] ?? 0 ) + 1;

						$unit    += \DineKit\Meta\price_number( $opt['price'] );
						$parts[]  = array(
							'price' => \DineKit\Meta\price_number( $opt['price'] ),
							'tax'   => (string) ( $opt['tax'] ?? '' ) !== '' ? (string) $opt['tax'] : (string) ( $mods[ $gi ]['tax'] ?? '' ),
						);
						$chosen[] = array(
							'group' => $mods[ $gi ]['name'],
							'label' => $opt['label'],
							'price' => \DineKit\Meta\price_number( $opt['price'] ),
						);
					}
				}
			}
		}
		if ( isset( $line['removed'] ) && is_array( $line['removed'] ) ) {
			foreach ( $line['removed'] as $gi => $opt_idxs ) {
				$gi = (int) $gi;
				if ( ! isset( $mods[ $gi ] ) || 'remove' !== $mods[ $gi ]['type'] ) {
					continue;
				}
				foreach ( array_unique( array_map( 'intval', (array) $opt_idxs ) ) as $oi ) {
					$opt = $mods[ $gi ]['options'][ $oi ] ?? null;
					if ( $opt ) {
						$removed[] = $opt['label'];
					}
				}
			}
		}

		// The same rules the order pages and the till enforce: a required group
		// needs its minimum, and no group may go over its maximum. Checked here
		// too so a request sent straight to the REST API can't skip them.
		foreach ( $mods as $gi => $group ) {
			if ( 'choose' !== ( $group['type'] ?? '' ) ) {
				continue;
			}
			$n_opts = count( (array) ( $group['options'] ?? array() ) );
			$need   = min( (int) ( $group['min'] ?? 0 ), $n_opts );
			$cap    = (int) ( $group['max'] ?? 0 );
			$got    = $picked[ $gi ] ?? 0;
			if ( $got < $need || ( $cap > 0 && $got > $cap ) ) {
				$invalid[] = array(
					'itemId' => $item_id,
					'title'  => $post->post_title,
					'group'  => (string) ( $group['name'] ?? '' ),
					'min'    => $need,
					'max'    => $cap,
					'got'    => $got,
				);
			}
		}

		$line_total = round( $unit * $qty, 2 );
		$total     += $line_total;
		$items[]    = array(
			'itemId'     => $item_id,
			'title'      => $post->post_title,
			'qty'        => $qty,
			'priceLabel' => $plabel,
			'unit'       => round( $unit, 2 ),
			'lineTotal'  => $line_total,
			'chosen'     => $chosen,
			'removed'    => $removed,
			'station'    => 'bar' === get_post_meta( $item_id, 'dinekit_station', true ) ? 'bar' : 'kitchen',
			// POS per-line metadata (no effect on price); carried through so tabs
			// keep seat/course and which round has been fired to the kitchen.
			'seat'       => isset( $line['seat'] ) ? (int) $line['seat'] : 0,
			'course'     => isset( $line['course'] ) ? sanitize_text_field( (string) $line['course'] ) : '',
			'fired'      => ! empty( $line['fired'] ),
			// Stable line id: void/edit actions target this, not an index that a
			// second tablet's mid-outage edit could shift. Client-supplied so an
			// offline-queued void refers to the same id its queued add created.
			'uid'        => line_uid( isset( $line['uid'] ) ? (string) $line['uid'] : '' ),
		);
		// The tax inside this line, fixed at the moment it was sold. Only when the
		// restaurant has set up tax rates; otherwise the line is unchanged.
		require_once DINEKIT_DIR . 'includes/tax.php';
		$split = \DineKit\Tax\line_split( $item_id, $base, $parts );
		if ( $split ) {
			$items[ count( $items ) - 1 ]['tax'] = $split;
		}
	}

	return array(
		'items'   => $items,
		'total'   => round( $total, 2 ),
		'invalid' => $invalid,
	);
}

/**
 * The error every order route returns when recompute() found a dish whose
 * options break the group's minimum or maximum. Null when all lines are fine.
 *
 * @param array<string,mixed> $computed recompute() result.
 * @return \WP_Error|null
 */
function options_error( $computed ) {
	if ( empty( $computed['invalid'] ) ) {
		return null;
	}
	$bad = $computed['invalid'][0];
	if ( $bad['got'] < $bad['min'] ) {
		/* translators: 1: dish name, 2: option group name, 3: how many must be chosen. */
		$msg = sprintf( _n( '%1$s: please choose %3$d option from %2$s.', '%1$s: please choose at least %3$d options from %2$s.', $bad['min'], 'dinekit' ), $bad['title'], $bad['group'], $bad['min'] );
	} else {
		/* translators: 1: dish name, 2: option group name, 3: the most that can be chosen. */
		$msg = sprintf( _n( '%1$s: only %3$d option can be chosen from %2$s.', '%1$s: no more than %3$d options can be chosen from %2$s.', $bad['max'], 'dinekit' ), $bad['title'], $bad['group'], $bad['max'] );
	}
	return new \WP_Error(
		'dinekit_order_options',
		$msg,
		array(
			'status'  => 400,
			'invalid' => $computed['invalid'],
		)
	);
}

/**
 * The steps a venue can round cash payments to (0 = no rounding).
 *
 * @return float[]
 */
function cash_rounding_steps() {
	return array( 0.0, 0.05, 0.1, 0.5, 1.0, 5.0, 10.0 );
}

/**
 * The step cash payments are rounded to, in the venue's currency (0 = off).
 * Cash only: card, voucher and online payments are never rounded.
 *
 * @return float
 */
function cash_rounding_step() {
	$step = round( (float) ( namespace\get_settings()['cash_rounding'] ?? 0 ), 2 );
	/**
	 * Filter the step cash payments are rounded to (0 = no rounding).
	 *
	 * @param float $step Step in the venue's currency, e.g. 1.0 or 0.05.
	 */
	$step = (float) apply_filters( 'dinekit_cash_rounding_step', $step );
	return $step > 0 ? round( $step, 2 ) : 0.0;
}

/**
 * A cash amount rounded to the venue's cash step (halves round up). Returned
 * unchanged when rounding is off.
 *
 * @param float $amount Amount due in cash.
 * @return float
 */
function round_cash( $amount ) {
	$amount = round( (float) $amount, 2 );
	$step   = namespace\cash_rounding_step();
	if ( $step <= 0 ) {
		return $amount;
	}
	// Work in whole cents so 0.05 steps never pick up float noise.
	$cents = (int) round( $amount * 100 );
	$unit  = max( 1, (int) round( $step * 100 ) );
	return round( ( floor( ( $cents + $unit / 2 ) / $unit ) * $unit ) / 100, 2 );
}

/**
 * The cash rounding on an order: the total of each cash payment's rounding
 * difference (cash received minus the amount it settled). Positive when
 * rounding went up, negative when it went down, 0 when there is none.
 *
 * @param int $order_id Order id.
 * @return float
 */
function cash_rounding_total( $order_id ) {
	$tenders = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_tenders', true ), true );
	$sum     = 0.0;
	foreach ( is_array( $tenders ) ? $tenders : array() as $t ) {
		$sum += (float) ( $t['rounding'] ?? 0 );
	}
	return round( $sum, 2 );
}

/**
 * Grand total of an order = food subtotal + service + tip − discount, plus
 * the tax when this order's prices are before tax, plus any cash rounding.
 *
 * @param int $order_id Order id.
 * @return float
 */
function grand_total( $order_id ) {
	require_once DINEKIT_DIR . 'includes/tax.php';
	return round(
		(float) get_post_meta( $order_id, 'dinekit_order_total', true )
		+ (float) get_post_meta( $order_id, 'dinekit_order_service', true )
		+ (float) get_post_meta( $order_id, 'dinekit_order_tip', true )
		- (float) get_post_meta( $order_id, 'dinekit_order_discount', true )
		+ \DineKit\Tax\added( $order_id ) // Tax on top (0 when prices include it).
		+ namespace\cash_rounding_total( $order_id ),
		2
	);
}

/**
 * Record a payment (tender) against an order and auto-close the tab once the
 * balance is covered. Shared by the POS tender action and the pay-by-QR webhook.
 *
 * @param int    $order_id Order id.
 * @param string $type     Tender type (cash|card|voucher|comp|account).
 * @param float  $amount   Amount.
 * @param string $via      Optional channel note (e.g. 'qr').
 * @param string $ref      Stable reference (offline queue ref or card processor ID); a repeat is ignored.
 * @param string    $taken_at      UTC Y-m-d H:i:s when the money was really taken ('' = now).
 * @param bool|null $already_taken True when the money has already changed hands (card
 *                                 confirmed by Stripe, cash taken offline): it is then
 *                                 always kept, even if its payment record must wait.
 *                                 Null = work it out (pay-by-QR / card webhook).
 * @param float     $rounding      Cash rounding on this payment: the cash received minus
 *                                 the amount it settles (0 = none). $amount is always the
 *                                 money actually received.
 * @return true|\WP_Error
 */
function add_tender( $order_id, $type, $amount, $via = '', $ref = '', $taken_at = '', $already_taken = null, $rounding = 0.0, $extra = array() ) {
	$amount   = round( (float) $amount, 2 );
	$rounding = round( (float) $rounding, 2 );
	// A small balance can round down to no cash at all: that still settles it.
	if ( $amount < 0 || ( $amount <= 0 && 0.0 === $rounding ) ) {
		return true;
	}
	// Card payments arrive here after Stripe has taken the money.
	$already_taken = null === $already_taken ? ( 'qr' === $via ) : (bool) $already_taken;
	// A payment already under way when this bill was merged (a card reader, an open
	// pay link) belongs to the bill that now holds its food.
	$merged_into = (int) get_post_meta( $order_id, 'dinekit_order_merged_into', true );
	if ( $merged_into ) {
		return namespace\add_tender( $merged_into, $type, $amount, $via, $ref, $taken_at, $already_taken, $rounding, $extra );
	}
	$tenders = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_tenders', true ), true );
	$tenders = is_array( $tenders ) ? $tenders : array();
	// Idempotency: a cash tender queued offline carries a stable ref. If a tender
	// with that ref is already recorded (queue replayed), do nothing — never
	// record a payment twice or settle the tab a second time.
	if ( '' !== $ref ) {
		foreach ( $tenders as $t ) {
			if ( isset( $t['ref'] ) && $t['ref'] === $ref ) {
				return true;
			}
		}
	}
	$tender = array(
		'type'   => $type,
		'amount' => $amount,
		't'      => current_time( 'c' ),
	);
	if ( '' !== $via ) {
		$tender['via'] = $via;
	}
	if ( '' !== $ref ) {
		$tender['ref'] = $ref;
	}
	if ( 0.0 !== $rounding ) {
		$tender['rounding'] = $rounding;
	}
	// Paying separately: the dishes this payment covered (by line uid, so a
	// removed dish never shifts them) and the tip given with it.
	$paid_lines = namespace\clean_line_uids( $extra['lines'] ?? array() );
	if ( $paid_lines ) {
		$tender['lines'] = $paid_lines;
	}
	$tip_with = round( (float) ( $extra['tip'] ?? 0 ), 2 );
	if ( $tip_with > 0 ) {
		$tender['tip'] = $tip_with;
	}
	// The permanent ledger record; its ID rides on the tender so a later removal
	// or method change can point back at it.
	require_once DINEKIT_DIR . 'includes/ledger.php';
	$args = array(
		'order'        => $order_id,
		'kind'         => 'payment',
		'method'       => $type,
		'amount'       => $amount,
		'taken_at'     => $taken_at,
		'via'          => '' !== $via ? $via : 'pos',
		'ref'          => 'qr' === $via ? '' : $ref,
		'provider_ref' => 'qr' === $via ? $ref : '',
		'rounding'     => $rounding,
	);
	$pid  = \DineKit\Ledger\record( $args, false );
	if ( ! $pid ) {
		$pid = \DineKit\Ledger\record( $args, false ); // One retry: a passing database hiccup.
	}
	if ( $pid ) {
		$tender['pid'] = $pid;
	} elseif ( ! $already_taken ) {
		// Money not yet taken: refuse, so the payment record and the bill can
		// never disagree. Nothing has been saved; staff simply try again.
		return new \WP_Error( 'dinekit_ledger_failed', __( 'The payment could not be saved, so nothing was recorded. Please try again.', 'dinekit' ), array( 'status' => 503 ) );
	} else {
		// Money already taken (a card payment Stripe confirmed, or cash taken
		// offline): keep it on the bill no matter what, and write its payment
		// record as soon as the database lets us.
		$tender['ledger'] = array(
			'args' => array_merge( $args, array( 'taken_at' => '' !== $taken_at ? $taken_at : gmdate( 'Y-m-d H:i:s' ) ) ),
		);
		update_post_meta( $order_id, 'dinekit_order_ledger_missing', 1 );
		if ( ! wp_next_scheduled( 'dinekit_ledger_repair' ) ) {
			wp_schedule_single_event( time() + 300, 'dinekit_ledger_repair' );
		}
		log_event( $order_id, __( 'Payment saved. Its payment record could not be written yet; DineKit will retry automatically.', 'dinekit' ) );
	}
	$tenders[] = $tender;
	update_post_meta( $order_id, 'dinekit_order_tenders', wp_slash( wp_json_encode( $tenders ) ) );
	if ( $pid ) {
		\DineKit\Ledger\fire( $pid );
	}
	/* translators: 1: tender type, 2: amount. */
	log_event( $order_id, sprintf( __( 'Payment taken: %1$s %2$s', 'dinekit' ), tender_word( $type ), number_format( $amount, 2 ) ) );
	if ( 0.0 !== $rounding ) {
		/* translators: 1: amount before rounding, 2: cash amount after rounding. */
		log_event( $order_id, sprintf( __( 'Cash rounding: %1$s became %2$s', 'dinekit' ), number_format( $amount - $rounding, 2 ), number_format( $amount, 2 ) ) );
	}

	$paid = 0.0;
	foreach ( $tenders as $t ) {
		$paid += (float) $t['amount'];
	}
	if ( round( $paid - grand_total( $order_id ), 2 ) >= 0 ) {
		update_post_meta( $order_id, 'dinekit_order_payment', 'paid' );
		namespace\snapshot_sale_tax( $order_id );
		$channel = (string) get_post_meta( $order_id, 'dinekit_order_channel', true );
		$status  = (string) get_post_meta( $order_id, 'dinekit_order_status', true );
		// A counter order paid before anyone pressed Send still has to be cooked:
		// taking the money sends whatever is left, so paid food is never stranded.
		if ( 'takeaway' === $channel && in_array( $status, array( 'open', 'sent' ), true ) ) {
			namespace\fire_unfired( $order_id );
		}
		$items  = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_items', true ), true );
		$unsent = namespace\unsent_dine_in_lines( $order_id );
		// Award loyalty points to any member on the tab.
		$member = (int) get_post_meta( $order_id, 'dinekit_order_member', true );
		if ( $member ) {
			require_once DINEKIT_DIR . 'includes/loyalty.php';
			\DineKit\Loyalty\award( $order_id, $member );
		}
		// Tabs and sent counter orders close here; the Kitchen Display follows each
		// line's own stage, so the food stays on the board until the kitchen is done.
		// Other orders (online, phone) are driven through the kitchen by their status,
		// so payment must leave that status alone. A dine-in tab with dishes still
		// unsent stays open (paid) until they are sent: see the 'fire' action.
		if ( $unsent ) {
			/* translators: %d: number of dishes. */
			log_event( $order_id, sprintf( _n( 'Paid in full. %d dish still has to be sent to the kitchen before the table closes.', 'Paid in full. %d dishes still have to be sent to the kitchen before the table closes.', $unsent, 'dinekit' ), $unsent ) );
		} elseif ( 'dine_in' === $channel || namespace\has_fired_lines( $items ) ) {
			namespace\close_settled_tab( $order_id );
		} else {
			log_event( $order_id, __( 'Paid in full', 'dinekit' ) );
			flag_table_for_bussing( $order_id );
			complete_linked_booking( $order_id );
		}
	}
	return true;
}

/**
 * Write the payment records that could not be saved when the money was taken
 * (see add_tender()). Runs from WP-Cron until every one is written.
 *
 * @return int How many records were written.
 */
function repair_ledger() {
	require_once DINEKIT_DIR . 'includes/ledger.php';
	$orders  = get_posts(
		array(
			'post_type'   => 'dinekit_order',
			'post_status' => 'any',
			'numberposts' => 50,
			'fields'      => 'ids',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_key'    => 'dinekit_order_ledger_missing',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'meta_value'  => '1',
		)
	);
	$written = 0;
	$left    = false;
	foreach ( $orders as $order_id ) {
		$tenders = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_tenders', true ), true );
		$tenders = is_array( $tenders ) ? $tenders : array();
		$fire    = array();
		$missing = false;
		foreach ( $tenders as &$t ) {
			if ( empty( $t['ledger']['args'] ) || ! empty( $t['pid'] ) ) {
				continue;
			}
			$pid = \DineKit\Ledger\record( (array) $t['ledger']['args'], false );
			if ( $pid ) {
				$t['pid'] = $pid;
				unset( $t['ledger'] );
				$fire[] = $pid;
				++$written;
			} else {
				$missing = true;
			}
		}
		unset( $t );
		update_post_meta( $order_id, 'dinekit_order_tenders', wp_slash( wp_json_encode( $tenders ) ) );
		foreach ( $fire as $pid ) {
			\DineKit\Ledger\fire( $pid );
		}
		if ( $fire ) {
			log_event( $order_id, __( 'Missing payment record written', 'dinekit' ) );
		}
		if ( $missing ) {
			$left = true;
		} else {
			delete_post_meta( $order_id, 'dinekit_order_ledger_missing' );
		}
	}
	if ( ( $left || count( $orders ) >= 50 ) && ! wp_next_scheduled( 'dinekit_ledger_repair' ) ) {
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'dinekit_ledger_repair' );
	}
	return $written;
}

/**
 * Does this order have any line that has been sent to the kitchen?
 *
 * @param mixed $items Decoded order lines.
 * @return bool
 */
function has_fired_lines( $items ) {
	foreach ( (array) $items as $li ) {
		if ( ! empty( $li['fired'] ) ) {
			return true;
		}
	}
	return false;
}

/**
 * How many dishes on a dine-in tab have not been sent to the kitchen yet
 * (refunded lines don't count). Always 0 for other kinds of order: counter
 * orders send themselves when paid, QR and online orders have their own flow.
 *
 * @param int $order_id Order id.
 * @return int
 */
function unsent_dine_in_lines( $order_id ) {
	if ( 'dine_in' !== (string) get_post_meta( $order_id, 'dinekit_order_channel', true ) ) {
		return 0;
	}
	$items = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_items', true ), true );
	$n     = 0;
	foreach ( is_array( $items ) ? $items : array() as $li ) {
		if ( empty( $li['fired'] ) && empty( $li['refunded'] ) ) {
			$n += max( 1, (int) ( $li['qty'] ?? 1 ) ); // "2 × Soup" is two dishes.
		}
	}
	return $n;
}

/**
 * Total of the payments recorded on an order.
 *
 * @param int $order_id Order id.
 * @return float
 */
function paid_so_far( $order_id ) {
	$tenders = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_tenders', true ), true );
	$paid    = 0.0;
	foreach ( is_array( $tenders ) ? $tenders : array() as $t ) {
		$paid += (float) ( $t['amount'] ?? 0 );
	}
	return round( $paid, 2 );
}

/**
 * Refuse the payment that would settle a dine-in tab while dishes are still
 * waiting to be sent to the kitchen. Part payments are fine. Used before staff
 * take money and before a card reader or pay-by-QR charge is started; money
 * that has already been taken is never refused (see add_tender()).
 *
 * @param int   $order_id Order id.
 * @param float $amount   The payment about to be taken (0 = closing with no payment).
 * @return true|\WP_Error
 */
function can_settle( $order_id, $amount = 0.0 ) {
	$unsent = namespace\unsent_dine_in_lines( $order_id );
	if ( ! $unsent ) {
		return true;
	}
	$after = namespace\paid_so_far( $order_id ) + round( (float) $amount, 2 );
	if ( $amount > 0 && round( $after - grand_total( $order_id ), 2 ) < 0 ) {
		return true; // A part payment leaves the tab open.
	}
	return new \WP_Error(
		'dinekit_unsent_items',
		sprintf(
			/* translators: %d: number of dishes. */
			_n(
				'%d dish on this bill has not been sent to the kitchen. Send it, or remove it if it is no longer wanted, then take the final payment.',
				'%d dishes on this bill have not been sent to the kitchen. Send them, or remove the ones no longer wanted, then take the final payment.',
				$unsent,
				'dinekit'
			),
			$unsent
		),
		array(
			'status' => 409,
			'unsent' => $unsent,
		)
	);
}

/**
 * Write one payment-ledger record, retrying once for a passing database
 * hiccup. The record's action is NOT fired: the caller fires it once the
 * bill itself has been saved.
 *
 * @param array<string,mixed> $args Record fields (see \DineKit\Ledger\record()).
 * @return int Record id, or 0 when it could not be written.
 */
function record_ledger( $args ) {
	require_once DINEKIT_DIR . 'includes/ledger.php';
	$pid = \DineKit\Ledger\record( $args, false );
	if ( ! $pid ) {
		$pid = \DineKit\Ledger\record( $args, false );
	}
	return (int) $pid;
}

/**
 * The error for a payment change whose ledger record could not be written.
 *
 * @return \WP_Error
 */
function ledger_change_failed() {
	return new \WP_Error( 'dinekit_ledger_failed', __( 'The change could not be saved to the payment records, so nothing was changed. Please try again.', 'dinekit' ), array( 'status' => 503 ) );
}

/**
 * Make sure a payment on the bill has its own ledger record before it is
 * changed or removed. A payment whose record is still waiting for
 * repair_ledger() gets it written now, so the correction or removal can
 * point at it.
 *
 * @param int                            $order_id Order id.
 * @param array<int,array<string,mixed>> $tenders  The bill's payments, by reference.
 * @param int                            $idx      Which payment.
 * @return int|false Record id; 0 for a payment taken before the ledger existed
 *                   (nothing to point at); false when the record could not be written.
 */
function ensure_tender_record( $order_id, &$tenders, $idx ) {
	if ( ! empty( $tenders[ $idx ]['pid'] ) ) {
		return (int) $tenders[ $idx ]['pid'];
	}
	if ( empty( $tenders[ $idx ]['ledger']['args'] ) ) {
		return 0;
	}
	$pid = namespace\record_ledger( (array) $tenders[ $idx ]['ledger']['args'] );
	if ( ! $pid ) {
		return false;
	}
	$tenders[ $idx ]['pid'] = $pid;
	unset( $tenders[ $idx ]['ledger'] );
	update_post_meta( $order_id, 'dinekit_order_tenders', wp_slash( wp_json_encode( $tenders ) ) );
	\DineKit\Ledger\fire( $pid );
	log_event( $order_id, __( 'Missing payment record written', 'dinekit' ) );
	return $pid;
}

/**
 * Remove a payment from a bill (manager fix-up for a mis-keyed payment). The
 * ledger's void record is written FIRST: if it can't be, the bill is left
 * exactly as it was, so the bill and the payment history never disagree.
 *
 * @param int    $order_id Order id.
 * @param int    $idx      Payment index on the bill.
 * @param string $type     The method the till showed (stale-screen guard).
 * @param float  $amount   The amount the till showed (stale-screen guard).
 * @param string $reason   Optional note.
 * @return true|\WP_Error
 */
function remove_tender( $order_id, $idx, $type, $amount, $reason = '' ) {
	$tenders = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_tenders', true ), true );
	$tenders = is_array( $tenders ) ? array_values( $tenders ) : array();
	if ( ! isset( $tenders[ $idx ] ) ) {
		return true; // Already gone (a repeat): nothing to do.
	}
	$t = $tenders[ $idx ];
	if ( sanitize_key( (string) $type ) !== (string) $t['type'] || round( (float) $amount, 2 ) !== round( (float) $t['amount'], 2 ) ) {
		return new \WP_Error( 'dinekit_amend_stale', __( 'That payment list is out of date — reopen it and try again.', 'dinekit' ), array( 'status' => 409 ) );
	}
	$links_to = namespace\ensure_tender_record( $order_id, $tenders, $idx );
	if ( false === $links_to ) {
		return namespace\ledger_change_failed();
	}
	// The bill forgets the payment; the ledger keeps it and adds a void.
	$vid = namespace\record_ledger(
		array(
			'order'    => $order_id,
			'kind'     => 'void',
			'method'   => (string) $t['type'],
			'amount'   => (float) $t['amount'],
			'via'      => 'manager',
			'links_to' => (int) $links_to,
			'reason'   => sanitize_text_field( (string) $reason ),
			'rounding' => (float) ( $t['rounding'] ?? 0 ), // The rounding this removal takes back.
		)
	);
	if ( ! $vid ) {
		return namespace\ledger_change_failed();
	}
	array_splice( $tenders, $idx, 1 );
	if ( ! update_post_meta( $order_id, 'dinekit_order_tenders', wp_slash( wp_json_encode( $tenders ) ) ) ) {
		// The bill could not be saved: take back the record nobody has been told about.
		wp_delete_post( $vid, true );
		return namespace\ledger_change_failed();
	}
	\DineKit\Ledger\fire( $vid );
	/* translators: 1: tender type, 2: amount. */
	log_event( $order_id, sprintf( __( 'Payment removed by manager: %1$s %2$s', 'dinekit' ), tender_word( $t['type'] ), number_format( (float) $t['amount'], 2 ) ) );
	if ( round( namespace\paid_so_far( $order_id ) - grand_total( $order_id ), 2 ) < 0 ) {
		update_post_meta( $order_id, 'dinekit_order_payment', 'unpaid' );
		if ( 'dine_in' === (string) get_post_meta( $order_id, 'dinekit_order_channel', true ) && 'completed' === (string) get_post_meta( $order_id, 'dinekit_order_status', true ) ) {
			reopen_tab( $order_id );
			log_event( $order_id, __( 'Tab reopened — balance outstanding', 'dinekit' ) );
		}
	}
	return true;
}

/**
 * Change a payment's method in place ("pressed voucher, meant cash"). The
 * ledger's correction record is written FIRST; if it can't be, nothing on the
 * bill changes.
 *
 * @param int    $order_id Order id.
 * @param int    $idx      Payment index on the bill.
 * @param string $type     The method the till showed (stale-screen guard).
 * @param float  $amount   The amount the till showed (stale-screen guard).
 * @param string $new_type New method.
 * @param string $reason   Optional note.
 * @return true|\WP_Error
 */
function retype_tender( $order_id, $idx, $type, $amount, $new_type, $reason = '' ) {
	$tenders = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_tenders', true ), true );
	$tenders = is_array( $tenders ) ? array_values( $tenders ) : array();
	if ( ! isset( $tenders[ $idx ] ) ) {
		return true;
	}
	$t = $tenders[ $idx ];
	if ( sanitize_key( (string) $type ) !== (string) $t['type'] || round( (float) $amount, 2 ) !== round( (float) $t['amount'], 2 ) ) {
		return new \WP_Error( 'dinekit_amend_stale', __( 'That payment list is out of date — reopen it and try again.', 'dinekit' ), array( 'status' => 409 ) );
	}
	if ( $new_type === (string) $t['type'] ) {
		return true;
	}
	// A rounded cash payment is not the bill's exact amount, so it can't simply
	// become a card payment: it comes off and is taken again.
	if ( 0.0 !== round( (float) ( $t['rounding'] ?? 0 ), 2 ) ) {
		return new \WP_Error( 'dinekit_amend_rounded', __( 'This cash payment was rounded, so its method cannot be changed. Remove the payment and take it again instead.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$links_to = namespace\ensure_tender_record( $order_id, $tenders, $idx );
	if ( false === $links_to ) {
		return namespace\ledger_change_failed();
	}
	// No money moved: a correction that points at the original record.
	$cid = namespace\record_ledger(
		array(
			'order'       => $order_id,
			'kind'        => 'correction',
			'method'      => $new_type,
			'amount'      => (float) $t['amount'],
			'via'         => 'manager',
			'links_to'    => (int) $links_to,
			'from_method' => (string) $t['type'],
			'to_method'   => $new_type,
			'reason'      => sanitize_text_field( (string) $reason ),
		)
	);
	if ( ! $cid ) {
		return namespace\ledger_change_failed();
	}
	$tenders[ $idx ]['type'] = $new_type;
	if ( ! update_post_meta( $order_id, 'dinekit_order_tenders', wp_slash( wp_json_encode( $tenders ) ) ) ) {
		wp_delete_post( $cid, true );
		return namespace\ledger_change_failed();
	}
	\DineKit\Ledger\fire( $cid );
	$why = trim( sanitize_text_field( (string) $reason ) );
	/* translators: 1: old tender type, 2: new tender type, 3: amount. */
	log_event( $order_id, sprintf( __( 'Payment method changed by manager: %1$s → %2$s (%3$s)', 'dinekit' ), tender_word( $t['type'] ), tender_word( $new_type ), number_format( (float) $t['amount'], 2 ) ) . ( '' !== $why ? ' — ' . $why : '' ) );
	return true;
}

/**
 * Has money been taken (or a card authorised) on this bill?
 *
 * @param int $order_id Order id.
 * @return bool
 */
function has_money( $order_id ) {
	if ( namespace\paid_so_far( $order_id ) > 0 ) {
		return true;
	}
	return '' !== (string) get_post_meta( $order_id, 'dinekit_order_pi', true )
		&& in_array( (string) get_post_meta( $order_id, 'dinekit_order_payment', true ), array( 'authorized', 'pending', 'paid', 'part_refunded', 'refunded' ), true );
}

/**
 * May the bill's value change from $before to the current stored value? Once
 * money has been taken the bill is protected on the server, whatever the
 * screen shows:
 * - a bill paid in full (or refunded, or paid online by card) can't change at
 *   all: money goes back through Refund, which keeps the payment and tax
 *   records right;
 * - a part-paid bill can only be lowered by a manager (the "refunds"
 *   permission), and never below what has already been paid.
 * Adding to a part-paid bill (another drink, a tip) is always fine.
 *
 * @param int   $order_id Order id.
 * @param float $before   Grand total before the change.
 * @return true|\WP_Error
 */
function can_change_bill( $order_id, $before ) {
	if ( ! namespace\has_money( $order_id ) ) {
		return true;
	}
	$pay       = (string) get_post_meta( $order_id, 'dinekit_order_payment', true );
	$card_hold = '' !== (string) get_post_meta( $order_id, 'dinekit_order_pi', true ) && in_array( $pay, array( 'authorized', 'pending' ), true );
	if ( $card_hold || in_array( $pay, array( 'paid', 'part_refunded', 'refunded' ), true ) ) {
		return new \WP_Error( 'dinekit_bill_paid', __( 'This bill has already been paid, so it can no longer be changed. To give money back, use Refund on the order: it keeps the payment and tax records right.', 'dinekit' ), array( 'status' => 409 ) );
	}
	$after = grand_total( $order_id );
	if ( round( $after - (float) $before, 2 ) >= 0 ) {
		return true;
	}
	require_once DINEKIT_DIR . 'includes/access.php';
	if ( ! \DineKit\Access\can( 'refunds' ) ) {
		return new \WP_Error( 'dinekit_bill_part_paid', __( 'Part of this bill has already been paid, so only a manager can take items or charges off it.', 'dinekit' ), array( 'status' => 403 ) );
	}
	$paid = namespace\paid_so_far( $order_id );
	if ( round( $after - $paid, 2 ) < 0 ) {
		return new \WP_Error(
			'dinekit_below_paid',
			/* translators: %s: amount already paid. */
			sprintf( __( 'That would bring the bill below the %s already paid. Remove or change the payment first.', 'dinekit' ), number_format_i18n( $paid, 2 ) ),
			array( 'status' => 409 )
		);
	}
	return true;
}

/**
 * Reasons staff can pick for a discount, a complimentary item or a refund.
 *
 * @return array<string,string> key => label.
 */
function adjustment_reasons() {
	return array(
		'complaint'     => __( 'Customer complaint', 'dinekit' ),
		'quality'       => __( 'Food quality', 'dinekit' ),
		'wrong_item'    => __( 'Wrong item', 'dinekit' ),
		'staff_mistake' => __( 'Staff mistake', 'dinekit' ),
		'cancelled'     => __( 'Order cancelled', 'dinekit' ),
		'promotion'     => __( 'Promotion', 'dinekit' ),
		'other'         => __( 'Other', 'dinekit' ),
	);
}

/**
 * A reason key cleaned against the list ('' when none or unknown).
 *
 * @param mixed $key Raw key.
 * @return string
 */
function clean_reason( $key ) {
	$key = sanitize_key( (string) $key );
	return isset( namespace\adjustment_reasons()[ $key ] ) ? $key : '';
}

/**
 * "Customer complaint: soup was cold" — a reason and note as one phrase.
 *
 * @param string $key  Reason key.
 * @param string $note Note.
 * @return string
 */
function reason_phrase( $key, $note ) {
	$label = '' !== $key ? namespace\adjustment_reasons()[ $key ] ?? '' : '';
	$note  = trim( (string) $note );
	if ( '' !== $label && '' !== $note ) {
		return $label . ': ' . $note;
	}
	return '' !== $label ? $label : $note;
}

/**
 * The bill's adjustments: manual discounts, complimentary items and loyalty
 * redemptions, each kept separately so the original prices stay visible.
 * A discount stored before adjustments existed comes back as one entry.
 *
 * @param int $order_id Order id.
 * @return array<int,array<string,mixed>>
 */
function adjustments( $order_id ) {
	$list = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_adjustments', true ), true );
	if ( is_array( $list ) ) {
		return $list;
	}
	$old = (float) get_post_meta( $order_id, 'dinekit_order_discount', true );
	if ( $old <= 0 ) {
		return array();
	}
	return array(
		array(
			'id'     => 'legacy',
			'kind'   => (int) get_post_meta( $order_id, 'dinekit_order_redeem', true ) > 0 ? 'loyalty' : 'discount',
			'amount' => number_format( $old, 2, '.', '' ),
		),
	);
}

/**
 * Save the adjustments and bring everything that follows from them up to
 * date: a percentage discount follows the food it is a percentage of, a
 * complimentary item follows its line's price (and goes if the line goes),
 * the lines carry a "comped" flag, and the order's discount is their sum
 * (never more than the food on the bill).
 *
 * @param int                                 $order_id Order id.
 * @param array<int,array<string,mixed>>|null $adjustments New list (null = re-sync the stored one).
 * @return void
 */
function save_adjustments( $order_id, $adjustments = null ) {
	$adjustments = null === $adjustments ? namespace\adjustments( $order_id ) : $adjustments;
	$items       = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_items', true ), true );
	$items       = is_array( $items ) ? $items : array();
	$by          = array();
	foreach ( $items as $i => $li ) {
		if ( isset( $li['uid'] ) ) {
			$by[ (string) $li['uid'] ] = $i;
		}
	}
	// Complimentary lines first: they follow their line.
	$comped = array();
	$food   = 0.0;
	$out    = array();
	foreach ( $adjustments as $a ) {
		if ( 'comp' !== ( $a['kind'] ?? '' ) ) {
			continue;
		}
		$uid = (string) ( $a['line'] ?? '' );
		if ( ! isset( $by[ $uid ] ) || ! empty( $items[ $by[ $uid ] ]['refunded'] ) || isset( $comped[ $uid ] ) ) {
			continue; // The line has gone: so has its comp.
		}
		$a['amount']    = number_format( (float) ( $items[ $by[ $uid ] ]['lineTotal'] ?? 0 ), 2, '.', '' );
		$a['title']     = (string) ( $items[ $by[ $uid ] ]['title'] ?? '' );
		$a['qty']       = (int) ( $items[ $by[ $uid ] ]['qty'] ?? 1 );
		$comped[ $uid ] = true;
		$out[]          = $a;
	}
	foreach ( $items as $i => $li ) {
		$is = isset( $li['uid'] ) && isset( $comped[ (string) $li['uid'] ] );
		if ( $is ) {
			$items[ $i ]['comped'] = true;
		} else {
			unset( $items[ $i ]['comped'] );
		}
		if ( ! $is && empty( $li['refunded'] ) ) {
			$food += (float) ( $li['lineTotal'] ?? 0 );
		}
	}
	// Then discounts and loyalty, on the food that is still charged.
	$left = $food;
	foreach ( $adjustments as $a ) {
		$kind = (string) ( $a['kind'] ?? '' );
		if ( 'comp' === $kind || ! in_array( $kind, array( 'discount', 'loyalty' ), true ) ) {
			continue;
		}
		if ( ! empty( $a['pct'] ) ) {
			$a['amount'] = round( $food * min( 100, max( 0, (float) $a['pct'] ) ) / 100, 2 );
		}
		$amt         = min( max( 0, round( (float) ( $a['amount'] ?? 0 ), 2 ) ), max( 0, $left ) );
		$left       -= $amt;
		$a['amount'] = number_format( $amt, 2, '.', '' );
		if ( $amt > 0 ) {
			$out[] = $a;
		}
	}
	$sum = 0.0;
	foreach ( $out as $a ) {
		$sum += (float) $a['amount'];
	}
	update_post_meta( $order_id, 'dinekit_order_items', wp_slash( wp_json_encode( $items ) ) );
	update_post_meta( $order_id, 'dinekit_order_adjustments', wp_slash( wp_json_encode( array_values( $out ) ) ) );
	update_post_meta( $order_id, 'dinekit_order_discount', number_format( $sum, 2, '.', '' ) );
}

/**
 * Re-sync the adjustments after the bill's lines changed, if it has any.
 *
 * @param int $order_id Order id.
 * @return void
 */
function sync_adjustments( $order_id ) {
	if ( '' !== (string) get_post_meta( $order_id, 'dinekit_order_adjustments', true ) || (float) get_post_meta( $order_id, 'dinekit_order_discount', true ) > 0 ) {
		namespace\save_adjustments( $order_id );
	}
}

/**
 * The comp amount per line uid (complimentary items on the bill).
 *
 * @param int $order_id Order id.
 * @return array<string,float>
 */
function comp_lines( $order_id ) {
	$out = array();
	foreach ( namespace\adjustments( $order_id ) as $a ) {
		if ( 'comp' === ( $a['kind'] ?? '' ) && ! empty( $a['line'] ) ) {
			$out[ (string) $a['line'] ] = (float) $a['amount'];
		}
	}
	return $out;
}

/**
 * Give a manual discount, make an item complimentary, or take either off
 * again. The caller has checked the permission. Protected like every other
 * change to the bill once money has been taken (see can_change_bill()).
 *
 * @param int              $order_id Order id.
 * @param string           $action   discount | comp_line | remove_adjustment.
 * @param \WP_REST_Request $request  Request (amount, pct, lineUid, adjId, reasonCode, reasonNote).
 * @return true|\WP_Error
 */
function adjust_bill( $order_id, $action, $request ) {
	$before = grand_total( $order_id );
	$keep   = array(
		'items'       => (string) get_post_meta( $order_id, 'dinekit_order_items', true ),
		'adjustments' => (string) get_post_meta( $order_id, 'dinekit_order_adjustments', true ),
		'discount'    => (string) get_post_meta( $order_id, 'dinekit_order_discount', true ),
	);
	$code   = namespace\clean_reason( $request->get_param( 'reasonCode' ) );
	$note   = substr( sanitize_text_field( (string) $request->get_param( 'reasonNote' ) ), 0, 200 );
	$why    = namespace\reason_phrase( $code, $note );
	$list   = namespace\adjustments( $order_id );
	$event  = '';

	if ( 'discount' === $action ) {
		$pct = round( max( 0, min( 100, (float) $request->get_param( 'pct' ) ) ), 2 );
		$amt = round( max( 0, (float) $request->get_param( 'amount' ) ), 2 );
		$out = array();
		foreach ( $list as $a ) {
			if ( 'discount' !== ( $a['kind'] ?? '' ) ) {
				$out[] = $a;
			}
		}
		if ( $pct > 0 || $amt > 0 ) {
			$out[] = array_merge(
				array(
					'id'         => wp_generate_password( 10, false ),
					'kind'       => 'discount',
					'amount'     => $amt,
					'pct'        => $pct > 0 ? $pct : 0,
					'reasonCode' => $code,
					'note'       => $note,
				),
				namespace\actor()
			);
		}
		$list = $out;
	} elseif ( 'comp_line' === $action ) {
		$uid   = sanitize_text_field( (string) $request->get_param( 'lineUid' ) );
		$items = json_decode( $keep['items'], true );
		$line  = null;
		foreach ( is_array( $items ) ? $items : array() as $li ) {
			if ( isset( $li['uid'] ) && (string) $li['uid'] === $uid ) {
				$line = $li;
				break;
			}
		}
		if ( ! $line || '' === $uid ) {
			return new \WP_Error( 'dinekit_line_404', __( 'That item is no longer on the bill. Reopen it and try again.', 'dinekit' ), array( 'status' => 409 ) );
		}
		if ( ! empty( $line['refunded'] ) ) {
			return new \WP_Error( 'dinekit_line_refunded', __( 'That item has already been refunded.', 'dinekit' ), array( 'status' => 409 ) );
		}
		if ( isset( namespace\comp_lines( $order_id )[ $uid ] ) ) {
			return true; // Already complimentary (a repeat).
		}
		$list[] = array_merge(
			array(
				'id'         => wp_generate_password( 10, false ),
				'kind'       => 'comp',
				'line'       => $uid,
				'amount'     => (float) ( $line['lineTotal'] ?? 0 ),
				'reasonCode' => $code,
				'note'       => $note,
			),
			namespace\actor()
		);
		/* translators: 1: quantity, 2: item name. */
		$event = sprintf( __( 'Made complimentary: %1$d× %2$s', 'dinekit' ), (int) ( $line['qty'] ?? 1 ), (string) ( $line['title'] ?? '' ) );
	} else {
		$adj = sanitize_text_field( (string) $request->get_param( 'adjId' ) );
		$out = array();
		$hit = null;
		foreach ( $list as $a ) {
			if ( (string) ( $a['id'] ?? '' ) === $adj && null === $hit ) {
				$hit = $a;
				continue;
			}
			$out[] = $a;
		}
		if ( ! $hit ) {
			return true; // Already gone.
		}
		if ( 'loyalty' === ( $hit['kind'] ?? '' ) ) {
			update_post_meta( $order_id, 'dinekit_order_redeem', 0 );
		}
		$list  = $out;
		$event = 'comp' === ( $hit['kind'] ?? '' )
			/* translators: %s: item name. */
			? sprintf( __( 'No longer complimentary: %s', 'dinekit' ), (string) ( $hit['title'] ?? '' ) )
			: __( 'Discount removed', 'dinekit' );
	}

	namespace\save_adjustments( $order_id, $list );
	$ok = namespace\can_change_bill( $order_id, $before );
	if ( is_wp_error( $ok ) ) {
		update_post_meta( $order_id, 'dinekit_order_items', wp_slash( $keep['items'] ) );
		update_post_meta( $order_id, 'dinekit_order_adjustments', wp_slash( $keep['adjustments'] ) );
		update_post_meta( $order_id, 'dinekit_order_discount', $keep['discount'] );
		return $ok;
	}
	if ( 'discount' === $action ) {
		$now = 0.0;
		foreach ( namespace\adjustments( $order_id ) as $a ) {
			if ( 'discount' === ( $a['kind'] ?? '' ) ) {
				$now += (float) $a['amount'];
			}
		}
		$pct   = round( max( 0, min( 100, (float) $request->get_param( 'pct' ) ) ), 2 );
		$event = $now > 0
			? ( $pct > 0
				/* translators: 1: percent, 2: amount. */
				? sprintf( __( 'Discount %1$s%% given (−%2$s)', 'dinekit' ), $pct + 0, number_format( $now, 2 ) )
				/* translators: %s: amount. */
				: sprintf( __( 'Discount given (−%s)', 'dinekit' ), number_format( $now, 2 ) ) )
			: __( 'Discount removed', 'dinekit' );
	}
	log_event( $order_id, '' !== $why && 'remove_adjustment' !== $action ? $event . ' — ' . $why : $event );
	// A counter order with nothing left to pay (all complimentary, or a full
	// discount) takes no payment, so the payment step never sends it. Comped
	// food still has to be cooked: send whatever is left, as paying would.
	if ( 'remove_adjustment' !== $action
		&& 'takeaway' === (string) get_post_meta( $order_id, 'dinekit_order_channel', true )
		&& in_array( (string) get_post_meta( $order_id, 'dinekit_order_status', true ), array( 'open', 'sent' ), true )
		&& round( namespace\grand_total( $order_id ), 2 ) <= 0 ) {
		namespace\fire_unfired( $order_id );
	}
	return true;
}

/**
 * Who is doing this, for an adjustment or removal record.
 *
 * @return array<string,mixed>
 */
function actor() {
	$u = wp_get_current_user();
	return array(
		'by'     => (int) $u->ID,
		'byName' => $u->ID ? (string) $u->display_name : '',
		'at'     => current_time( 'c' ),
	);
}

/**
 * Close a settled tab: status, log, table to clear, booking completed.
 *
 * @param int $order_id Order id.
 * @return void
 */
function close_settled_tab( $order_id ) {
	update_post_meta( $order_id, 'dinekit_order_status', 'completed' );
	log_event( $order_id, __( 'Tab settled & closed', 'dinekit' ) );
	flag_table_for_bussing( $order_id );
	complete_linked_booking( $order_id );
}

/**
 * Send every line not yet sent to the kitchen, as one round.
 *
 * @param int    $id   Order id.
 * @param string $note    Optional ticket note for this round.
 * @param string $context 'staff' (POS / staff app) or 'qr' (guest at the table).
 * @return int Number of lines sent.
 */
function fire_unfired( $id, $note = '', $context = 'staff' ) {
	$items = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
	$items = is_array( $items ) ? $items : array();
	$new   = 0;
	$now   = current_time( 'c' );
	// A unique id for THIS round — never the timestamp alone, which only has
	// second precision, so two rounds fired in the same second would otherwise
	// merge into one Kitchen Display ticket.
	$round_id = uniqid( 'r', true );
	foreach ( $items as &$li ) {
		if ( empty( $li['fired'] ) ) {
			$li['fired']   = true;
			$li['firedAt'] = $now;
			$li['firedId'] = $round_id; // Groups this round's lines on the KDS.
			$li['kstage']  = 'new'; // A fresh round starts in the kitchen's "New" column.
			if ( '' !== $note ) {
				$li['fnote'] = $note;
			}
			++$new;
		}
	}
	unset( $li );
	if ( $new > 0 ) {
		update_post_meta( $id, 'dinekit_order_items', wp_slash( wp_json_encode( $items ) ) );
		// There's a new active round, so keep the order on the board. Each round's
		// own kstage (not the order status) decides its column, so an earlier
		// round stays where it is (e.g. still "Ready") when a new one fires.
		update_post_meta( $id, 'dinekit_order_status', 'sent' );
		/* translators: %d: number of items fired. */
		log_event( $id, sprintf( _n( 'Fired %d item to the kitchen', 'Fired %d items to the kitchen', $new, 'dinekit' ), $new ) . ( '' !== $note ? ' — “' . $note . '”' : '' ) );
		// A counter order's ticket goes to the email printer once, when first sent.
		// It prints the whole order, so a later round must not repeat dishes.
		if ( ( 'qr' === $context || 'takeaway' === (string) get_post_meta( $id, 'dinekit_order_channel', true ) ) && add_post_meta( $id, 'dinekit_order_ticket_sent', 1, true ) ) {
			require_once DINEKIT_DIR . 'includes/ordering/emails.php';
			Emails\printer_ticket( $id );
		}
		namespace\fire_round( $id, $round_id, $context );
	}
	return $new;
}

/**
 * Mark every sent line as finished in the kitchen.
 *
 * @param int $id Order id.
 * @return void
 */
function finish_kitchen_lines( $id ) {
	$items = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
	if ( ! is_array( $items ) ) {
		return;
	}
	$touched = false;
	foreach ( $items as &$li ) {
		if ( ! empty( $li['fired'] ) && ( isset( $li['kstage'] ) ? $li['kstage'] : 'new' ) !== 'done' ) {
			$li['kstage'] = 'done';
			if ( empty( $li['doneAt'] ) ) {
				$li['doneAt'] = current_time( 'c' );
			}
			$touched = true;
		}
	}
	unset( $li );
	if ( $touched ) {
		update_post_meta( $id, 'dinekit_order_items', wp_slash( wp_json_encode( $items ) ) );
	}
}

/**
 * Open dine-in tabs on a table.
 *
 * @param int $table_id Table id.
 * @param int $except   Order id to leave out.
 * @return int[] Order ids.
 */
function open_tabs_on_table( $table_id, $except = 0 ) {
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 20,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- POS action, small set.
				array(
					'key'   => 'dinekit_order_channel',
					'value' => 'dine_in',
				),
				array(
					'key'   => 'dinekit_order_table_id',
					'value' => (int) $table_id,
				),
			),
		)
	);
	$out = array();
	foreach ( $ids as $oid ) {
		if ( (int) $oid === (int) $except || '1' === (string) get_post_meta( $oid, 'dinekit_order_archived', true ) ) {
			continue;
		}
		if ( ! in_array( (string) get_post_meta( $oid, 'dinekit_order_status', true ), array( 'completed', 'cancelled' ), true ) ) {
			$out[] = (int) $oid;
		}
	}
	return $out;
}

/**
 * Today's seated bookings on a table.
 *
 * @param int $table_id Table id.
 * @return int[] Booking ids.
 */
function seated_bookings_on_table( $table_id ) {
	return array_map(
		'intval',
		get_posts(
			array(
				'post_type'   => 'dinekit_booking',
				'post_status' => 'publish',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small per-day set, POS action.
					array(
						'key'   => 'dinekit_date',
						'value' => current_time( 'Y-m-d' ),
					),
					array(
						'key'   => 'dinekit_table_id',
						'value' => (int) $table_id,
					),
					array(
						'key'   => 'dinekit_status',
						'value' => 'seated',
					),
				),
			)
		)
	);
}

/**
 * Move an open tab to a free table. The party's booking moves with it, so the
 * old table is released on every screen. A table already holding another bill or
 * a seated party is refused: merging bills is always an explicit choice.
 *
 * @param int $id       Order id.
 * @param int $table_id Destination table id.
 * @return true|\WP_Error
 */
function move_tab( $id, $table_id ) {
	$table_id = (int) $table_id;
	if ( 'dine_in' !== (string) get_post_meta( $id, 'dinekit_order_channel', true ) ) {
		return new \WP_Error( 'dinekit_not_tab', __( 'Only dine-in tabs can move table.', 'dinekit' ), array( 'status' => 400 ) );
	}
	if ( 'dinekit_table' !== get_post_type( $table_id ) ) {
		return new \WP_Error( 'dinekit_table_404', __( 'That table no longer exists.', 'dinekit' ), array( 'status' => 404 ) );
	}
	$old = (int) get_post_meta( $id, 'dinekit_order_table_id', true );
	if ( $old === $table_id ) {
		return true; // Already there (a replayed move).
	}
	if ( in_array( (string) get_post_meta( $id, 'dinekit_order_status', true ), array( 'completed', 'cancelled' ), true ) ) {
		return new \WP_Error( 'dinekit_tab_closed', __( 'This bill is already closed, so it cannot move table.', 'dinekit' ), array( 'status' => 409 ) );
	}
	$bid = (int) get_post_meta( $id, 'dinekit_order_booking', true );
	namespace\lock_table( $table_id );
	if ( namespace\open_tabs_on_table( $table_id, $id ) ) {
		namespace\unlock_table( $table_id );
		return new \WP_Error(
			'dinekit_table_occupied',
			/* translators: %s: table name. */
			sprintf( __( '%s already has an open bill. Choose another table, or add this bill to it.', 'dinekit' ), get_the_title( $table_id ) ),
			array( 'status' => 409 )
		);
	}
	if ( array_diff( namespace\seated_bookings_on_table( $table_id ), array( $bid ) ) ) {
		namespace\unlock_table( $table_id );
		return new \WP_Error(
			'dinekit_table_seated',
			/* translators: %s: table name. */
			sprintf( __( 'A party is already seated at %s. Choose another table.', 'dinekit' ), get_the_title( $table_id ) ),
			array( 'status' => 409 )
		);
	}
	// A tab from before the diary link existed: adopt the one party seated here.
	if ( ! $bid || 'dinekit_booking' !== get_post_type( $bid ) ) {
		$seated = $old ? namespace\seated_bookings_on_table( $old ) : array();
		$bid    = 1 === count( $seated ) ? (int) $seated[0] : 0;
	}
	update_post_meta( $id, 'dinekit_order_table_id', $table_id );
	if ( $bid ) {
		update_post_meta( $id, 'dinekit_order_booking', $bid );
		update_post_meta( $bid, 'dinekit_table_id', $table_id );
		update_post_meta( $bid, 'dinekit_combo_id', 0 ); // A joined-tables booking is now on this one table.
	}
	// No party to bring along (a QR tab has no booking): the bill alone moves. Linking
	// here could mark someone else's reservation at the new table as arrived.
	delete_post_meta( $table_id, 'dinekit_cleaning' );
	namespace\unlock_table( $table_id );
	/* translators: %s: table name. */
	log_event( $id, sprintf( __( 'Moved to %s', 'dinekit' ), get_the_title( $table_id ) ) );
	return true;
}

/**
 * Add one open tab's bill to another tab, then close the first as merged. Lines
 * keep their kitchen rounds and stages, so the Kitchen Display is undisturbed.
 *
 * @param int $id   Order id being merged away.
 * @param int $into Order id that takes the lines.
 * @return true|\WP_Error
 */
function merge_tab( $id, $into ) {
	$id   = (int) $id;
	$into = (int) $into;
	// Both tables are locked, always in the same order, so two merges or a merge and
	// a new QR order cannot act on the same bills at once.
	$tables = array_values( array_unique( array( (int) get_post_meta( $id, 'dinekit_order_table_id', true ), (int) get_post_meta( $into, 'dinekit_order_table_id', true ) ) ) );
	sort( $tables );
	foreach ( $tables as $t ) {
		namespace\lock_table( $t );
	}
	$result = namespace\merge_tab_locked( $id, $into );
	foreach ( array_reverse( $tables ) as $t ) {
		namespace\unlock_table( $t );
	}
	return $result;
}

/**
 * The body of merge_tab(), run while both tables are locked.
 *
 * @param int $id   Order id being merged away.
 * @param int $into Order id that takes the lines.
 * @return true|\WP_Error
 */
function merge_tab_locked( $id, $into ) {
	// Another request may have just changed either bill; read what is stored now.
	wp_cache_delete( $id, 'post_meta' );
	wp_cache_delete( $into, 'post_meta' );
	$closed = array( 'completed', 'cancelled' );
	if ( $id === $into || 'dinekit_order' !== get_post_type( $into )
		|| 'dine_in' !== (string) get_post_meta( $id, 'dinekit_order_channel', true )
		|| 'dine_in' !== (string) get_post_meta( $into, 'dinekit_order_channel', true )
		|| in_array( (string) get_post_meta( $id, 'dinekit_order_status', true ), $closed, true )
		|| in_array( (string) get_post_meta( $into, 'dinekit_order_status', true ), $closed, true ) ) {
		return new \WP_Error( 'dinekit_merge_stale', __( 'One of those bills has changed. Refresh and try again.', 'dinekit' ), array( 'status' => 409 ) );
	}
	// Money can sit on a bill without a tender: a QR order paid upfront has a Stripe
	// payment and no till record. Merging that would ask the next table to pay again.
	$tenders = json_decode( (string) get_post_meta( $id, 'dinekit_order_tenders', true ), true );
	$payment = (string) get_post_meta( $id, 'dinekit_order_payment', true );
	if ( ( is_array( $tenders ) && count( $tenders ) > 0 )
		|| (float) get_post_meta( $id, 'dinekit_order_discount', true ) > 0
		|| '' !== (string) get_post_meta( $id, 'dinekit_order_pi', true )
		|| in_array( $payment, array( 'paid', 'authorized', 'pending', 'part_refunded', 'refunded' ), true ) ) {
		return new \WP_Error( 'dinekit_merge_paid', __( 'This bill already has a payment or discount, so it cannot be added to another bill. Settle it first.', 'dinekit' ), array( 'status' => 409 ) );
	}
	$lines = json_decode( (string) get_post_meta( $id, 'dinekit_order_items', true ), true );
	$lines = is_array( $lines ) ? $lines : array();
	// Compare-and-swap, like a QR round: a guest's order landing during the merge
	// must not be overwritten.
	$saved  = false;
	$merged = array();
	$total  = 0.0;
	for ( $attempt = 0; $attempt < 10 && ! $saved; $attempt++ ) {
		wp_cache_delete( $into, 'post_meta' );
		$raw    = (string) get_post_meta( $into, 'dinekit_order_items', true );
		$target = json_decode( $raw, true );
		$merged = array_merge( is_array( $target ) ? $target : array(), $lines );
		$total  = 0.0;
		foreach ( $merged as $li ) {
			$total += (float) $li['lineTotal'];
		}
		$next  = wp_slash( wp_json_encode( $merged ) );
		$saved = '' === $raw
			? (bool) add_post_meta( $into, 'dinekit_order_items', $next, true )
			: (bool) update_post_meta( $into, 'dinekit_order_items', $next, $raw );
		if ( ! $saved ) {
			usleep( 50000 );
		}
	}
	if ( ! $saved ) {
		return new \WP_Error( 'dinekit_merge_busy', __( 'That bill is busy right now. Please try again in a moment.', 'dinekit' ), array( 'status' => 409 ) );
	}
	update_post_meta( $into, 'dinekit_order_total', number_format( $total, 2, '.', '' ) );
	namespace\sync_adjustments( $into ); // A percentage discount follows the food.
	foreach ( array( 'service', 'tip' ) as $k ) {
		$sum = (float) get_post_meta( $into, 'dinekit_order_' . $k, true ) + (float) get_post_meta( $id, 'dinekit_order_' . $k, true );
		update_post_meta( $into, 'dinekit_order_' . $k, number_format( $sum, 2, '.', '' ) );
	}
	update_post_meta( $into, 'dinekit_order_covers', (int) get_post_meta( $into, 'dinekit_order_covers', true ) + (int) get_post_meta( $id, 'dinekit_order_covers', true ) );
	$notes = array_filter( array( (string) get_post_meta( $into, 'dinekit_order_notes', true ), (string) get_post_meta( $id, 'dinekit_order_notes', true ) ) );
	update_post_meta( $into, 'dinekit_order_notes', wp_slash( implode( ' — ', $notes ) ) );
	if ( ! (int) get_post_meta( $into, 'dinekit_order_member', true ) && (int) get_post_meta( $id, 'dinekit_order_member', true ) ) {
		update_post_meta( $into, 'dinekit_order_member', (int) get_post_meta( $id, 'dinekit_order_member', true ) );
	}
	foreach ( $merged as $li ) {
		if ( ! empty( $li['fired'] ) && ( isset( $li['kstage'] ) ? $li['kstage'] : 'new' ) !== 'done' ) {
			update_post_meta( $into, 'dinekit_order_status', 'sent' );
			break;
		}
	}
	$number_from = (int) get_post_meta( $id, 'dinekit_order_number', true );
	$number_into = (int) get_post_meta( $into, 'dinekit_order_number', true );
	update_post_meta( $id, 'dinekit_order_status', 'cancelled' );
	update_post_meta( $id, 'dinekit_order_merged_into', $into );
	delete_post_meta( $id, 'dinekit_order_pay_token' ); // A pay link for this bill must not still work.
	/* translators: %d: order number. */
	log_event( $id, sprintf( __( 'Merged into order #%d — its items and total moved there', 'dinekit' ), $number_into ) );
	/* translators: %d: order number. */
	log_event( $into, sprintf( __( 'Order #%d added to this bill', 'dinekit' ), $number_from ) );
	// That party has joined this bill: their own sitting ends, freeing their table.
	// A QR tab has no booking link, so this also finds the party seated at the table.
	$same_table   = (int) get_post_meta( $id, 'dinekit_order_table_id', true ) === (int) get_post_meta( $into, 'dinekit_order_table_id', true );
	$from_booking = (int) get_post_meta( $id, 'dinekit_order_booking', true );
	if ( ! $same_table && ( ! $from_booking || (int) get_post_meta( $into, 'dinekit_order_booking', true ) !== $from_booking ) ) {
		namespace\complete_linked_booking( $id );
	}
	require_once DINEKIT_DIR . 'includes/activity.php';
	/* translators: 1: order number merged away, 2: order number that took it. */
	\DineKit\Activity\log( 'order', sprintf( __( 'Merged order #%1$d into #%2$d', 'dinekit' ), $number_from, $number_into ) );
	return true;
}

/**
 * One-time repair for records written before payment and the kitchen were
 * separated: settled orders must not flood back onto the Kitchen Display, and an
 * open tab that was moved must be tied to a booking on its current table.
 *
 * @return void
 */
function repair_kitchen_and_moves() {
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 1000, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- bounded one-time repair; the board only reads the newest 300.
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'DESC',
		)
	);
	foreach ( $ids as $oid ) {
		$status = (string) get_post_meta( $oid, 'dinekit_order_status', true );
		if ( in_array( $status, array( 'completed', 'delivered' ), true ) ) {
			namespace\finish_kitchen_lines( $oid );
			continue;
		}
		$table = (int) get_post_meta( $oid, 'dinekit_order_table_id', true );
		$bid   = (int) get_post_meta( $oid, 'dinekit_order_booking', true );
		if ( 'cancelled' === $status || 'dine_in' !== (string) get_post_meta( $oid, 'dinekit_order_channel', true ) || ! $table || ! $bid || 'seated' !== (string) get_post_meta( $bid, 'dinekit_status', true ) ) {
			continue;
		}
		$booked = (int) get_post_meta( $bid, 'dinekit_table_id', true );
		if ( $booked === $table ) {
			continue;
		}
		$here = array_values( array_diff( namespace\seated_bookings_on_table( $table ), array( $bid ) ) );
		$old  = $booked ? namespace\open_tabs_on_table( $booked ) : array();
		if ( $old ) {
			// The old table has its own bill, so its booking stays; this tab joins
			// the party on its own table, or books a walk-in there.
			delete_post_meta( $oid, 'dinekit_order_booking' );
			if ( $here ) {
				update_post_meta( $oid, 'dinekit_order_booking', $here[0] );
			} else {
				namespace\link_booking_for_tab( $oid );
			}
		} elseif ( $here ) {
			update_post_meta( $bid, 'dinekit_status', 'completed' );
			update_post_meta( $oid, 'dinekit_order_booking', $here[0] );
		} else {
			update_post_meta( $bid, 'dinekit_table_id', $table );
			update_post_meta( $bid, 'dinekit_combo_id', 0 );
		}
	}
}

/**
 * Mark a settled dine-in table as needing bussing, so it shows on the live floor
 * as "needs clearing" until staff tap it ready.
 *
 * Called from wherever a tab actually becomes settled. That is `add_tender()` —
 * which every till payment routes through (cash, card, Terminal, voucher, comp,
 * pay-by-QR) — as well as the explicit `close` action. Stamping it only in
 * `close` left the flag unreachable from the POS, because settling a bill
 * completes the order via `add_tender()` and never calls `close`.
 *
 * @param int $order_id Order id.
 * @return void
 */
function flag_table_for_bussing( $order_id ) {
	$channel = (string) get_post_meta( $order_id, 'dinekit_order_channel', true );
	$table   = (int) get_post_meta( $order_id, 'dinekit_order_table_id', true );
	if ( 'dine_in' !== $channel || ! $table || 'dinekit_table' !== get_post_type( $table ) ) {
		return;
	}
	// Another bill is still open on this table (guests paying separately): the
	// table is cleared when the last one is settled.
	if ( namespace\other_open_bills( $order_id ) ) {
		return;
	}
	update_post_meta( $table, 'dinekit_cleaning', current_time( 'mysql' ) );
}

/**
 * Tie a new dine-in tab to the booking diary, so every screen reads the same
 * venue: if a booking is due/seated on this table it is marked seated and
 * linked; if the table was free, the till books a walk-in into the diary
 * (same as the host's Walk-in button) — the floor plan, timeline and list all
 * see the table taken the moment an order is started on it.
 *
 * @param int $order_id Order id (dine-in tab).
 * @return void
 */
function link_booking_for_tab( $order_id ) {
	$channel = (string) get_post_meta( $order_id, 'dinekit_order_channel', true );
	$table   = (int) get_post_meta( $order_id, 'dinekit_order_table_id', true );
	if ( 'dine_in' !== $channel || ! $table || 'dinekit_table' !== get_post_type( $table ) ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/bookings/settings.php';
	$bs    = \DineKit\Bookings\Settings\get();
	$turn  = max( 15, (int) ( isset( $bs['turn_time'] ) ? $bs['turn_time'] : 120 ) );
	$today = current_time( 'Y-m-d' );
	$now   = current_time( 'H:i' );

	$ids    = get_posts(
		array(
			'post_type'   => 'dinekit_booking',
			'post_status' => 'publish',
			'numberposts' => -1,
			'fields'      => 'ids',
			'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small per-day set, POS action.
				array(
					'key'   => 'dinekit_date',
					'value' => $today,
				),
				array(
					'key'   => 'dinekit_table_id',
					'value' => $table,
				),
			),
		)
	);
	$linked = 0;
	foreach ( $ids as $bid ) {
		$status = (string) get_post_meta( $bid, 'dinekit_status', true );
		if ( in_array( $status, array( 'cancelled', 'no_show', 'completed' ), true ) ) {
			continue;
		}
		if ( 'seated' === $status ) {
			$linked = $bid;
			break;
		}
		// A reservation due about now (arrived up to 30 min early, or within
		// its turn): starting the tab IS the arrival — mark it seated.
		$mins_in = ( strtotime( $today . ' ' . $now ) - strtotime( $today . ' ' . (string) get_post_meta( $bid, 'dinekit_time', true ) ) ) / 60;
		if ( $mins_in >= -30 && $mins_in <= $turn && ! $linked ) {
			$linked = $bid;
		}
	}
	if ( $linked ) {
		update_post_meta( $linked, 'dinekit_status', 'seated' );
		if ( '' === (string) get_post_meta( $linked, 'dinekit_seated_at', true ) ) {
			update_post_meta( $linked, 'dinekit_seated_at', current_time( 'c' ) );
		}
		update_post_meta( $order_id, 'dinekit_order_booking', (int) $linked );
		return;
	}

	// No booking → auto-book a seated walk-in on the diary's usual 15-min grid.
	// Party defaults to the table's seat count when the till didn't say: the
	// whole table is blocked either way, and that's what availability reads.
	$covers = (int) get_post_meta( $order_id, 'dinekit_order_covers', true );
	if ( $covers <= 0 ) {
		$covers = (int) get_post_meta( $table, 'dinekit_seats', true );
	}
	$name = (string) get_post_meta( $order_id, 'dinekit_order_name', true );
	$slot = gmdate( 'H:i', (int) ( floor( strtotime( $today . ' ' . $now ) / 900 ) * 900 ) );
	$bid  = wp_insert_post(
		array(
			'post_type'   => 'dinekit_booking',
			'post_status' => 'publish',
			'post_title'  => sprintf( '%s — %s %s (%dp)', '' !== $name ? $name : __( 'Walk-in', 'dinekit' ), $today, $slot, max( 1, $covers ) ),
		),
		true
	);
	if ( is_wp_error( $bid ) ) {
		return;
	}
	update_post_meta( $bid, 'dinekit_date', $today );
	update_post_meta( $bid, 'dinekit_time', $slot );
	update_post_meta( $bid, 'dinekit_party', max( 1, $covers ) );
	update_post_meta( $bid, 'dinekit_table_id', $table );
	update_post_meta( $bid, 'dinekit_combo_id', 0 );
	update_post_meta( $bid, 'dinekit_name', '' !== $name ? $name : __( 'Walk-in', 'dinekit' ) );
	update_post_meta( $bid, 'dinekit_status', 'seated' );
	update_post_meta( $bid, 'dinekit_seated_at', current_time( 'c' ) );
	update_post_meta( $bid, 'dinekit_source', 'pos' );
	update_post_meta( $order_id, 'dinekit_order_booking', (int) $bid );
	log_event( $order_id, __( 'Walk-in booked into the diary from the till', 'dinekit' ) );
}

/**
 * Settling the tab ends the sitting: the linked (or seated) booking on the
 * table completes, freeing it in the diary and on every screen.
 *
 * @param int $order_id Order id.
 * @return void
 */
function complete_linked_booking( $order_id ) {
	if ( namespace\other_open_bills( $order_id ) ) {
		return; // The party is still at the table, paying the rest.
	}
	$bid = (int) get_post_meta( $order_id, 'dinekit_order_booking', true );
	if ( ( ! $bid || 'dinekit_booking' !== get_post_type( $bid ) ) ) {
		// Tabs opened before the diary link existed: fall back to the seated
		// booking on this table today, if there is exactly one candidate.
		$table = (int) get_post_meta( $order_id, 'dinekit_order_table_id', true );
		if ( ! $table ) {
			return;
		}
		$ids = get_posts(
			array(
				'post_type'   => 'dinekit_booking',
				'post_status' => 'publish',
				'numberposts' => -1,
				'fields'      => 'ids',
				'meta_query'  => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small per-day set, POS action.
					array(
						'key'   => 'dinekit_date',
						'value' => current_time( 'Y-m-d' ),
					),
					array(
						'key'   => 'dinekit_table_id',
						'value' => $table,
					),
					array(
						'key'   => 'dinekit_status',
						'value' => 'seated',
					),
				),
			)
		);
		$bid = count( $ids ) === 1 ? (int) $ids[0] : 0;
	}
	if ( $bid && 'seated' === (string) get_post_meta( $bid, 'dinekit_status', true ) ) {
		update_post_meta( $bid, 'dinekit_status', 'completed' );
	}
}

/**
 * Reopen a settled dine-in tab (manager fix-up: settled by mistake, or a
 * mis-keyed payment removed). The sitting is live again everywhere: the tab
 * returns to the floor, the linked booking un-completes back to seated, and
 * the table comes off the "needs bussing" pile.
 *
 * @param int $order_id Order id.
 * @return void
 */
function reopen_tab( $order_id ) {
	// Food still cooking keeps the tab on the Kitchen Display.
	$cooking = false;
	foreach ( (array) json_decode( (string) get_post_meta( $order_id, 'dinekit_order_items', true ), true ) as $li ) {
		if ( ! empty( $li['fired'] ) && ( isset( $li['kstage'] ) ? $li['kstage'] : 'new' ) !== 'done' ) {
			$cooking = true;
			break;
		}
	}
	update_post_meta( $order_id, 'dinekit_order_status', $cooking ? 'sent' : 'served' );
	$bid = (int) get_post_meta( $order_id, 'dinekit_order_booking', true );
	if ( $bid && 'completed' === (string) get_post_meta( $bid, 'dinekit_status', true ) ) {
		update_post_meta( $bid, 'dinekit_status', 'seated' );
	}
	$table = (int) get_post_meta( $order_id, 'dinekit_order_table_id', true );
	if ( $table && 'dinekit_table' === get_post_type( $table ) ) {
		delete_post_meta( $table, 'dinekit_cleaning' );
	}
}
/**
 * Line uids from a request, cleaned (letters, digits, - and _ only).
 *
 * @param mixed $uids Raw list.
 * @return string[]
 */
function clean_line_uids( $uids ) {
	$out = array();
	foreach ( (array) $uids as $u ) {
		$u = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $u );
		if ( '' !== $u && ! in_array( $u, $out, true ) ) {
			$out[] = $u;
		}
	}
	return array_slice( $out, 0, 200 );
}

/**
 * Line uids already paid for by item on a bill (from its payments).
 *
 * @param int $order_id Order.
 * @return string[]
 */
function paid_line_uids( $order_id ) {
	$out     = array();
	$tenders = json_decode( (string) get_post_meta( $order_id, 'dinekit_order_tenders', true ), true );
	foreach ( (array) $tenders as $t ) {
		foreach ( (array) ( $t['lines'] ?? array() ) as $u ) {
			$out[] = (string) $u;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Other bills still open on the same table as this one.
 *
 * @param int $order_id Order.
 * @return int[]
 */
function other_open_bills( $order_id ) {
	$table = (int) get_post_meta( $order_id, 'dinekit_order_table_id', true );
	if ( ! $table || 'dine_in' !== (string) get_post_meta( $order_id, 'dinekit_order_channel', true ) ) {
		return array();
	}
	$ids  = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 20,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'exclude'        => array( (int) $order_id ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- one id.
			'meta_key'       => 'dinekit_order_table_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => $table, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	$open = array();
	foreach ( $ids as $id ) {
		if ( 'dine_in' === (string) get_post_meta( $id, 'dinekit_order_channel', true )
			&& '1' !== (string) get_post_meta( $id, 'dinekit_order_archived', true )
			&& in_array( (string) get_post_meta( $id, 'dinekit_order_status', true ), array( 'open', 'sent', 'preparing', 'served', 'bill' ), true ) ) {
			$open[] = (int) $id;
		}
	}
	return $open;
}

/**
 * Split some dishes off a dine-in bill: onto a new bill on the same table, or
 * onto another open bill there. Each bill is then paid on its own, with its
 * own tip, payments and receipt.
 *
 * @param int      $id   Bill the dishes leave.
 * @param string[] $uids Line uids to move.
 * @param int      $into Another open bill on the same table (0 = a new bill).
 * @return int|\WP_Error The bill that took the dishes.
 */
function split_tab( $id, $uids, $into = 0 ) {
	$table = (int) get_post_meta( $id, 'dinekit_order_table_id', true );
	if ( $table ) {
		namespace\lock_table( $table );
	}
	$result = namespace\split_tab_locked( (int) $id, namespace\clean_line_uids( $uids ), (int) $into );
	if ( $table ) {
		namespace\unlock_table( $table );
	}
	return $result;
}

/**
 * The body of split_tab(), run while the table is locked.
 *
 * @param int      $id   Bill the dishes leave.
 * @param string[] $uids Line uids to move.
 * @param int      $into Target bill (0 = new).
 * @return int|\WP_Error
 */
function split_tab_locked( $id, $uids, $into ) {
	wp_cache_delete( $id, 'post_meta' );
	$open  = array( 'open', 'sent', 'preparing', 'served', 'bill' );
	$table = (int) get_post_meta( $id, 'dinekit_order_table_id', true );
	if ( 'dine_in' !== (string) get_post_meta( $id, 'dinekit_order_channel', true ) || ! $table
		|| ! in_array( (string) get_post_meta( $id, 'dinekit_order_status', true ), $open, true ) ) {
		return new \WP_Error( 'dinekit_split_stale', __( 'Only an open table bill can be split. Refresh and try again.', 'dinekit' ), array( 'status' => 409 ) );
	}
	// Like merging: split first, then take payment.
	$tenders = json_decode( (string) get_post_meta( $id, 'dinekit_order_tenders', true ), true );
	$payment = (string) get_post_meta( $id, 'dinekit_order_payment', true );
	if ( ( is_array( $tenders ) && count( $tenders ) > 0 )
		|| namespace\adjustments( $id )
		|| (float) get_post_meta( $id, 'dinekit_order_discount', true ) > 0
		|| (float) get_post_meta( $id, 'dinekit_order_tip', true ) > 0
		|| (float) get_post_meta( $id, 'dinekit_order_service', true ) > 0
		|| '' !== (string) get_post_meta( $id, 'dinekit_order_pi', true )
		|| in_array( $payment, array( 'paid', 'authorized', 'pending', 'part_refunded', 'refunded' ), true ) ) {
		return new \WP_Error( 'dinekit_split_paid', __( 'This bill already has a payment, discount, tip or service charge. Split it before taking payment or adding charges.', 'dinekit' ), array( 'status' => 409 ) );
	}
	if ( $into ) {
		wp_cache_delete( $into, 'post_meta' );
		if ( $into === $id || 'dinekit_order' !== get_post_type( $into )
			|| (int) get_post_meta( $into, 'dinekit_order_table_id', true ) !== $table
			|| 'dine_in' !== (string) get_post_meta( $into, 'dinekit_order_channel', true )
			|| ! in_array( (string) get_post_meta( $into, 'dinekit_order_status', true ), $open, true ) ) {
			return new \WP_Error( 'dinekit_split_target', __( 'That bill is no longer open on this table. Refresh and try again.', 'dinekit' ), array( 'status' => 409 ) );
		}
	}
	$raw   = (string) get_post_meta( $id, 'dinekit_order_items', true );
	$lines = json_decode( $raw, true );
	$lines = is_array( $lines ) ? $lines : array();
	$move  = array();
	$keep  = array();
	foreach ( $lines as $li ) {
		if ( isset( $li['uid'] ) && in_array( (string) $li['uid'], $uids, true ) && empty( $li['refunded'] ) ) {
			$move[] = $li;
		} else {
			$keep[] = $li;
		}
	}
	if ( ! $move || count( $move ) !== count( $uids ) ) {
		return new \WP_Error( 'dinekit_split_lines', __( 'Some of those dishes are no longer on this bill. Refresh and try again.', 'dinekit' ), array( 'status' => 409 ) );
	}
	$live = array_filter(
		$keep,
		function ( $li ) {
			return empty( $li['refunded'] );
		}
	);
	if ( ! $live ) {
		return new \WP_Error( 'dinekit_split_all', __( 'Leave at least one dish on this bill. To move the whole bill, use Move or Merge.', 'dinekit' ), array( 'status' => 400 ) );
	}
	if ( ! $into ) {
		$number = namespace\next_number();
		$into   = wp_insert_post(
			array(
				'post_type'   => 'dinekit_order',
				'post_status' => 'publish',
				/* translators: %d: order number. */
				'post_title'  => sprintf( __( 'Order #%d', 'dinekit' ), $number ),
			),
			true
		);
		if ( is_wp_error( $into ) ) {
			return new \WP_Error( 'dinekit_split_save', __( 'Could not start the new bill. Please try again.', 'dinekit' ), array( 'status' => 500 ) );
		}
		update_post_meta( $into, 'dinekit_order_number', $number );
		update_post_meta( $into, 'dinekit_order_channel', 'dine_in' );
		update_post_meta( $into, 'dinekit_order_table_id', $table );
		update_post_meta( $into, 'dinekit_order_source', 'pos' );
		update_post_meta( $into, 'dinekit_order_name', (string) get_post_meta( $id, 'dinekit_order_name', true ) );
		update_post_meta( $into, 'dinekit_order_payment', 'unpaid' );
		update_post_meta( $into, 'dinekit_order_items', '[]' );
		update_post_meta( $into, 'dinekit_order_split_from', $id );
		$bid = (int) get_post_meta( $id, 'dinekit_order_booking', true );
		if ( $bid ) {
			update_post_meta( $into, 'dinekit_order_booking', $bid );
		}
		foreach ( array( 'tax_mode', 'lang' ) as $k ) {
			$v = get_post_meta( $id, 'dinekit_order_' . $k, true );
			if ( '' !== $v ) {
				update_post_meta( $into, 'dinekit_order_' . $k, $v );
			}
		}
	}
	// Compare-and-swap on the source: a QR round landing now must not be lost.
	$keep_total = 0.0;
	foreach ( $keep as $li ) {
		$keep_total += (float) $li['lineTotal'];
	}
	if ( ! update_post_meta( $id, 'dinekit_order_items', wp_slash( wp_json_encode( $keep ) ), $raw ) ) {
		return new \WP_Error( 'dinekit_split_busy', __( 'That bill is busy right now. Please try again in a moment.', 'dinekit' ), array( 'status' => 409 ) );
	}
	update_post_meta( $id, 'dinekit_order_total', number_format( $keep_total, 2, '.', '' ) );
	$target = json_decode( (string) get_post_meta( $into, 'dinekit_order_items', true ), true );
	$merged = array_merge( is_array( $target ) ? $target : array(), $move );
	$total  = 0.0;
	foreach ( $merged as $li ) {
		$total += (float) $li['lineTotal'];
	}
	update_post_meta( $into, 'dinekit_order_items', wp_slash( wp_json_encode( $merged ) ) );
	update_post_meta( $into, 'dinekit_order_total', number_format( $total, 2, '.', '' ) );
	namespace\sync_adjustments( $into );
	// Each bill's status follows its own dishes (still cooking = sent).
	foreach ( array( $id, $into ) as $bill ) {
		$items   = json_decode( (string) get_post_meta( $bill, 'dinekit_order_items', true ), true );
		$cooking = false;
		$fired   = false;
		foreach ( (array) $items as $li ) {
			if ( ! empty( $li['fired'] ) && empty( $li['refunded'] ) ) {
				$fired   = true;
				$cooking = $cooking || 'done' !== ( $li['kstage'] ?? 'new' );
			}
		}
		$st = (string) get_post_meta( $bill, 'dinekit_order_status', true );
		if ( $cooking ) {
			update_post_meta( $bill, 'dinekit_order_status', 'sent' );
		} elseif ( '' === $st || ( ! $fired && 'sent' === $st ) ) {
			update_post_meta( $bill, 'dinekit_order_status', 'open' );
		} elseif ( $fired && 'sent' === $st ) {
			update_post_meta( $bill, 'dinekit_order_status', 'served' );
		}
	}
	$from = (int) get_post_meta( $id, 'dinekit_order_number', true );
	$to   = (int) get_post_meta( $into, 'dinekit_order_number', true );
	$n    = count( $move );
	/* translators: 1: number of dishes, 2: order number. */
	namespace\log_event( $id, sprintf( _n( '%1$d dish moved to bill #%2$d', '%1$d dishes moved to bill #%2$d', $n, 'dinekit' ), $n, $to ) );
	/* translators: 1: number of dishes, 2: order number. */
	namespace\log_event( $into, sprintf( _n( '%1$d dish moved here from bill #%2$d', '%1$d dishes moved here from bill #%2$d', $n, 'dinekit' ), $n, $from ) );
	return (int) $into;
}


/**
 * Is this online order still waiting for its card payment? Such an order is
 * kept off the orders screens and sends no alerts until it is paid, or the
 * guest chooses to pay when they collect.
 *
 * @param int $id Order.
 * @return bool
 */
function awaiting_card_payment( $id ) {
	return '1' === (string) get_post_meta( $id, 'dinekit_order_release_pending', true );
}

/**
 * Let an order that was waiting for payment in: the emails, the kitchen
 * ticket and, with auto-accept, the kitchen. Runs once per order.
 *
 * @param int $id Order.
 * @return bool True when this call released it.
 */
function release_new_order( $id ) {
	if ( ! delete_post_meta( $id, 'dinekit_order_release_pending' ) ) {
		return false; // Already released, or never held back.
	}
	$auto = 'preparing' === (string) get_post_meta( $id, 'dinekit_order_status', true ) && ! namespace\awaiting_acceptance( $id );
	if ( is_readable( DINEKIT_DIR . 'includes/track.php' ) && $auto ) {
		require_once DINEKIT_DIR . 'includes/track.php';
		\DineKit\Track\set_ready( $id, \DineKit\Track\default_ready_ts( $id ) );
	}
	require_once DINEKIT_DIR . 'includes/ordering/emails.php';
	\DineKit\Ordering\Emails\new_order( $id );
	$claimed = $auto && namespace\claim_acceptance( $id );
	if ( $claimed ) {
		/** This action is documented in includes/ordering/ordering.php */
		do_action( 'dinekit_before_accept_order', $id, 'auto' );
	}
	if ( $auto ) {
		\DineKit\Ordering\Emails\printer_ticket( $id );
	}
	if ( $claimed ) {
		namespace\fire_accepted( $id, 'auto' );
	}
	return true;
}

/**
 * Cancel an online order whose card payment never came, after the
 * restaurant's time. A payment that went through in the meantime wins.
 *
 * @param int $id Order.
 * @return void
 */
function expire_unpaid( $id ) {
	$id = (int) $id;
	if ( ! $id || ! namespace\awaiting_card_payment( $id ) || 'pending' !== (string) get_post_meta( $id, 'dinekit_order_payment', true ) ) {
		return;
	}
	$pi = (string) get_post_meta( $id, 'dinekit_order_pi', true );
	if ( '' !== $pi ) {
		require_once DINEKIT_DIR . 'includes/payments.php';
		$cancel = \DineKit\Payments\stripe_post( 'payment_intents/' . rawurlencode( $pi ) . '/cancel', array() );
		if ( is_wp_error( $cancel ) ) {
			// Stripe says it cannot be cancelled: it may have just been paid.
			$now = \DineKit\Payments\stripe_get( 'payment_intents/' . rawurlencode( $pi ) );
			if ( ! is_wp_error( $now ) && in_array( (string) ( $now['status'] ?? '' ), array( 'succeeded', 'requires_capture', 'processing' ), true ) ) {
				return;
			}
		}
	}
	delete_post_meta( $id, 'dinekit_order_release_pending' );
	delete_post_meta( $id, 'dinekit_order_pay_key' );
	update_post_meta( $id, 'dinekit_order_payment', 'expired' );
	update_post_meta( $id, 'dinekit_order_status', 'cancelled' );
	namespace\log_event( $id, __( 'Not paid in time, so the order was cancelled', 'dinekit' ) );
}

/**
 * Daily safety net for expire_unpaid() (WordPress cron can miss a single event).
 *
 * @return void
 */
function expire_unpaid_sweep() {
	$ids = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'date_query'     => array( array( 'before' => '2 hours ago' ) ),
			'meta_key'       => 'dinekit_order_release_pending', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	foreach ( $ids as $id ) {
		namespace\expire_unpaid( $id );
	}
}
