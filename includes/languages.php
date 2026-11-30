<?php
/**
 * Languages: the menu and DineKit's own text in more than one language.
 *
 * The restaurant's menu (dishes, descriptions, sizes, options, sections) stays
 * exactly as it was typed: that is the original. For each extra language the
 * restaurant adds, DineKit keeps a phrase book "original text => translation".
 * A guest who picks that language is shown the translation where one exists
 * and the original where it does not. Nothing else changes: dish ids, option
 * positions, prices, tax, baskets and saved orders all stay in the original.
 *
 * DineKit's own text (buttons, messages, allergen names) gets one extra set of
 * replacements per language, on top of the Wording screen's site-wide set.
 *
 * @package DineKit
 */

namespace DineKit\Languages;

defined( 'ABSPATH' ) || exit;

const OPTION       = 'dinekit_languages';
const TR_PREFIX    = 'dinekit_tr_';
const UI_PREFIX    = 'dinekit_ui_';
const UI_AI_PREFIX = 'dinekit_ui_ai_';
const USER_META    = 'dinekit_ui_lang';
const ORDER_META   = 'dinekit_order_lang';
const BOOKING_META = 'dinekit_booking_lang';
const MAX          = 12;

/**
 * Boot.
 *
 * @return void
 */
function init() {
	// After Wording's own filters (priority 10), so a guest's language wins.
	add_filter( 'gettext_dinekit', __NAMESPACE__ . '\\filter_gettext', 20, 2 );
	add_filter( 'gettext_with_context_dinekit', __NAMESPACE__ . '\\filter_gettext', 20, 2 );
	add_filter( 'ngettext_dinekit', __NAMESPACE__ . '\\filter_ngettext', 20, 4 );
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
	// On init, not wp_enqueue_scripts: block themes render the menu before the head.
	add_action( 'init', __NAMESPACE__ . '\\register_frontend' );
	// A guest's own language for what public forms answer (errors, thanks).
	add_filter( 'rest_post_dispatch', __NAMESPACE__ . '\\translate_public_answer', 20, 3 );
}

/**
 * Register the small script behind the menu page's language links.
 *
 * @return void
 */
function register_frontend() {
	wp_register_script( 'dinekit-lang', DINEKIT_URL . 'assets/js/dinekit-lang.js', array(), DINEKIT_VERSION, true );
}

/*
 * ---------------------------------------------------------------------------
 * Settings
 * ---------------------------------------------------------------------------
 */

/**
 * A clean language code ("de", "zh", "pt-br"), or '' when malformed.
 *
 * @param mixed $code Raw code.
 * @return string
 */
function clean_code( $code ) {
	$code = is_scalar( $code ) ? strtolower( trim( (string) $code ) ) : '';
	$code = str_replace( '_', '-', $code );
	return preg_match( '/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $code ) ? $code : '';
}

/**
 * The saved language settings.
 *
 * @param bool $fresh Bypass the per-request cache (after a save).
 * @return array{selector:bool,first:string,sourceName:string,staff:string,kitchen:string,receipt:string,languages:array<string,array{code:string,name:string,guest:bool,builtin:bool}>}
 */
function config( $fresh = false ) {
	static $cache = null;
	if ( null !== $cache && ! $fresh ) {
		return $cache;
	}
	$raw   = get_option( OPTION, array() );
	$raw   = is_array( $raw ) ? $raw : array();
	$langs = array();
	foreach ( isset( $raw['languages'] ) && is_array( $raw['languages'] ) ? $raw['languages'] : array() as $row ) {
		$code = clean_code( is_array( $row ) && isset( $row['code'] ) ? $row['code'] : '' );
		if ( '' === $code || isset( $langs[ $code ] ) || count( $langs ) >= MAX ) {
			continue;
		}
		$name           = isset( $row['name'] ) ? trim( (string) $row['name'] ) : '';
		$langs[ $code ] = array(
			'code'    => $code,
			'name'    => '' !== $name ? $name : strtoupper( $code ),
			'guest'   => ! empty( $row['guest'] ),
			'builtin' => ! empty( $row['builtin'] ),
		);
	}
	$staff   = isset( $raw['staff'] ) ? clean_code( $raw['staff'] ) : '';
	$kitchen = isset( $raw['kitchen'] ) ? clean_code( $raw['kitchen'] ) : '';
	$receipt = isset( $raw['receipt'] ) ? clean_code( $raw['receipt'] ) : '';
	if ( isset( $raw['receipt'] ) && 'guest' === $raw['receipt'] ) {
		$receipt = 'guest';
	} elseif ( ! isset( $langs[ $receipt ] ) ) {
		$receipt = '';
	}
	$cache = array(
		'selector'   => ! isset( $raw['selector'] ) || ! empty( $raw['selector'] ),
		'first'      => isset( $raw['first'] ) && 'auto' === $raw['first'] ? 'auto' : 'source',
		'sourceName' => isset( $raw['sourceName'] ) ? (string) $raw['sourceName'] : '',
		'staff'      => isset( $langs[ $staff ] ) ? $staff : '',
		// The language dishes are shown in on the Kitchen Display and kitchen
		// tickets ('' = as the menu was written).
		'kitchen'    => isset( $langs[ $kitchen ] ) ? $kitchen : '',
		// The language of printed receipts: '' = the restaurant's own, 'guest' =
		// the one the guest ordered in, or a language code.
		'receipt'    => $receipt,
		'languages'  => $langs,
	);
	return $cache;
}

/**
 * Run something in one language (emails to a guest, say) and put the
 * request's own language back afterwards, whatever happens.
 *
 * @param string   $code Language code ('' = the original).
 * @param callable $work What to run.
 * @return mixed Whatever $work returns.
 */
function with_language( $code, $work ) {
	$before = current();
	$code   = clean_code( $code );
	if ( $code === $before || ( '' !== $code && ! isset( config()['languages'][ $code ] ) ) ) {
		return $work();
	}
	current( $code );
	try {
		return $work();
	} finally {
		current( $before );
	}
}

/**
 * The kitchen's language ('' = the menu as written).
 *
 * @return string
 */
function kitchen_language() {
	return (string) config()['kitchen'];
}

/**
 * A dish name, size or option in the kitchen's language. For the Kitchen
 * Display, kitchen tickets and printing integrations. Falls back to the
 * original wherever there is no translation.
 *
 * @param string $text Text as stored on the order (the menu's own wording).
 * @return string
 */
function kitchen_text( $text ) {
	$code = kitchen_language();
	return '' === $code ? (string) $text : tr( (string) $text, $code );
}

/**
 * An order's lines with the kitchen's wording: title, priceLabel and the
 * labels of chosen and removed options are translated; everything else
 * (quantities, prices, ids, notes) is untouched. For printing integrations.
 *
 * @param int $order_id Order id.
 * @return array<int,array<string,mixed>>
 */
function kitchen_items( $order_id ) {
	$items = json_decode( (string) get_post_meta( (int) $order_id, 'dinekit_order_items', true ), true );
	$items = is_array( $items ) ? $items : array();
	if ( '' === kitchen_language() ) {
		return $items;
	}
	foreach ( $items as $i => $line ) {
		foreach ( array( 'title', 'priceLabel' ) as $key ) {
			if ( isset( $line[ $key ] ) && is_string( $line[ $key ] ) ) {
				$items[ $i ][ $key ] = kitchen_text( $line[ $key ] );
			}
		}
		foreach ( isset( $line['chosen'] ) && is_array( $line['chosen'] ) ? $line['chosen'] : array() as $ci => $chosen ) {
			foreach ( array( 'label', 'group' ) as $key ) {
				if ( isset( $chosen[ $key ] ) && is_string( $chosen[ $key ] ) ) {
					$items[ $i ]['chosen'][ $ci ][ $key ] = kitchen_text( $chosen[ $key ] );
				}
			}
		}
		foreach ( isset( $line['removed'] ) && is_array( $line['removed'] ) ? $line['removed'] : array() as $ri => $removed ) {
			if ( is_string( $removed ) ) {
				$items[ $i ]['removed'][ $ri ] = kitchen_text( $removed );
			}
		}
	}
	return $items;
}

/**
 * The words on an order that read differently in the kitchen's language:
 * original => kitchen wording. Empty when no kitchen language is chosen.
 *
 * @param array<int,array<string,mixed>> $items Order lines as stored.
 * @return array<string,string>
 */
function kitchen_words( $items ) {
	if ( '' === kitchen_language() ) {
		return array();
	}
	$out  = array();
	$note = static function ( $text ) use ( &$out ) {
		if ( is_string( $text ) && '' !== $text && ! isset( $out[ $text ] ) ) {
			$to = kitchen_text( $text );
			if ( $to !== $text ) {
				$out[ $text ] = $to;
			}
		}
	};
	foreach ( is_array( $items ) ? $items : array() as $line ) {
		$note( $line['title'] ?? '' );
		$note( $line['priceLabel'] ?? '' );
		foreach ( isset( $line['chosen'] ) && is_array( $line['chosen'] ) ? $line['chosen'] : array() as $chosen ) {
			$note( $chosen['label'] ?? '' );
		}
		foreach ( isset( $line['removed'] ) && is_array( $line['removed'] ) ? $line['removed'] : array() as $removed ) {
			$note( $removed );
		}
	}
	return $out;
}

/**
 * Remember which language a guest booked in, so their emails use it.
 *
 * @param int   $booking_id Booking id.
 * @param mixed $code       Raw code from the booking page.
 * @return void
 */
function remember_booking_language( $booking_id, $code ) {
	$code = clean_guest_code( $code );
	if ( '' !== $code && $booking_id ) {
		update_post_meta( (int) $booking_id, BOOKING_META, $code );
	}
}

/**
 * The language to write to the guest of an order or booking in ('' = the
 * original). Only a language guests can still choose.
 *
 * @param int $post_id Order or booking id.
 * @return string
 */
function guest_language_of( $post_id ) {
	$key = 'dinekit_booking' === get_post_type( (int) $post_id ) ? BOOKING_META : ORDER_META;
	return clean_guest_code( get_post_meta( (int) $post_id, $key, true ) );
}

/**
 * One of DineKit's own messages, as shown in the restaurant's language, put
 * into a guest language. Messages with a name, time or number in them are
 * recognised by their pattern. Anything not recognised is returned as it is.
 *
 * @param string $message Message as produced in the restaurant's language.
 * @param string $code    Guest language.
 * @return string
 */
function guest_message( $message, $code ) {
	$message = (string) $message;
	$map     = '' === $code ? array() : ui_map( $code );
	if ( ! $map || '' === trim( $message ) ) {
		return $message;
	}
	$patterns = array();
	foreach ( $map as $source => $to ) {
		// The phrase as this site shows it (its own language file and Wording).
		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.LowLevelTranslationFunction -- a stored source phrase, looked up on purpose.
		$shown = translate( $source, 'dinekit' );
		if ( $shown === $message ) {
			return $to;
		}
		if ( false !== strpos( $shown, '%' ) ) {
			$patterns[] = array( $shown, $to );
		}
	}
	foreach ( $patterns as $pair ) {
		// Turn "Order #%1$s is ready at %2$s" into a pattern and read the values back.
		$order = array();
		$next  = 0;
		$regex = preg_replace_callback(
			'/%(?:(\d+)\\\\\$)?[sdf]/',
			static function ( $m ) use ( &$order, &$next ) {
				$order[] = isset( $m[1] ) && '' !== $m[1] ? (int) $m[1] : ++$next;
				return '(.+?)';
			},
			preg_quote( str_replace( '%%', '%', $pair[0] ), '/' )
		);
		if ( ! $order || ! preg_match( '/^' . $regex . '$/su', $message, $found ) ) {
			continue;
		}
		$args = array();
		foreach ( $order as $i => $position ) {
			$args[ $position - 1 ] = $found[ $i + 1 ];
		}
		ksort( $args );
		if ( array_keys( $args ) !== range( 0, count( $args ) - 1 ) || preg_match_all( '/%(?:\d+\$)?[sdf]/', $pair[1] ) > count( $args ) ) {
			continue;
		}
		// Values are put back as text, whatever the placeholder type was.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a mistyped translation must not break the answer.
		$out = @vsprintf( preg_replace( '/%((?:\d+\$)?)[df]/', '%$1s', $pair[1] ), $args );
		if ( is_string( $out ) && '' !== $out ) {
			return $out;
		}
	}
	return $message;
}

/**
 * What a public form answers (an error, a thank-you), in the guest's language.
 * Only for the public ordering, booking, event and feedback routes, and only
 * when the page sent a language guests can choose. The order or booking
 * itself has already been saved in the restaurant's own language.
 *
 * @param \WP_REST_Response|\WP_HTTP_Response|\WP_Error $response Answer.
 * @param \WP_REST_Server                               $server   Server.
 * @param \WP_REST_Request                              $request  Request.
 * @return mixed
 */
function translate_public_answer( $response, $server, $request ) {
	unset( $server );
	if ( ! ( $response instanceof \WP_HTTP_Response ) || ! ( $request instanceof \WP_REST_Request ) || 'POST' !== $request->get_method() ) {
		return $response;
	}
	if ( ! preg_match( '#^/dinekit/v1/(checkout|book|table-order/|event/|feedback/)#', (string) $request->get_route() ) ) {
		return $response;
	}
	$code = clean_guest_code( $request->get_param( 'lang' ) );
	$data = $response->get_data();
	if ( '' === $code || ! is_array( $data ) || empty( $data['message'] ) || ! is_string( $data['message'] ) ) {
		return $response;
	}
	$data['message'] = guest_message( $data['message'], $code );
	$response->set_data( $data );
	return $response;
}

/**
 * What the guest's selector calls the restaurant's own language.
 *
 * @return string
 */
function source_name() {
	$c = config();
	if ( '' !== $c['sourceName'] ) {
		return $c['sourceName'];
	}
	return strtoupper( substr( (string) get_locale(), 0, 2 ) );
}

/**
 * The languages a guest can choose (switched on for guests), code => name.
 * Empty when the selector is off.
 *
 * @return array<string,string>
 */
function guest_languages() {
	$c = config();
	if ( ! $c['selector'] ) {
		return array();
	}
	$out = array();
	foreach ( $c['languages'] as $code => $row ) {
		if ( $row['guest'] ) {
			$out[ $code ] = $row['name'];
		}
	}
	return $out;
}

/**
 * Is this language written right to left?
 *
 * @param string $code Language code.
 * @return bool
 */
function is_rtl( $code ) {
	return in_array( substr( (string) $code, 0, 2 ), array( 'ar', 'he', 'fa', 'ur', 'ps', 'dv', 'yi' ), true );
}

/*
 * ---------------------------------------------------------------------------
 * The language of this request
 * ---------------------------------------------------------------------------
 */

/**
 * The guest language this request is being shown in ('' = the original).
 *
 * Read from ?dinekit_lang=xx on public pages and public reads only. Staff
 * screens, and every request that saves something, run in the restaurant's
 * own language, so orders, kitchen tickets and receipts never change language.
 *
 * @param string|null $force Set the language for the rest of this request ('' = original).
 * @return string
 */
function current( $force = null ) {
	static $code = null;
	if ( null !== $force ) {
		$code = '' === $force ? '' : ( isset( config()['languages'][ $force ] ) ? $force : '' );
		return $code;
	}
	if ( null !== $code ) {
		return $code;
	}
	$code = '';
	if ( is_admin() ) {
		return $code;
	}
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		return $code;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read; picks a display language only.
	$asked = isset( $_GET['dinekit_lang'] ) ? clean_code( sanitize_text_field( wp_unslash( $_GET['dinekit_lang'] ) ) ) : '';
	if ( '' !== $asked && isset( guest_languages()[ $asked ] ) ) {
		$code = $asked;
	}
	return $code;
}

/**
 * A guest-supplied language code, kept only when it is one guests can choose.
 *
 * @param mixed $code Raw code.
 * @return string
 */
function clean_guest_code( $code ) {
	$code = clean_code( $code );
	return '' !== $code && isset( guest_languages()[ $code ] ) ? $code : '';
}

/**
 * Remember which language the guest was reading when they placed an order.
 * For staff information only: the order itself stays in the original.
 *
 * @param int   $order_id Order id.
 * @param mixed $code     Raw code from the order page.
 * @return void
 */
function remember_order_language( $order_id, $code ) {
	$code = clean_guest_code( $code );
	if ( '' !== $code && $order_id ) {
		update_post_meta( (int) $order_id, ORDER_META, $code );
	}
}

/**
 * The language an order was placed in, for the order API (null = original).
 *
 * @param int $order_id Order id.
 * @return array{code:string,name:string}|null
 */
function order_language( $order_id ) {
	$code = clean_code( get_post_meta( (int) $order_id, ORDER_META, true ) );
	if ( '' === $code ) {
		return null;
	}
	$langs = config()['languages'];
	return array(
		'code' => $code,
		'name' => isset( $langs[ $code ] ) ? $langs[ $code ]['name'] : strtoupper( $code ),
	);
}

/*
 * ---------------------------------------------------------------------------
 * Menu content: the phrase book
 * ---------------------------------------------------------------------------
 */

/**
 * Stable id of a piece of original text.
 *
 * @param string $text Original text.
 * @return string
 */
function phrase_id( $text ) {
	return substr( md5( trim( (string) $text ) ), 0, 16 );
}

/**
 * One language's phrase book: id => { s: original, t: translation, ai: 0|1, k: kind }.
 *
 * @param string $code  Language code.
 * @param bool   $fresh Bypass the per-request cache.
 * @return array<string,array{s:string,t:string,ai:int,k:string}>
 */
function phrases( $code, $fresh = false ) {
	static $cache = array();
	if ( isset( $cache[ $code ] ) && ! $fresh ) {
		return $cache[ $code ];
	}
	$raw = get_option( TR_PREFIX . $code, array() );
	$out = array();
	foreach ( is_array( $raw ) ? $raw : array() as $id => $row ) {
		if ( is_array( $row ) && isset( $row['t'] ) && '' !== (string) $row['t'] ) {
			$out[ (string) $id ] = array(
				's'  => isset( $row['s'] ) ? (string) $row['s'] : '',
				't'  => (string) $row['t'],
				'ai' => empty( $row['ai'] ) ? 0 : 1,
				'k'  => isset( $row['k'] ) ? (string) $row['k'] : '',
			);
		}
	}
	$cache[ $code ] = $out;
	return $out;
}

/**
 * Save one language's phrase book.
 *
 * @param string                           $code Language code.
 * @param array<string,array<string,mixed>> $book Phrase book.
 * @return void
 */
function save_phrases( $code, $book ) {
	// Not autoloaded: only read when a guest picks this language.
	update_option( TR_PREFIX . $code, $book, false );
	phrases( $code, true );
}

/**
 * A piece of the restaurant's own menu text in the guest's language.
 * Falls back to the original when there is no translation.
 *
 * @param string      $text Original text.
 * @param string|null $code Language code (default: this request's language).
 * @return string
 */
function tr( $text, $code = null ) {
	$code = null === $code ? current() : $code;
	$text = (string) $text;
	if ( '' === $code || '' === trim( $text ) ) {
		return $text;
	}
	$book = phrases( $code );
	$id   = phrase_id( $text );
	return isset( $book[ $id ] ) ? $book[ $id ]['t'] : $text;
}

/**
 * Translate an orderable menu (see Ordering\orderable_menu) for display.
 * Only words change: ids, positions and prices are left exactly as they are.
 *
 * @param array<int,array<string,mixed>> $menu Sections with items.
 * @param string|null                    $code Language code (default: this request's language).
 * @return array<int,array<string,mixed>>
 */
function translate_menu( $menu, $code = null ) {
	$code = null === $code ? current() : $code;
	if ( '' === $code ) {
		return $menu;
	}
	foreach ( $menu as $si => $section ) {
		// The unsectioned tail is DineKit's own word ("More"), already translated.
		if ( ! empty( $section['id'] ) && isset( $section['name'] ) ) {
			$menu[ $si ]['name'] = tr( $section['name'], $code );
		}
		foreach ( isset( $section['items'] ) ? (array) $section['items'] : array() as $ii => $item ) {
			$item['title'] = tr( isset( $item['title'] ) ? $item['title'] : '', $code );
			$item['desc']  = tr( isset( $item['desc'] ) ? $item['desc'] : '', $code );
			if ( isset( $item['badge'] ) ) {
				// The colour slot stays with the restaurant's own wording (badgeHue).
				$item['badge'] = tr( $item['badge'], $code );
			}
			foreach ( isset( $item['prices'] ) ? (array) $item['prices'] : array() as $pi => $price ) {
				if ( isset( $price['label'] ) ) {
					$item['prices'][ $pi ]['label'] = tr( $price['label'], $code );
				}
			}
			foreach ( isset( $item['modifiers'] ) ? (array) $item['modifiers'] : array() as $gi => $group ) {
				if ( isset( $group['name'] ) ) {
					$item['modifiers'][ $gi ]['name'] = tr( $group['name'], $code );
				}
				foreach ( isset( $group['options'] ) ? (array) $group['options'] : array() as $oi => $opt ) {
					if ( isset( $opt['label'] ) ) {
						$item['modifiers'][ $gi ]['options'][ $oi ]['label'] = tr( $opt['label'], $code );
					}
				}
			}
			$menu[ $si ]['items'][ $ii ] = $item;
		}
	}
	return $menu;
}

/**
 * The kinds of menu text, in the order the screen lists them.
 *
 * @return array<string,string>
 */
function kinds() {
	return array(
		'dish'    => __( 'Dish names', 'dinekit' ),
		'desc'    => __( 'Descriptions', 'dinekit' ),
		'section' => __( 'Sections and menus', 'dinekit' ),
		'size'    => __( 'Sizes', 'dinekit' ),
		'option'  => __( 'Options', 'dinekit' ),
		'label'   => __( 'Badges, dietary and allergens', 'dinekit' ),
	);
}

/**
 * Every piece of translatable menu text, found by reading the live menu.
 *
 * The same words used in several places (a size called "Large", an option
 * shared by many dishes) appear once and are translated once.
 *
 * @param bool $fresh Read the menu again (it changed during this request).
 * @return array<string,array{id:string,text:string,kind:string,where:string,uses:int,sensitive:bool}>
 */
function content_rows( $fresh = false ) {
	static $rows = null;
	if ( null !== $rows && ! $fresh ) {
		return $rows;
	}
	$rows = array();
	$add  = static function ( $text, $kind, $where, $sensitive = false ) use ( &$rows ) {
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return;
		}
		$id = phrase_id( $text );
		if ( isset( $rows[ $id ] ) ) {
			++$rows[ $id ]['uses'];
			if ( $sensitive ) {
				$rows[ $id ]['sensitive'] = true;
			}
			return;
		}
		$rows[ $id ] = array(
			'id'        => $id,
			'text'      => $text,
			'kind'      => $kind,
			'where'     => (string) $where,
			'uses'      => 1,
			'sensitive' => (bool) $sensitive,
		);
	};

	require_once DINEKIT_DIR . 'includes/items.php';
	require_once DINEKIT_DIR . 'includes/meta.php';
	require_once DINEKIT_DIR . 'includes/post-types.php';

	foreach ( array( 'dinekit_menu', 'dinekit_section' ) as $taxonomy ) {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$add( $term->name, 'section', 'dinekit_menu' === $taxonomy ? __( 'Menu name', 'dinekit' ) : __( 'Section name', 'dinekit' ) );
			if ( 'dinekit_section' === $taxonomy && '' !== trim( (string) $term->description ) ) {
				/* translators: %s: the name of a menu section. */
				$add( wp_strip_all_tags( $term->description ), 'section', sprintf( __( 'Text under the section %s', 'dinekit' ), $term->name ) );
			}
		}
	}

	$query = new \WP_Query(
		array(
			'post_type'      => 'dinekit_menu_item',
			'post_status'    => 'publish',
			'posts_per_page' => 2000,
			'orderby'        => 'menu_order',
			'order'          => 'ASC',
			'no_found_rows'  => true,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query'     => \DineKit\Items\exclude_archived_meta_query(),
		)
	);
	foreach ( $query->posts as $post ) {
		$title = (string) $post->post_title;
		$add( $title, 'dish', __( 'Dish name', 'dinekit' ) );
		/* translators: %s: a dish name. */
		$add( wp_strip_all_tags( (string) $post->post_content ), 'desc', sprintf( __( 'Description of %s', 'dinekit' ), $title ) );
		$add( get_post_meta( $post->ID, 'dinekit_badge', true ), 'label', __( 'Badge', 'dinekit' ) );
		$prices = get_post_meta( $post->ID, 'dinekit_prices', true );
		foreach ( is_array( $prices ) ? $prices : array() as $price ) {
			if ( is_array( $price ) && isset( $price['label'] ) ) {
				$add( $price['label'], 'size', __( 'Size or price label', 'dinekit' ) );
			}
		}
		$mods = get_post_meta( $post->ID, 'dinekit_modifiers', true );
		foreach ( is_array( $mods ) ? $mods : array() as $group ) {
			if ( is_array( $group ) && ! isset( $group['ref'] ) ) {
				add_group_rows( $add, $group );
			}
		}
	}
	foreach ( \DineKit\Meta\option_groups() as $group ) {
		add_group_rows( $add, $group );
	}

	// Dietary labels and allergens the restaurant named itself. The built-in
	// ones are DineKit's own text and live with the rest of it.
	foreach ( array( 'dinekit_dietary', 'dinekit_allergen' ) as $taxonomy ) {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! is_builtin_term( $term ) ) {
				$add( $term->name, 'label', 'dinekit_allergen' === $taxonomy ? __( 'Allergen', 'dinekit' ) : __( 'Dietary label', 'dinekit' ), true );
			}
		}
	}

	require_once DINEKIT_DIR . 'includes/wording.php';
	foreach ( $rows as $id => $row ) {
		if ( ! $row['sensitive'] && \DineKit\Wording\is_sensitive( $row['text'] ) ) {
			$rows[ $id ]['sensitive'] = true;
		}
	}
	return $rows;
}

/**
 * Add one option group's name and option labels to the list.
 *
 * @param callable            $add   Collector.
 * @param array<string,mixed> $group Option group.
 * @return void
 */
function add_group_rows( $add, $group ) {
	$name = isset( $group['name'] ) ? (string) $group['name'] : '';
	$add( $name, 'option', __( 'Name of a group of options', 'dinekit' ) );
	foreach ( isset( $group['options'] ) && is_array( $group['options'] ) ? $group['options'] : array() as $opt ) {
		if ( is_array( $opt ) && isset( $opt['label'] ) ) {
			/* translators: %s: the name of a group of options, e.g. Sauce. */
			$add( $opt['label'], 'option', '' !== $name ? sprintf( __( 'Option in %s', 'dinekit' ), $name ) : __( 'Option', 'dinekit' ) );
		}
	}
}

/**
 * Is this allergen/dietary term one of DineKit's own, still carrying its
 * built-in name? Those are shown through DineKit's own text.
 *
 * @param \WP_Term $term Term.
 * @return bool
 */
function is_builtin_term( $term ) {
	$seeded = \DineKit\PostTypes\seeded_term_names( $term->taxonomy );
	if ( ! isset( $seeded[ $term->slug ] ) ) {
		return false;
	}
	$labels = 'dinekit_allergen' === $term->taxonomy ? \DineKit\PostTypes\uk_allergens() : \DineKit\PostTypes\default_dietary();
	return isset( $labels[ $term->slug ] ) && ( $term->name === $seeded[ $term->slug ] || $term->name === $labels[ $term->slug ] );
}

/**
 * The menu text for one language, each row with its translation and status:
 * "done", "new" (never translated) or "review" (the original was changed, and
 * `prev` holds what the old wording was translated to).
 *
 * @param string $code Language code.
 * @return array<int,array<string,mixed>>
 */
function content_for( $code ) {
	$rows = content_rows();
	$book = phrases( $code );

	$pairs = reworded( $rows, $book );

	$out = array();
	foreach ( $rows as $id => $row ) {
		$row['t']      = '';
		$row['ai']     = false;
		$row['status'] = 'new';
		$row['prev']   = '';
		$row['prevOf'] = '';
		if ( isset( $book[ $id ] ) ) {
			$row['t']      = $book[ $id ]['t'];
			$row['ai']     = (bool) $book[ $id ]['ai'];
			$row['status'] = 'done';
		} elseif ( isset( $pairs[ $id ] ) ) {
			$row['status'] = 'review';
			$row['prev']   = $book[ $pairs[ $id ] ]['t'];
			$row['prevOf'] = $book[ $pairs[ $id ] ]['s'];
		}
		if ( ! $row['sensitive'] && '' !== $row['t'] && \DineKit\Wording\is_sensitive( $row['t'] ) ) {
			$row['sensitive'] = true;
		}
		$out[] = $row;
	}
	return $out;
}

/**
 * Pair each reworded phrase with the translation of its earlier wording.
 *
 * When the original text of a dish is edited, its old translation is left
 * without an owner. It is offered to the one untranslated phrase of the same
 * kind that reads most like the old original, and only when the two are close
 * enough to be the same phrase edited. Each old translation is offered once.
 *
 * @param array<string,array<string,mixed>> $rows Live menu text.
 * @param array<string,array<string,mixed>> $book One language's phrase book.
 * @return array<string,string> Row id => id of the old translation.
 */
function reworded( $rows, $book ) {
	$old = array();
	foreach ( $book as $id => $entry ) {
		if ( ! isset( $rows[ $id ] ) && '' !== $entry['s'] ) {
			$old[ $id ] = $entry;
		}
	}
	if ( ! $old ) {
		return array();
	}
	$old    = array_slice( $old, 0, 200, true );
	$scores = array();
	foreach ( $rows as $id => $row ) {
		if ( isset( $book[ $id ] ) ) {
			continue;
		}
		$text = mb_strtolower( $row['text'] );
		$len  = max( 1, strlen( $text ) );
		foreach ( $old as $oid => $entry ) {
			if ( '' !== $entry['k'] && $entry['k'] !== $row['kind'] ) {
				continue;
			}
			$was   = mb_strtolower( $entry['s'] );
			$ratio = strlen( $was ) / $len;
			if ( $ratio < 0.4 || $ratio > 2.5 ) {
				continue;
			}
			$pct = 0.0;
			similar_text( $text, $was, $pct );
			if ( $pct >= 60.0 ) {
				$scores[] = array( $pct, (string) $id, (string) $oid );
			}
		}
	}
	usort(
		$scores,
		static function ( $x, $y ) {
			return $y[0] <=> $x[0];
		}
	);
	$pairs = array();
	$taken = array();
	foreach ( $scores as $score ) {
		if ( isset( $pairs[ $score[1] ] ) || isset( $taken[ $score[2] ] ) ) {
			continue;
		}
		$pairs[ $score[1] ] = $score[2];
		$taken[ $score[2] ] = true;
	}
	return $pairs;
}

/**
 * Save hand-typed translations of menu text.
 *
 * @param string               $code    Language code.
 * @param array<string,string> $changes Row id => translation ('' removes it).
 * @param bool                 $ai      True when the text came from the AI.
 * @return int How many rows were changed.
 */
function save_content( $code, $changes, $ai = false ) {
	$rows  = content_rows();
	$book  = phrases( $code, true );
	$count = 0;
	$pairs = reworded( $rows, $book );
	foreach ( (array) $changes as $id => $text ) {
		$id = (string) $id;
		if ( ! isset( $rows[ $id ] ) || ! is_scalar( $text ) ) {
			continue;
		}
		$text = 'desc' === $rows[ $id ]['kind'] ? sanitize_textarea_field( (string) $text ) : sanitize_text_field( (string) $text );
		$text = trim( $text );
		if ( '' === $text ) {
			if ( isset( $book[ $id ] ) ) {
				unset( $book[ $id ] );
				++$count;
			}
			continue;
		}
		if ( isset( $book[ $id ] ) && $book[ $id ]['t'] === $text && (bool) $book[ $id ]['ai'] === (bool) $ai ) {
			continue;
		}
		// Translating a reworded phrase retires the old translation it replaces.
		if ( ! isset( $book[ $id ] ) && isset( $pairs[ $id ] ) ) {
			unset( $book[ $pairs[ $id ] ] );
		}
		$book[ $id ] = array(
			's'  => $rows[ $id ]['text'],
			't'  => $text,
			'ai' => $ai ? 1 : 0,
			'k'  => $rows[ $id ]['kind'],
		);
		++$count;
	}
	if ( $count ) {
		save_phrases( $code, $book );
	}
	return $count;
}

/*
 * ---------------------------------------------------------------------------
 * DineKit's own text, per language
 * ---------------------------------------------------------------------------
 */

/**
 * One language's replacements for DineKit's own text: English => translation.
 *
 * @param string $code  Language code.
 * @param bool   $fresh Bypass the per-request cache.
 * @return array<string,string>
 */
function ui_map( $code, $fresh = false ) {
	static $cache = array();
	if ( isset( $cache[ $code ] ) && ! $fresh ) {
		return $cache[ $code ];
	}
	require_once DINEKIT_DIR . 'includes/wording.php';
	$cache[ $code ] = \DineKit\Wording\read_map( UI_PREFIX . $code );
	return $cache[ $code ];
}

/**
 * Phrases in a language whose wording is still exactly what the AI wrote.
 *
 * @param string $code Language code.
 * @return array<string,string>
 */
function ui_ai_made( $code ) {
	require_once DINEKIT_DIR . 'includes/wording.php';
	$made = \DineKit\Wording\read_map( UI_AI_PREFIX . $code );
	$map  = ui_map( $code );
	$live = array();
	foreach ( is_array( $made ) ? $made : array() as $from => $to ) {
		if ( isset( $map[ $from ] ) && $map[ $from ] === $to ) {
			$live[ $from ] = $to;
		}
	}
	return $live;
}

/**
 * Is this language DineKit's own built-in English? Then anything not reworded
 * for it shows the built-in English, not the restaurant's main wording.
 *
 * @param string $code Language code.
 * @return bool
 */
function is_builtin( $code ) {
	$langs = config()['languages'];
	return isset( $langs[ $code ] ) && $langs[ $code ]['builtin'];
}

/**
 * Gettext filter: DineKit's own text in the guest's language.
 *
 * @param string $translation Current text (after the Wording screen's changes).
 * @param string $text        English source.
 * @return string
 */
function filter_gettext( $translation, $text ) {
	$code = current();
	if ( '' === $code ) {
		return $translation;
	}
	$map = ui_map( $code );
	if ( isset( $map[ $text ] ) ) {
		return $map[ $text ];
	}
	return is_builtin( $code ) ? $text : $translation;
}

/**
 * Plural gettext filter: each form is its own phrase, as on the Wording screen.
 *
 * @param string $translation Current text.
 * @param string $single      English singular.
 * @param string $plural      English plural.
 * @param int    $number      Count.
 * @return string
 */
function filter_ngettext( $translation, $single, $plural, $number ) {
	return filter_gettext( $translation, 1 === (int) $number ? $single : $plural );
}

/**
 * Phrases that used to share one English word with another meaning, and the
 * word each one was. Until the new phrase is translated (or reworded), the old
 * wording is used, so nothing turns back into English after an update.
 */
const SPLIT_PHRASES = array(
	'Change due'        => 'Change',
	'Back of house'     => 'Back',
	'Open for business' => 'Open',
	'Mark as open'      => 'Open',
	'Mark as closed'    => 'Close',
	'Font size'         => 'Size',
	'Group size'        => 'Size',
	'Dish size'         => 'Size',
	'Live mode'         => 'Live',
	'Create new'        => 'New',
	'Mark ready'        => 'Ready',
);

/**
 * Every phrase printed on a receipt (src/lib/printReceipt.js and what it uses).
 */
const RECEIPT_PHRASES = array(
	'Receipt no. %s',
	'Payment receipt',
	'Share of the bill',
	'Paid',
	'COPY',
	'Service',
	'Tip',
	'Discount',
	'Discount %s%%',
	'Complimentary: %1$s× %2$s',
	'Loyalty points',
	'Loyalty points (%s pts)',
	'Tax',
	'Cash rounding',
	'Receipt #%s',
	'Receipt',
	'Order #%s',
	'Total',
	'Change due',
	'Thank you!',
	'Registered office: %s',
	'Company no. %s',
	'VAT / tax no. %s',
	'Rate',
	'Net',
	'Gross',
	'Total tax',
	'Tax added to prices.',
	'Prices include tax.',
	'Cash',
	'Card',
	'Voucher',
	'Comp',
	'Account',
	'Customer complaint',
	'Food quality',
	'Wrong item',
	'Staff mistake',
	'Order cancelled',
	'Promotion',
	'Other',
	'Printed from DineKit',
);

/**
 * The staff screens' words in one language ('' = the main wording).
 *
 * @param string $code Language code.
 * @return array<string,string>
 */
function words_for( $code ) {
	require_once DINEKIT_DIR . 'includes/wording.php';
	$map = \DineKit\Wording\overrides();
	if ( '' !== $code ) {
		// array_replace, not array_merge: a numeric phrase such as "86" is an integer
		// key, and array_merge would renumber it and lose its translation.
		$map = is_builtin( $code ) ? ui_map( $code ) : array_replace( $map, ui_map( $code ) );
	}
	foreach ( SPLIT_PHRASES as $phrase => $was ) {
		if ( ! isset( $map[ $phrase ] ) && isset( $map[ $was ] ) ) {
			$map[ $phrase ] = $map[ $was ];
		}
	}
	return $map;
}

/**
 * The language of one order's printed receipt ('' = the restaurant's own).
 *
 * @param int $order_id Order id (0 = no order).
 * @return string
 */
function receipt_language( $order_id = 0 ) {
	$c = config();
	if ( 'guest' !== $c['receipt'] ) {
		return $c['receipt'];
	}
	$guest = $order_id ? order_language( $order_id ) : null;
	return $guest && isset( $c['languages'][ $guest['code'] ] ) ? $guest['code'] : '';
}

/**
 * What the screens need to print receipts in their own language.
 *
 * @return array{lang:string,words:array<string,object>}
 */
function receipt_boot() {
	$c     = config();
	$codes = array( '' );
	if ( 'guest' === $c['receipt'] ) {
		$codes = array_merge( $codes, array_map( 'strval', array_keys( $c['languages'] ) ) );
	} elseif ( '' !== $c['receipt'] ) {
		$codes[] = $c['receipt'];
	}
	$words = array();
	$keep  = array_flip( RECEIPT_PHRASES );
	foreach ( $codes as $code ) {
		$words[ '' === $code ? '_main' : $code ] = (object) array_intersect_key( words_for( $code ), $keep );
	}
	return array(
		'lang'  => receipt_language(),
		'words' => $words,
	);
}

/**
 * Dish names and sizes on an order that read differently on its receipt.
 *
 * @param int                            $order_id Order id.
 * @param array<int,array<string,mixed>> $items    Order lines as stored.
 * @return array<string,string>
 */
function receipt_words( $order_id, $items ) {
	$code = receipt_language( $order_id );
	$out  = array();
	if ( '' === $code ) {
		return $out;
	}
	foreach ( is_array( $items ) ? $items : array() as $line ) {
		foreach ( array( 'title', 'priceLabel' ) as $key ) {
			$text = isset( $line[ $key ] ) && is_string( $line[ $key ] ) ? $line[ $key ] : '';
			$to   = '' === $text ? '' : tr( $text, $code );
			if ( $to !== $text ) {
				$out[ $text ] = $to;
			}
		}
	}
	return $out;
}

/**
 * The words the staff app shows the current person: the restaurant's main
 * wording, in the language chosen for staff screens (or by this person).
 *
 * @return array<string,string>
 */
function staff_wording() {
	return words_for( staff_language() );
}

/**
 * The language of the current person's staff screens ('' = the main wording).
 *
 * @return string
 */
function staff_language() {
	$c    = config();
	$mine = (string) get_user_meta( get_current_user_id(), USER_META, true );
	if ( '_main' === $mine ) {
		return '';
	}
	$mine = clean_code( $mine );
	if ( '' !== $mine && isset( $c['languages'][ $mine ] ) ) {
		return $mine;
	}
	return $c['staff'];
}

/*
 * ---------------------------------------------------------------------------
 * REST
 * ---------------------------------------------------------------------------
 */

/**
 * Register routes.
 *
 * @return void
 */
function register_routes() {
	$perm   = static function () {
		require_once DINEKIT_DIR . 'includes/access.php';
		return \DineKit\Access\can( 'settings' );
	};
	$staff  = static function () {
		require_once DINEKIT_DIR . 'includes/access.php';
		// Any staff member may choose their own screen language; it changes
		// nothing but their own preference.
		return \DineKit\Access\can_access();
	};
	$routes = array(
		'/languages'           => array(
			array( \WP_REST_Server::READABLE, 'rest_get', $perm ),
			array( \WP_REST_Server::CREATABLE, 'rest_save', $perm ),
		),
		'/languages/content'   => array(
			array( \WP_REST_Server::READABLE, 'rest_content', $perm ),
			array( \WP_REST_Server::CREATABLE, 'rest_save_content', $perm ),
		),
		'/languages/wording'   => array(
			array( \WP_REST_Server::READABLE, 'rest_wording', $perm ),
			array( \WP_REST_Server::CREATABLE, 'rest_save_wording', $perm ),
		),
		'/languages/translate' => array(
			array( \WP_REST_Server::CREATABLE, 'rest_translate', $perm ),
		),
		'/languages/export'    => array(
			array( \WP_REST_Server::READABLE, 'rest_export', $perm ),
		),
		'/languages/import'    => array(
			array( \WP_REST_Server::CREATABLE, 'rest_import', $perm ),
		),
		'/languages/me'        => array(
			array( \WP_REST_Server::CREATABLE, 'rest_me', $staff ),
		),
		// Public: the order page's words and menu in the guest's language.
		'/order-text'          => array(
			array( \WP_REST_Server::READABLE, 'rest_order_text', '__return_true' ),
		),
	);
	foreach ( $routes as $path => $handlers ) {
		$args = array();
		foreach ( $handlers as $h ) {
			$args[] = array(
				'methods'             => $h[0],
				'callback'            => __NAMESPACE__ . '\\' . $h[1],
				'permission_callback' => $h[2],
			);
		}
		register_rest_route( 'dinekit/v1', $path, $args );
	}
}

/**
 * How far along each language is.
 *
 * @return array<string,array{menu:array{total:int,done:int,review:int},text:array{total:int,done:int},staff:array{total:int,done:int}}>
 */
function progress() {
	require_once DINEKIT_DIR . 'includes/wording.php';
	$site  = 0;
	$keys  = array();
	$staff = array();
	foreach ( \DineKit\Wording\catalog() as $row ) {
		if ( 'site' === $row['where'] ) {
			++$site;
			$keys[ $row['text'] ] = true;
		} else {
			$staff[ $row['text'] ] = true;
		}
	}
	$out = array();
	foreach ( array_keys( config()['languages'] ) as $code ) {
		$done   = 0;
		$review = 0;
		$rows   = content_for( $code );
		foreach ( $rows as $row ) {
			if ( 'done' === $row['status'] ) {
				++$done;
			} elseif ( 'review' === $row['status'] ) {
				++$review;
			}
		}
		$map          = ui_map( $code );
		$out[ $code ] = array(
			'menu'  => array(
				'total'  => count( $rows ),
				'done'   => $done,
				'review' => $review,
			),
			'text'  => array(
				'total' => $site,
				'done'  => count( array_intersect_key( $map, $keys ) ),
			),
			// Staff-screen phrases, counted separately on the Languages screen.
			'staff' => array(
				'total' => count( $staff ),
				'done'  => count( array_intersect_key( $map, $staff ) ),
			),
		);
	}
	return $out;
}

/**
 * The whole settings payload.
 *
 * @return array<string,mixed>
 */
function payload() {
	require_once DINEKIT_DIR . 'includes/wording.php';
	$c    = config( true );
	$mine = (string) get_user_meta( get_current_user_id(), USER_META, true );
	return array(
		'selector'      => $c['selector'],
		'first'         => $c['first'],
		'sourceName'    => $c['sourceName'],
		'sourceDefault' => strtoupper( substr( (string) get_locale(), 0, 2 ) ),
		'staff'         => $c['staff'],
		'kitchen'       => $c['kitchen'],
		'receipt'       => $c['receipt'],
		'languages'     => array_values( $c['languages'] ),
		'progress'      => (object) progress(),
		'kinds'         => kinds(),
		'me'            => '_main' === $mine ? '_main' : ( isset( $c['languages'][ clean_code( $mine ) ] ) ? clean_code( $mine ) : '' ),
		'ai'            => \DineKit\Wording\ai_public(),
		'aiKeysUrl'     => \DineKit\Wording\AI_KEYS_URL,
		'max'           => MAX,
	);
}

/**
 * GET /languages.
 *
 * @return \WP_REST_Response
 */
function rest_get() {
	return rest_ensure_response( payload() );
}

/**
 * POST /languages — save the list of languages and the guest/staff settings.
 *
 * Body: { selector, first, sourceName, staff, kitchen, receipt, languages: [ { code, name, guest, builtin } ] }.
 * A language left out of the list is removed together with its translations.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_save( $request ) {
	$body = (array) $request->get_json_params();
	$old  = config( true );
	$next = array(
		'selector'   => array_key_exists( 'selector', $body ) ? ! empty( $body['selector'] ) : $old['selector'],
		'first'      => isset( $body['first'] ) ? ( 'auto' === $body['first'] ? 'auto' : 'source' ) : $old['first'],
		'sourceName' => isset( $body['sourceName'] ) ? mb_substr( sanitize_text_field( (string) $body['sourceName'] ), 0, 40 ) : $old['sourceName'],
		'staff'      => isset( $body['staff'] ) ? clean_code( $body['staff'] ) : $old['staff'],
		'kitchen'    => isset( $body['kitchen'] ) ? clean_code( $body['kitchen'] ) : $old['kitchen'],
		'receipt'    => $old['receipt'],
		'languages'  => array_values( $old['languages'] ),
	);
	if ( isset( $body['receipt'] ) ) {
		$next['receipt'] = 'guest' === $body['receipt'] ? 'guest' : clean_code( $body['receipt'] );
	}
	if ( isset( $body['languages'] ) && is_array( $body['languages'] ) ) {
		$list = array();
		foreach ( $body['languages'] as $row ) {
			$code = clean_code( is_array( $row ) && isset( $row['code'] ) ? $row['code'] : '' );
			if ( '' === $code ) {
				return new \WP_Error( 'dinekit_lang_code', __( 'A language needs a short code of two or three letters, for example “de” for German.', 'dinekit' ), array( 'status' => 400 ) );
			}
			if ( isset( $list[ $code ] ) ) {
				/* translators: %s: a language code, e.g. de. */
				return new \WP_Error( 'dinekit_lang_twice', sprintf( __( 'The code “%s” is used twice. Each language needs its own code.', 'dinekit' ), $code ), array( 'status' => 400 ) );
			}
			$name          = isset( $row['name'] ) ? mb_substr( sanitize_text_field( (string) $row['name'] ), 0, 40 ) : '';
			$list[ $code ] = array(
				'code'    => $code,
				'name'    => '' !== $name ? $name : strtoupper( $code ),
				'guest'   => ! empty( $row['guest'] ),
				'builtin' => ! empty( $row['builtin'] ),
			);
		}
		if ( count( $list ) > MAX ) {
			/* translators: %d: the most languages that can be added. */
			return new \WP_Error( 'dinekit_lang_max', sprintf( __( 'You can add up to %d languages.', 'dinekit' ), MAX ), array( 'status' => 400 ) );
		}
		foreach ( array_keys( $old['languages'] ) as $code ) {
			if ( ! isset( $list[ $code ] ) ) {
				delete_option( TR_PREFIX . $code );
				delete_option( UI_PREFIX . $code );
				delete_option( UI_AI_PREFIX . $code );
			}
		}
		$next['languages'] = array_values( $list );
		if ( ! isset( $list[ $next['staff'] ] ) ) {
			$next['staff'] = '';
		}
		if ( ! isset( $list[ $next['kitchen'] ] ) ) {
			$next['kitchen'] = '';
		}
		if ( count( $list ) !== count( $old['languages'] ) && function_exists( '\\DineKit\\Activity\\log' ) ) {
			/* translators: %s: comma-separated list of language names. */
			\DineKit\Activity\log( 'settings', sprintf( __( 'Languages changed: %s', 'dinekit' ), $list ? implode( ', ', wp_list_pluck( $list, 'name' ) ) : __( 'none', 'dinekit' ) ) );
		}
	}
	update_option( OPTION, $next, true );
	return rest_ensure_response( payload() );
}

/**
 * The language a request is about, or an error.
 *
 * @param \WP_REST_Request $request Request.
 * @return string|\WP_Error
 */
function request_language( $request ) {
	$code = clean_code( $request->get_param( 'lang' ) );
	if ( '' === $code || ! isset( config()['languages'][ $code ] ) ) {
		return new \WP_Error( 'dinekit_lang_unknown', __( 'That language has not been added yet.', 'dinekit' ), array( 'status' => 404 ) );
	}
	return $code;
}

/**
 * GET /languages/content?lang=xx — the menu text with this language's translations.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_content( $request ) {
	$code = request_language( $request );
	if ( is_wp_error( $code ) ) {
		return $code;
	}
	return rest_ensure_response( array( 'rows' => content_for( $code ) ) );
}

/**
 * POST /languages/content — save typed translations. Body: { lang, changes: { id: text } }.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_save_content( $request ) {
	$code = request_language( $request );
	if ( is_wp_error( $code ) ) {
		return $code;
	}
	$body = (array) $request->get_json_params();
	save_content( $code, isset( $body['changes'] ) ? (array) $body['changes'] : array() );
	return rest_ensure_response( array( 'rows' => content_for( $code ) ) );
}

/**
 * GET /languages/wording?lang=xx — DineKit's own text with this language's wording.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_wording( $request ) {
	$code = request_language( $request );
	if ( is_wp_error( $code ) ) {
		return $code;
	}
	require_once DINEKIT_DIR . 'includes/wording.php';
	return rest_ensure_response(
		array(
			'catalog'   => \DineKit\Wording\catalog(),
			'overrides' => (object) ui_map( $code, true ),
			'aiMade'    => (object) ui_ai_made( $code ),
			// What a guest sees today when this language has no wording for a phrase.
			'fallback'  => (object) ( is_builtin( $code ) ? array() : \DineKit\Wording\overrides() ),
		)
	);
}

/**
 * POST /languages/wording — replace one language's wording. Body: { lang, overrides }.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_save_wording( $request ) {
	$code = request_language( $request );
	if ( is_wp_error( $code ) ) {
		return $code;
	}
	require_once DINEKIT_DIR . 'includes/wording.php';
	$body   = (array) $request->get_json_params();
	$result = \DineKit\Wording\clean( isset( $body['overrides'] ) ? (array) $body['overrides'] : array(), ! is_builtin( $code ) );
	$stored = \DineKit\Wording\store_map( UI_PREFIX . $code, $result['map'], false );
	if ( is_wp_error( $stored ) ) {
		return $stored;
	}
	return rest_ensure_response(
		array(
			'overrides' => (object) ui_map( $code, true ),
			'rejected'  => $result['rejected'],
			'aiMade'    => (object) ui_ai_made( $code ),
		)
	);
}

/**
 * POST /languages/me — the language of my own staff screens.
 * Body: { lang: "" (the restaurant's choice) | "_main" | code }.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function rest_me( $request ) {
	$raw  = (string) $request->get_param( 'lang' );
	$code = '_main' === $raw ? '_main' : clean_code( $raw );
	if ( '_main' !== $code && ! isset( config()['languages'][ $code ] ) ) {
		$code = '';
	}
	if ( '' === $code ) {
		delete_user_meta( get_current_user_id(), USER_META );
	} else {
		update_user_meta( get_current_user_id(), USER_META, $code );
	}
	return rest_ensure_response( array( 'me' => $code ) );
}

/**
 * GET /order-text?dinekit_lang=xx&menu=ID — the order page's words and menu
 * in one language, so a guest can switch without reloading or losing the basket.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function rest_order_text( $request ) {
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	require_once DINEKIT_DIR . 'includes/ordering/form.php';
	$code    = current();
	$menu_id = absint( $request->get_param( 'menu' ) );
	// A menu that is not on sale yet stays private until its start date.
	if ( $menu_id ) {
		require_once DINEKIT_DIR . 'includes/menus.php';
		if ( 'coming' === \DineKit\Menus\status( $menu_id )['state'] ) {
			return new \WP_Error( 'dinekit_menu_coming', __( 'This menu is not available yet.', 'dinekit' ), array( 'status' => 404 ) );
		}
	}
	return rest_ensure_response(
		array(
			'lang'    => $code,
			'dir'     => '' !== $code && is_rtl( $code ) ? 'rtl' : 'ltr',
			'menu'    => \DineKit\Ordering\orderable_menu( $menu_id ),
			'i18n'    => \DineKit\Ordering\Form\strings(),
			'heading' => __( 'Order online', 'dinekit' ),
		)
	);
}

/*
 * ---------------------------------------------------------------------------
 * Optional AI translation (the restaurant's own Claude key, see wording.php)
 * ---------------------------------------------------------------------------
 */

/**
 * POST /languages/translate — translate one batch with Claude.
 *
 * Body: { lang, what: "menu"|"text", items: string[] (row ids for the menu,
 * English phrases for DineKit's text), mode: "missing"|"all" }. Text typed by
 * hand is never overwritten.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_translate( $request ) {
	$code = request_language( $request );
	if ( is_wp_error( $code ) ) {
		return $code;
	}
	require_once DINEKIT_DIR . 'includes/wording.php';
	$ai = \DineKit\Wording\ai_settings();
	if ( '' === $ai['key'] ) {
		return new \WP_Error( 'dinekit_ai_no_key', __( 'Add your Claude API key first.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$body  = (array) $request->get_json_params();
	$mode  = isset( $body['mode'] ) && 'all' === $body['mode'] ? 'all' : 'missing';
	$what  = isset( $body['what'] ) && 'text' === $body['what'] ? 'text' : 'menu';
	$items = isset( $body['items'] ) ? array_values( array_unique( array_map( 'strval', (array) $body['items'] ) ) ) : array();
	$lang  = config()['languages'][ $code ];
	$name  = $lang['name'] . ' (' . $code . ')';

	if ( 'menu' === $what ) {
		$rows = content_rows();
		$book = phrases( $code, true );
		$todo = array();
		foreach ( $items as $id ) {
			if ( ! isset( $rows[ $id ] ) ) {
				continue;
			}
			$hand = isset( $book[ $id ] ) && ! $book[ $id ]['ai'];
			if ( $hand || ( isset( $book[ $id ] ) && 'all' !== $mode ) ) {
				continue;
			}
			$todo[ $id ] = $rows[ $id ]['text'];
			if ( count( $todo ) >= \DineKit\Wording\AI_BATCH_MAX ) {
				break;
			}
		}
		$done     = 0;
		$rejected = array();
		if ( $todo ) {
			$system = 'You translate a restaurant\'s menu for its guests: dish names, descriptions, section names, sizes, options, badges and dietary labels. '
				. 'The source text may be in any language; detect it. Translate each phrase into the requested language the way a good restaurant menu in that language would word it. '
				. 'Keep proper names, brand names and the names of traditional dishes that are normally left untranslated, adding nothing in brackets. '
				. 'Never add, remove or soften an ingredient, an allergen or a dietary claim: translate exactly what is there. '
				. 'Keep short labels short. Keep numbers, units, emoji and punctuation style. Return plain text without HTML. '
				. 'Return one translation for every id.';
			$result = \DineKit\Wording\call_claude( $ai['key'], $name, array_values( $todo ), $system );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$changes = array();
			foreach ( array_keys( $todo ) as $i => $id ) {
				$out = isset( $result[ $i ] ) ? trim( (string) $result[ $i ] ) : '';
				if ( '' === $out ) {
					$rejected[] = $id;
					continue;
				}
				$changes[ $id ] = $out;
			}
			$done = save_content( $code, $changes, true );
		}
		return rest_ensure_response(
			array(
				'translated' => $done,
				'rejected'   => $rejected,
				'rows'       => content_for( $code ),
			)
		);
	}

	$known = array();
	foreach ( \DineKit\Wording\catalog() as $row ) {
		$known[ $row['text'] ] = true;
	}
	$map  = ui_map( $code, true );
	$made = ui_ai_made( $code );
	$todo = array();
	foreach ( $items as $text ) {
		if ( ! isset( $known[ $text ] ) ) {
			continue;
		}
		$hand = isset( $map[ $text ] ) && ! isset( $made[ $text ] );
		if ( $hand || ( isset( $made[ $text ] ) && 'all' !== $mode ) ) {
			continue;
		}
		$todo[] = $text;
		if ( count( $todo ) >= \DineKit\Wording\AI_BATCH_MAX ) {
			break;
		}
	}
	$done     = 0;
	$rejected = array();
	if ( $todo ) {
		$result = \DineKit\Wording\call_claude( $ai['key'], $name, $todo );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$all_made = \DineKit\Wording\read_map( UI_AI_PREFIX . $code );
		$all_made = is_array( $all_made ) ? $all_made : array();
		foreach ( $todo as $i => $text ) {
			$out = isset( $result[ $i ] ) ? trim( (string) $result[ $i ] ) : '';
			$out = false !== strpos( $text, '<' ) ? wp_kses_post( $out ) : sanitize_textarea_field( $out );
			if ( '' === $out || \DineKit\Wording\placeholders( $text ) !== \DineKit\Wording\placeholders( $out ) ) {
				$rejected[] = $text;
				continue;
			}
			$map[ $text ]      = $out;
			$all_made[ $text ] = $out;
			++$done;
		}
		$stored = \DineKit\Wording\store_map( UI_PREFIX . $code, $map, false );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		\DineKit\Wording\store_map( UI_AI_PREFIX . $code, $all_made, false );
	}
	return rest_ensure_response(
		array(
			'translated' => $done,
			'rejected'   => $rejected,
			'overrides'  => (object) ui_map( $code, true ),
			'aiMade'     => (object) ui_ai_made( $code ),
		)
	);
}

/*
 * ---------------------------------------------------------------------------
 * Spreadsheet round trip (CSV that opens in Excel)
 * ---------------------------------------------------------------------------
 */

/**
 * One CSV line.
 *
 * @param array<int,string> $cells Cells.
 * @return string
 */
function csv_line( $cells ) {
	$out = array();
	foreach ( $cells as $cell ) {
		$cell = (string) $cell;
		// A cell starting with = + - @ would be run as a formula by a spreadsheet.
		if ( '' !== $cell && false !== strpos( '=+-@', $cell[0] ) ) {
			$cell = "'" . $cell;
		}
		$out[] = '"' . str_replace( '"', '""', $cell ) . '"';
	}
	return implode( ',', $out ) . "\r\n";
}

/**
 * The status word shown in the spreadsheet for one cell.
 *
 * @param string $status done|new|review.
 * @param bool   $ai     Written by the AI.
 * @return string
 */
function status_word( $status, $ai = false ) {
	if ( 'review' === $status ) {
		return __( 'Needs review', 'dinekit' );
	}
	if ( 'done' === $status ) {
		return $ai ? __( 'AI-translated', 'dinekit' ) : __( 'Translated', 'dinekit' );
	}
	return __( 'Untranslated', 'dinekit' );
}

/**
 * GET /languages/export?langs=de,zh&what=menu|text|all — the spreadsheet.
 *
 * One line per phrase, one pair of columns (translation, status) per language.
 * UTF-8 with a byte-order mark so Excel reads Czech and Chinese correctly.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_export( $request ) {
	$all   = config()['languages'];
	$codes = array();
	foreach ( explode( ',', (string) $request->get_param( 'langs' ) ) as $raw ) {
		$code = clean_code( $raw );
		if ( '' !== $code && isset( $all[ $code ] ) && ! in_array( $code, $codes, true ) ) {
			$codes[] = $code;
		}
	}
	if ( ! $codes ) {
		return new \WP_Error( 'dinekit_lang_none', __( 'Choose at least one language to export.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$what = (string) $request->get_param( 'what' );
	$what = in_array( $what, array( 'menu', 'text' ), true ) ? $what : 'all';

	$head = array( 'ref', __( 'Type', 'dinekit' ), __( 'Where it is used', 'dinekit' ), __( 'Original', 'dinekit' ) );
	foreach ( $codes as $code ) {
		$head[] = $all[ $code ]['name'] . ' [' . $code . ']';
		/* translators: %s: a language code in square brackets, e.g. [de]. */
		$head[] = sprintf( __( 'Status %s', 'dinekit' ), '[' . $code . ']' );
	}
	$csv = "\xEF\xBB\xBF" . csv_line( $head );

	if ( 'text' !== $what ) {
		$kinds = kinds();
		$by    = array();
		foreach ( $codes as $code ) {
			foreach ( content_for( $code ) as $row ) {
				$by[ $row['id'] ][ $code ] = $row;
			}
		}
		foreach ( content_rows() as $id => $row ) {
			$line = array( 'm_' . $id, isset( $kinds[ $row['kind'] ] ) ? $kinds[ $row['kind'] ] : $row['kind'], $row['where'], $row['text'] );
			foreach ( $codes as $code ) {
				$r      = $by[ $id ][ $code ];
				$line[] = $r['t'];
				$line[] = status_word( $r['status'], $r['ai'] );
			}
			$csv .= csv_line( $line );
		}
	}
	if ( 'menu' !== $what ) {
		require_once DINEKIT_DIR . 'includes/wording.php';
		foreach ( \DineKit\Wording\catalog() as $row ) {
			$line = array(
				'u_' . phrase_id( $row['text'] ),
				__( 'DineKit’s own text', 'dinekit' ),
				'admin' === $row['where'] ? __( 'Staff screens', 'dinekit' ) : __( 'Guest pages and emails', 'dinekit' ),
				$row['text'],
			);
			foreach ( $codes as $code ) {
				$map    = ui_map( $code );
				$made   = ui_ai_made( $code );
				$has    = isset( $map[ $row['text'] ] );
				$line[] = $has ? $map[ $row['text'] ] : '';
				$line[] = status_word( $has ? 'done' : 'new', isset( $made[ $row['text'] ] ) );
			}
			$csv .= csv_line( $line );
		}
	}
	return rest_ensure_response(
		array(
			'filename' => 'dinekit-translations-' . implode( '-', $codes ) . '.csv',
			'csv'      => $csv,
		)
	);
}

/**
 * Parse spreadsheet text into rows of cells. Accepts commas, semicolons or
 * tabs between cells (Excel uses a semicolon in many countries).
 *
 * @param string $text File contents.
 * @return array<int,array<int,string>>
 */
function csv_rows( $text ) {
	$text = (string) $text;
	if ( 0 === strpos( $text, "\xEF\xBB\xBF" ) ) {
		$text = substr( $text, 3 );
	}
	$first = strtok( $text, "\r\n" );
	$delim = ',';
	$most  = 0;
	foreach ( array( ',', ';', "\t" ) as $candidate ) {
		$n = substr_count( (string) $first, $candidate );
		if ( $n > $most ) {
			$most  = $n;
			$delim = $candidate;
		}
	}
	$rows   = array();
	$row    = array();
	$cell   = '';
	$quoted = false;
	$len    = strlen( $text );
	for ( $i = 0; $i < $len; $i++ ) {
		$ch = $text[ $i ];
		if ( $quoted ) {
			if ( '"' === $ch ) {
				if ( $i + 1 < $len && '"' === $text[ $i + 1 ] ) {
					$cell .= '"';
					++$i;
				} else {
					$quoted = false;
				}
			} else {
				$cell .= $ch;
			}
			continue;
		}
		if ( '"' === $ch && '' === $cell ) {
			$quoted = true;
		} elseif ( $ch === $delim ) {
			$row[] = $cell;
			$cell  = '';
		} elseif ( "\n" === $ch || "\r" === $ch ) {
			if ( "\r" === $ch && $i + 1 < $len && "\n" === $text[ $i + 1 ] ) {
				++$i;
			}
			$row[]  = $cell;
			$rows[] = $row;
			$row    = array();
			$cell   = '';
		} else {
			$cell .= $ch;
		}
	}
	if ( '' !== $cell || $row ) {
		$row[]  = $cell;
		$rows[] = $row;
	}
	return $rows;
}

/**
 * POST /languages/import — read a spreadsheet back in. Body: { csv }.
 *
 * Only languages that have a column in the file are touched, and only cells
 * that hold text: an empty cell leaves the saved translation alone. A line is
 * skipped, and reported, when its reference is unknown or its Original no
 * longer matches the menu, so text can never land on the wrong dish.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_import( $request ) {
	$body = (array) $request->get_json_params();
	$rows = csv_rows( isset( $body['csv'] ) ? (string) $body['csv'] : '' );
	$head = $rows ? array_shift( $rows ) : array();
	$bad  = new \WP_Error( 'dinekit_lang_file', __( 'That file couldn’t be read. Choose a translations file exported from DineKit and keep its first line as it was.', 'dinekit' ), array( 'status' => 400 ) );
	if ( count( $head ) < 5 || 'ref' !== strtolower( trim( (string) $head[0] ) ) ) {
		return $bad;
	}
	$all     = config()['languages'];
	$columns = array(); // Column index => language code.
	$unknown = array();
	foreach ( $head as $i => $title ) {
		if ( $i < 4 || ! preg_match( '/\[([A-Za-z0-9_-]+)\]\s*$/', (string) $title, $m ) ) {
			continue;
		}
		$code = clean_code( $m[1] );
		// The status column carries the same [code]: the first one is the text.
		if ( in_array( $code, $columns, true ) ) {
			continue;
		}
		if ( '' === $code || ! isset( $all[ $code ] ) ) {
			$unknown[] = $m[1];
			continue;
		}
		$columns[ $i ] = $code;
	}
	if ( ! $columns ) {
		return $unknown
			/* translators: %s: comma-separated language codes found in the file. */
			? new \WP_Error( 'dinekit_lang_missing', sprintf( __( 'The file has translations for %s, which is not one of your languages. Add that language first, then import again.', 'dinekit' ), implode( ', ', array_unique( $unknown ) ) ), array( 'status' => 400 ) )
			: $bad;
	}

	require_once DINEKIT_DIR . 'includes/wording.php';
	$content = content_rows();
	$ui      = array();
	foreach ( \DineKit\Wording\catalog() as $row ) {
		$ui[ phrase_id( $row['text'] ) ] = $row['text'];
	}
	$menu_changes = array();
	$text_changes = array();
	$skipped      = array();
	$skip         = static function ( $line, $ref, $why ) use ( &$skipped ) {
		if ( count( $skipped ) < 50 ) {
			$skipped[] = array(
				'line' => $line,
				'ref'  => $ref,
				'why'  => $why,
			);
		}
	};
	$skipped_n    = 0;
	foreach ( $rows as $n => $row ) {
		$line = $n + 2;
		$ref  = isset( $row[0] ) ? trim( (string) $row[0] ) : '';
		if ( '' === $ref ) {
			continue;
		}
		$source = isset( $row[3] ) ? trim( str_replace( "\r\n", "\n", (string) $row[3] ) ) : '';
		// Undo the guard csv_line() puts in front of formula-like text.
		$unguard = static function ( $v ) {
			$v = trim( str_replace( "\r\n", "\n", (string) $v ) );
			return ( strlen( $v ) > 1 && "'" === $v[0] && false !== strpos( '=+-@', $v[1] ) ) ? substr( $v, 1 ) : $v;
		};
		$source  = $unguard( $source );
		$id      = substr( $ref, 2 );
		$is_ui   = 0 === strpos( $ref, 'u_' );
		if ( ( ! $is_ui && 0 !== strpos( $ref, 'm_' ) ) || ( $is_ui ? ! isset( $ui[ $id ] ) : ! isset( $content[ $id ] ) ) ) {
			++$skipped_n;
			$skip( $line, $ref, $is_ui ? __( 'DineKit no longer has this phrase.', 'dinekit' ) : __( 'This text is no longer on the menu.', 'dinekit' ) );
			continue;
		}
		$original = $is_ui ? $ui[ $id ] : $content[ $id ]['text'];
		if ( '' !== $source && phrase_id( $source ) !== $id ) {
			++$skipped_n;
			$skip( $line, $ref, __( 'The Original text in the file was changed, so it no longer matches.', 'dinekit' ) );
			continue;
		}
		foreach ( $columns as $i => $code ) {
			$value = isset( $row[ $i ] ) ? $unguard( $row[ $i ] ) : '';
			if ( '' === $value ) {
				continue;
			}
			if ( $is_ui ) {
				if ( \DineKit\Wording\placeholders( $original ) !== \DineKit\Wording\placeholders( $value ) ) {
					++$skipped_n;
					/* translators: %s: a language code. */
					$skip( $line, $ref, sprintf( __( 'The %s text lost a placeholder such as %%s or {name}.', 'dinekit' ), $code ) );
					continue;
				}
				$text_changes[ $code ][ $original ] = $value;
			} else {
				$menu_changes[ $code ][ $id ] = $value;
			}
		}
	}

	$updated = array();
	foreach ( $menu_changes as $code => $changes ) {
		$updated[ $code ] = save_content( $code, $changes );
	}
	foreach ( $text_changes as $code => $changes ) {
		$before = ui_map( $code, true );
		// array_replace, not array_merge: a phrase that is only digits ("86")
		// is a number to PHP, and array_merge would renumber it away.
		$result = \DineKit\Wording\clean( array_replace( $before, $changes ), ! is_builtin( $code ) );
		$diff   = 0;
		foreach ( $result['map'] as $from => $to ) {
			if ( ! isset( $before[ $from ] ) || $before[ $from ] !== $to ) {
				++$diff;
			}
		}
		// Never report "updated" for words the database did not keep.
		$stored = \DineKit\Wording\store_map( UI_PREFIX . $code, $result['map'], false );
		if ( is_wp_error( $stored ) ) {
			return $stored;
		}
		ui_map( $code, true );
		$updated[ $code ] = ( isset( $updated[ $code ] ) ? $updated[ $code ] : 0 ) + $diff;
	}
	foreach ( $columns as $code ) {
		if ( ! isset( $updated[ $code ] ) ) {
			$updated[ $code ] = 0;
		}
	}
	return rest_ensure_response(
		array(
			'updated'      => (object) $updated,
			'skipped'      => $skipped,
			'skippedCount' => $skipped_n,
			'unknown'      => array_values( array_unique( $unknown ) ),
			'settings'     => payload(),
		)
	);
}
