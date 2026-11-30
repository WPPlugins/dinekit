<?php
/**
 * Wording: let each restaurant replace any DineKit text with its own words.
 *
 * DineKit ships in English only. Every user-facing string goes through the
 * translation functions (PHP gettext, the admin app's own __() helper), so a
 * site-level map of "English text => the restaurant's words" can swap any of
 * it at display time without touching the code. Updates never overwrite it.
 *
 * The same map is filled by hand on the Wording screen, by importing a file,
 * or optionally by an AI translation the restaurant runs with its own Claude
 * API key (see translate()).
 *
 * @package DineKit
 */

namespace DineKit\Wording;

defined( 'ABSPATH' ) || exit;

const OPTION    = 'dinekit_wording';
const AI_OPTION = 'dinekit_wording_ai';

/**
 * Boot: apply overrides to every DineKit gettext call + register REST routes.
 *
 * @return void
 */
function init() {
	add_filter( 'gettext_dinekit', __NAMESPACE__ . '\\filter_gettext', 10, 2 );
	add_filter( 'gettext_with_context_dinekit', __NAMESPACE__ . '\\filter_gettext', 10, 2 );
	add_filter( 'ngettext_dinekit', __NAMESPACE__ . '\\filter_ngettext', 10, 4 );
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
}

/**
 * The saved overrides: English source text => the restaurant's words.
 *
 * @param bool $fresh Bypass the per-request cache (after a save).
 * @return array<string,string>
 */
function overrides( $fresh = false ) {
	static $map = null;
	if ( null === $map || $fresh ) {
		$map = read_map( OPTION );
	}
	return $map;
}

/**
 * Can this site's database keep emoji and other four-byte characters in an
 * option? Older sites (text format "utf8") cannot: they refuse the whole value.
 *
 * @return bool
 */
function db_keeps_emoji() {
	global $wpdb;
	static $ok = null;
	if ( null === $ok ) {
		$charset = $wpdb->get_col_charset( $wpdb->options, 'option_value' );
		$ok      = ! is_string( $charset ) || 'utf8mb4' === strtolower( $charset );
	}
	return $ok;
}

/**
 * Turn the emoji codes a map was stored with back into emoji.
 *
 * @param string $text Stored text.
 * @return string
 */
function decode_emoji( $text ) {
	if ( false === strpos( $text, '&#x' ) ) {
		return $text;
	}
	return (string) preg_replace_callback(
		'/&#x([0-9a-f]{4,6});/i',
		static function ( $m ) {
			$char = html_entity_decode( $m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return '' !== $char ? $char : $m[0];
		},
		$text
	);
}

/**
 * Read a stored phrase map (English or original text => the words to show).
 *
 * @param string $option Option name.
 * @return array<string,string>
 */
function read_map( $option ) {
	$raw = get_option( $option, array() );
	$map = array();
	foreach ( is_array( $raw ) ? $raw : array() as $from => $to ) {
		if ( is_array( $to ) ) {
			// Since 1.2.41: id => { s: original, t: words to show }.
			if ( isset( $to['s'], $to['t'] ) && '' !== (string) $to['t'] ) {
				$map[ decode_emoji( (string) $to['s'] ) ] = decode_emoji( (string) $to['t'] );
			}
			continue;
		}
		// Older sites: original => words. A phrase that is only digits ("86")
		// comes back from PHP as a number.
		$from = (string) $from;
		if ( is_string( $to ) && '' !== $to ) {
			$map[ decode_emoji( $from ) ] = decode_emoji( $to );
		}
	}
	return $map;
}

/**
 * The key a phrase is stored under: its id, never the text itself. Text keys
 * broke two ways (Max, ticket #50): a phrase that is only digits ("86") was
 * renumbered by PHP, and on an older database an emoji in a key made the whole
 * map fail to save. The id is the same "u_" reference the Languages export uses.
 *
 * @param string $text Original text.
 * @return string
 */
function map_key( $text ) {
	return 'u_' . substr( md5( trim( (string) $text ) ), 0, 16 );
}

/**
 * Re-save every stored phrase map in the id format. Runs once on update;
 * safe to run again.
 *
 * @return void
 */
function migrate_maps() {
	$options = array( OPTION, AI_MADE_OPTION );
	$langs   = get_option( 'dinekit_languages', array() );
	if ( is_array( $langs ) && ! empty( $langs['languages'] ) && is_array( $langs['languages'] ) ) {
		foreach ( $langs['languages'] as $code => $lang ) {
			$code      = is_array( $lang ) && isset( $lang['code'] ) ? (string) $lang['code'] : (string) $code;
			$options[] = 'dinekit_ui_' . $code;
			$options[] = 'dinekit_ui_ai_' . $code;
		}
	}
	foreach ( array_unique( $options ) as $option ) {
		$raw = get_option( $option, null );
		if ( ! is_array( $raw ) || empty( $raw ) ) {
			continue;
		}
		$legacy = false;
		foreach ( $raw as $value ) {
			if ( ! is_array( $value ) ) {
				$legacy = true;
				break;
			}
		}
		if ( $legacy ) {
			$autoload = OPTION === $option;
			store_map( $option, read_map( $option ), $autoload );
		}
	}
}

/**
 * Save a phrase map and make sure it really was saved. On a database that
 * cannot keep emoji, emoji are stored as codes (and read back as emoji), so
 * the phrases that contain them no longer make the whole save fail.
 *
 * @param string               $option   Option name.
 * @param array<string,string> $map      Phrase map.
 * @param bool                 $autoload Load with every page.
 * @return true|\WP_Error
 */
function store_map( $option, $map, $autoload = false ) {
	$store = array();
	foreach ( (array) $map as $from => $to ) {
		$from = (string) $from;
		$to   = (string) $to;
		$key  = map_key( $from );
		if ( ! db_keeps_emoji() ) {
			$from = wp_encode_emoji( $from );
			$to   = wp_encode_emoji( $to );
		}
		$store[ $key ] = array(
			's' => $from,
			't' => $to,
		);
	}
	update_option( $option, $store, $autoload );
	// update_option() also answers false when nothing changed, so look at what
	// is really in the database now.
	wp_cache_delete( $option, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	$back = get_option( $option, array() );
	$back = is_array( $back ) ? $back : array();
	if ( count( $back ) === count( $store ) ) {
		$same = true;
		foreach ( $store as $key => $row ) {
			if ( ! isset( $back[ $key ]['s'], $back[ $key ]['t'] ) || (string) $back[ $key ]['s'] !== $row['s'] || (string) $back[ $key ]['t'] !== $row['t'] ) {
				$same = false;
				break;
			}
		}
		if ( $same ) {
			return true;
		}
	}
	$four_byte = (bool) preg_match( '/[\x{10000}-\x{10FFFF}]/u', implode( '', wp_list_pluck( $store, 's' ) ) . implode( '', wp_list_pluck( $store, 't' ) ) );
	if ( $four_byte && ! db_keeps_emoji() ) {
		return new \WP_Error( 'dinekit_wording_charset', __( 'Your words could not be saved. Your website’s database uses an older text format (utf8) that cannot store some characters in them. Please ask your web host to convert the database to utf8mb4, then try again. Nothing was changed.', 'dinekit' ), array( 'status' => 500 ) );
	}
	return new \WP_Error( 'dinekit_wording_save', __( 'Your words could not be saved: the website’s database did not accept them. Nothing was changed. Please try again, and contact us if it keeps happening.', 'dinekit' ), array( 'status' => 500 ) );
}

/**
 * Gettext filter: swap in the restaurant's words when it has set some.
 *
 * @param string $translation Current translation.
 * @param string $text        English source.
 * @return string
 */
function filter_gettext( $translation, $text ) {
	$map = overrides();
	return isset( $map[ $text ] ) ? $map[ $text ] : $translation;
}

/**
 * Plural gettext filter: each form (singular / plural) is its own entry.
 *
 * @param string $translation Current translation.
 * @param string $single      English singular.
 * @param string $plural      English plural.
 * @param int    $number      Count.
 * @return string
 */
function filter_ngettext( $translation, $single, $plural, $number ) {
	$text = 1 === (int) $number ? $single : $plural;
	$map  = overrides();
	return isset( $map[ $text ] ) ? $map[ $text ] : $translation;
}

/**
 * Placeholders a string relies on (%s, %1$s, %d, {name}). A replacement must
 * keep exactly the same set, or the sentence would print the wrong values.
 *
 * @param string $text Text.
 * @return string[] Sorted placeholder list.
 */
function placeholders( $text ) {
	preg_match_all( '/%(?:\d+\$)?[sdfu]|\{[a-z_]+\}/', (string) $text, $m );
	$list = $m[0];
	sort( $list );
	return $list;
}

/**
 * Is this text about allergens or legal labelling? Those get a "please check"
 * flag in the screen — a wrong allergen word is the mistake that matters.
 *
 * @param string $text English source.
 * @return bool
 */
function is_sensitive( $text ) {
	return (bool) preg_match( '/allerg|celery|gluten|crustacean|egg|fish|lupin|milk|mollusc|mustard|nut|peanut|sesame|soya|sulphite|sulfite|natasha|may contain/i', (string) $text );
}

/**
 * Every string DineKit can show, with where it appears.
 *
 * - "site": PHP strings (guest pages, emails, notices) from languages/dinekit.pot.
 * - "admin": the admin app's strings, collected at build time into dist/wording.json.
 *
 * @return array<int,array{text:string,where:string,sensitive:bool}>
 */
function catalog() {
	$out  = array();
	$seen = array();
	foreach ( admin_strings() as $text ) {
		$seen[ $text ] = true;
		$out[]         = array(
			'text'      => $text,
			'where'     => 'admin',
			'sensitive' => is_sensitive( $text ),
		);
	}
	foreach ( pot_strings() as $text ) {
		if ( isset( $seen[ $text ] ) ) {
			continue;
		}
		$seen[ $text ] = true;
		$out[]         = array(
			'text'      => $text,
			'where'     => 'site',
			'sensitive' => is_sensitive( $text ),
		);
	}
	return $out;
}

/**
 * Admin-app strings collected by scripts/wording-catalog.js at build time.
 *
 * @return string[]
 */
function admin_strings() {
	$file = DINEKIT_DIR . 'dist/wording.json';
	if ( ! is_readable( $file ) ) {
		return array();
	}
	$list = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
	return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
}

/**
 * Msgids (singular + plural) from the shipped translation template.
 *
 * @return string[]
 */
function pot_strings() {
	$file = DINEKIT_DIR . 'languages/dinekit.pot';
	if ( ! is_readable( $file ) ) {
		return array();
	}
	$lines = file( $file, FILE_IGNORE_NEW_LINES );
	$out   = array();
	$cur   = null; // String being assembled (null = not inside a msgid).
	foreach ( (array) $lines as $line ) {
		if ( preg_match( '/^msgid(?:_plural)? "(.*)"$/', $line, $m ) ) {
			if ( null !== $cur && '' !== $cur ) {
				$out[] = $cur;
			}
			$cur = pot_unescape( $m[1] );
		} elseif ( null !== $cur && preg_match( '/^"(.*)"$/', $line, $m ) ) {
			$cur .= pot_unescape( $m[1] );
		} else {
			if ( null !== $cur && '' !== $cur ) {
				$out[] = $cur;
			}
			$cur = null;
		}
	}
	if ( null !== $cur && '' !== $cur ) {
		$out[] = $cur;
	}
	return array_values( array_unique( $out ) );
}

/**
 * Undo .pot string escaping.
 *
 * @param string $s Escaped.
 * @return string
 */
function pot_unescape( $s ) {
	return strtr(
		$s,
		array(
			'\\"'  => '"',
			'\\n'  => "\n",
			'\\t'  => "\t",
			'\\\\' => '\\',
		)
	);
}

/**
 * Clean and validate a submitted override map.
 *
 * Unknown source strings are dropped (only DineKit's own text can be changed),
 * empty replacements mean "back to the original", and a replacement that loses
 * or invents a placeholder is rejected rather than saved.
 *
 * @param array $input     Raw map.
 * @param bool  $keep_same Keep a replacement identical to the English source
 *                         (a language set may need English where the site's
 *                         main wording is in another language).
 * @return array{map:array<string,string>,rejected:string[]}
 */
function clean( $input, $keep_same = false ) {
	$known = array();
	foreach ( catalog() as $row ) {
		$known[ $row['text'] ] = true;
	}
	$map      = array();
	$rejected = array();
	foreach ( (array) $input as $from => $to ) {
		$from = (string) $from;
		if ( ! isset( $known[ $from ] ) || ! is_scalar( $to ) ) {
			continue;
		}
		$to = false !== strpos( $from, '<' ) ? wp_kses_post( (string) $to ) : sanitize_textarea_field( (string) $to );
		$to = trim( $to );
		if ( '' === $to || ( $to === $from && ! $keep_same ) ) {
			continue;
		}
		if ( placeholders( $from ) !== placeholders( $to ) ) {
			$rejected[] = $from;
			continue;
		}
		$map[ $from ] = $to;
	}
	return array(
		'map'      => $map,
		'rejected' => $rejected,
	);
}

/**
 * Register /wording routes.
 *
 * @return void
 */
function register_routes() {
	$perm = function () {
		require_once DINEKIT_DIR . 'includes/access.php';
		return \DineKit\Access\can( 'settings' );
	};
	register_rest_route(
		'dinekit/v1',
		'/wording',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\\rest_get',
				'permission_callback' => $perm,
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => __NAMESPACE__ . '\\rest_save',
				'permission_callback' => $perm,
			),
		)
	);
	register_rest_route(
		'dinekit/v1',
		'/wording/ai',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\rest_ai_settings',
			'permission_callback' => $perm,
		)
	);
	register_rest_route(
		'dinekit/v1',
		'/wording/translate',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\rest_translate',
			'permission_callback' => $perm,
		)
	);
}

/**
 * Public view of the AI settings (never the key itself).
 *
 * @return array{hasKey:bool,language:string}
 */
function ai_public() {
	$ai = get_option( AI_OPTION, array() );
	$ai = is_array( $ai ) ? $ai : array();
	return array(
		'hasKey'   => ! empty( $ai['key'] ),
		'language' => isset( $ai['language'] ) ? (string) $ai['language'] : '',
	);
}

/**
 * GET /wording — every string + the saved overrides.
 *
 * @return \WP_REST_Response
 */
function rest_get() {
	return rest_ensure_response(
		array(
			'catalog'   => catalog(),
			'overrides' => (object) overrides( true ),
			'ai'        => ai_public(),
			'aiMade'    => (object) ai_made_live(),
			'aiKeysUrl' => AI_KEYS_URL,
		)
	);
}

/**
 * POST /wording — replace the whole override map.
 *
 * Body: { overrides: { "English": "Our words" } }. Sending the full map keeps
 * "reset to original" (just leave it out) and import (send the file) simple.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_save( $request ) {
	$body   = (array) $request->get_json_params();
	$result = clean( isset( $body['overrides'] ) ? (array) $body['overrides'] : array() );
	$before = count( overrides( true ) );
	$stored = store_map( OPTION, $result['map'], true );
	if ( is_wp_error( $stored ) ) {
		return $stored;
	}
	// The screen autosaves as you type: log when the number of changed phrases
	// moves, not on every keystroke.
	if ( count( $result['map'] ) !== $before && function_exists( '\\DineKit\\Activity\\log' ) ) {
		/* translators: %d: number of changed phrases. */
		\DineKit\Activity\log( 'settings', sprintf( __( 'Wording updated (%d phrases changed)', 'dinekit' ), count( $result['map'] ) ) );
	}
	return rest_ensure_response(
		array(
			'overrides' => (object) overrides( true ),
			'rejected'  => $result['rejected'],
			'aiMade'    => (object) ai_made_live(),
		)
	);
}

/*
 * ---------------------------------------------------------------------------
 * Optional: translate the wording with Claude, using the restaurant's OWN key.
 *
 * Nothing here runs unless the restaurant saves an Anthropic API key and
 * presses a button. Only DineKit's interface text is sent — never menus,
 * guests, orders or any other site data. Results land in the same override
 * map as hand edits, so they can be changed or reset like any other wording.
 * A phrase the restaurant has reworded by hand is never overwritten.
 * ---------------------------------------------------------------------------
 */

const AI_MADE_OPTION = 'dinekit_wording_ai_made';
const AI_ENDPOINT    = 'https://api.anthropic.com/v1/messages';
const AI_MODEL       = 'claude-opus-5-5';
const AI_KEYS_URL    = 'https://platform.claude.com/settings/keys';
const AI_BATCH_MAX   = 80;

/**
 * Stored AI settings (key + target language).
 *
 * @return array{key:string,language:string}
 */
function ai_settings() {
	$ai  = get_option( AI_OPTION, array() );
	$ai  = is_array( $ai ) ? $ai : array();
	$key = isset( $ai['key'] ) ? (string) $ai['key'] : '';
	if ( '' !== $key ) {
		// Stored encrypted, like the Stripe and Twilio secrets.
		require_once DINEKIT_DIR . 'includes/integrations.php';
		$key = \DineKit\Integrations\decrypt_secret( $key );
	}
	return array(
		'key'      => $key,
		'language' => isset( $ai['language'] ) ? (string) $ai['language'] : '',
	);
}

/**
 * Save the AI settings, encrypting the key at rest.
 *
 * @param array{key:string,language:string} $ai Settings with a plaintext key.
 * @return void
 */
function save_ai_settings( $ai ) {
	require_once DINEKIT_DIR . 'includes/integrations.php';
	$ai['key'] = '' === $ai['key'] ? '' : \DineKit\Integrations\encrypt_secret( $ai['key'] );
	// Not autoloaded: the key is only needed when someone presses Translate.
	update_option( AI_OPTION, $ai, false );
}

/**
 * Phrases whose current wording is still exactly what the AI wrote
 * (English => AI text). A hand edit drops a phrase from this list.
 *
 * @return array<string,string>
 */
function ai_made_live() {
	$made = read_map( AI_MADE_OPTION );
	$map  = overrides();
	$live = array();
	foreach ( is_array( $made ) ? $made : array() as $from => $to ) {
		if ( isset( $map[ $from ] ) && $map[ $from ] === $to ) {
			$live[ $from ] = $to;
		}
	}
	return $live;
}

/**
 * POST /wording/ai — save or remove the key and the target language.
 *
 * Body: { key?: string, removeKey?: bool, language?: string }.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_ai_settings( $request ) {
	$body = (array) $request->get_json_params();
	$ai   = ai_settings();
	if ( ! empty( $body['removeKey'] ) ) {
		$ai['key'] = '';
	} elseif ( isset( $body['key'] ) && '' !== trim( (string) $body['key'] ) ) {
		$key = trim( sanitize_text_field( (string) $body['key'] ) );
		if ( 0 !== strpos( $key, 'sk-ant-' ) ) {
			return new \WP_Error( 'dinekit_ai_key', __( 'That doesn’t look like a Claude API key. Keys start with “sk-ant-”.', 'dinekit' ), array( 'status' => 400 ) );
		}
		$ai['key'] = $key;
	}
	if ( isset( $body['language'] ) ) {
		$ai['language'] = mb_substr( sanitize_text_field( (string) $body['language'] ), 0, 60 );
	}
	save_ai_settings( $ai );
	return rest_ensure_response( ai_public() );
}

/**
 * POST /wording/translate — translate one batch of phrases with Claude.
 *
 * Body: { texts: string[], mode: "missing"|"all" }. The browser sends the
 * catalogue in batches and shows progress. "missing" fills phrases nobody has
 * reworded yet; "all" also redoes earlier AI translations. Hand edits are
 * always kept.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function rest_translate( $request ) {
	$ai = ai_settings();
	if ( '' === $ai['key'] ) {
		return new \WP_Error( 'dinekit_ai_no_key', __( 'Add your Claude API key first.', 'dinekit' ), array( 'status' => 400 ) );
	}
	if ( '' === $ai['language'] ) {
		return new \WP_Error( 'dinekit_ai_no_language', __( 'Choose the language to translate into first.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$body = (array) $request->get_json_params();
	$mode = isset( $body['mode'] ) && 'all' === $body['mode'] ? 'all' : 'missing';

	$known = array();
	foreach ( catalog() as $row ) {
		$known[ $row['text'] ] = $row;
	}
	$map  = overrides( true );
	$made = ai_made_live();
	$todo = array();
	foreach ( isset( $body['texts'] ) ? (array) $body['texts'] : array() as $text ) {
		$text = (string) $text;
		if ( ! isset( $known[ $text ] ) || in_array( $text, $todo, true ) ) {
			continue;
		}
		$hand_edited = isset( $map[ $text ] ) && ! isset( $made[ $text ] );
		$already_ai  = isset( $made[ $text ] );
		if ( $hand_edited || ( $already_ai && 'all' !== $mode ) ) {
			continue;
		}
		$todo[] = $text;
		if ( count( $todo ) >= AI_BATCH_MAX ) {
			break;
		}
	}
	if ( ! $todo ) {
		return rest_ensure_response(
			array(
				'translated' => 0,
				'rejected'   => array(),
				'overrides'  => (object) $map,
				'aiMade'     => (object) $made,
			)
		);
	}

	$result = call_claude( $ai['key'], $ai['language'], $todo );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$all_made = read_map( AI_MADE_OPTION );
	$all_made = is_array( $all_made ) ? $all_made : array();
	$rejected = array();
	$count    = 0;
	foreach ( $todo as $i => $text ) {
		$out = isset( $result[ $i ] ) ? trim( (string) $result[ $i ] ) : '';
		$out = false !== strpos( $text, '<' ) ? wp_kses_post( $out ) : sanitize_textarea_field( $out );
		if ( '' === $out || placeholders( $text ) !== placeholders( $out ) ) {
			$rejected[] = $text;
			continue;
		}
		$map[ $text ]      = $out;
		$all_made[ $text ] = $out;
		++$count;
	}
	$stored = store_map( OPTION, $map, true );
	if ( is_wp_error( $stored ) ) {
		return $stored;
	}
	store_map( AI_MADE_OPTION, $all_made, false );
	overrides( true );

	return rest_ensure_response(
		array(
			'translated' => $count,
			'rejected'   => $rejected,
			'overrides'  => (object) overrides(),
			'aiMade'     => (object) ai_made_live(),
		)
	);
}

/**
 * Ask Claude to translate a list of phrases. Returns the translations in the
 * same order (index => text), or a WP_Error with a message a restaurant
 * owner can act on.
 *
 * @param string   $key      The restaurant's Anthropic API key.
 * @param string   $language Target language, as the restaurant wrote it.
 * @param string[] $texts    English phrases.
 * @param string   $system   Instructions, when the text is not DineKit's own
 *                           interface text (the menu, see languages.php).
 * @return array<int,string>|\WP_Error
 */
function call_claude( $key, $language, $texts, $system = '' ) {
	$items = array();
	foreach ( array_values( $texts ) as $i => $text ) {
		$items[] = array(
			'id'   => $i,
			'text' => $text,
		);
	}
	$system = '' !== $system ? $system : 'You translate the interface text of DineKit, restaurant software used by restaurant staff and their guests (menus, table bookings, online orders, kitchen screens, receipts, emails). '
		. 'Translate each phrase into the requested language the way a native-speaking restaurant team would naturally say it. '
		. 'Keep every placeholder exactly as written: %s, %d, %1$s, %2$s, %%, and words in curly braces such as {name}. Keep HTML tags and emoji unchanged. '
		. 'Keep short labels short (buttons, column headings). Keep brand names (DineKit, Stripe, Twilio, WordPress) as they are. '
		. 'Allergen names must use the standard legal term in that language. '
		. 'Return one translation for every id.';
	$schema = array(
		'type'                 => 'object',
		'properties'           => array(
			'translations' => array(
				'type'  => 'array',
				'items' => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'   => array( 'type' => 'integer' ),
						'text' => array( 'type' => 'string' ),
					),
					'required'             => array( 'id', 'text' ),
					'additionalProperties' => false,
				),
			),
		),
		'required'             => array( 'translations' ),
		'additionalProperties' => false,
	);
	$payload = array(
		'model'         => AI_MODEL,
		'max_tokens'    => 16000,
		'system'        => $system,
		'fallbacks'     => 'default',
		'output_config' => array(
			'effort' => 'low',
			'format' => array(
				'type'   => 'json_schema',
				'schema' => $schema,
			),
		),
		'messages'      => array(
			array(
				'role'    => 'user',
				'content' => 'Language: ' . $language . "\n\nPhrases (JSON):\n" . wp_json_encode( $items, JSON_UNESCAPED_UNICODE ),
			),
		),
	);

	$response = wp_remote_post(
		AI_ENDPOINT,
		array(
			'timeout' => 120,
			'headers' => array(
				'content-type'      => 'application/json',
				'x-api-key'         => $key,
				'anthropic-version' => '2026-10-21',
				'anthropic-beta'    => 'server-side-fallback-2026-07-01',
			),
			'body'    => wp_json_encode( $payload ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return new \WP_Error( 'dinekit_ai_network', __( 'Couldn’t connect to Claude. Check your internet connection and try again.', 'dinekit' ), array( 'status' => 502 ) );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

	if ( 200 !== $status ) {
		if ( 401 === $status || 403 === $status ) {
			$msg = __( 'Claude didn’t accept your API key. Check it’s copied in full, or create a new one.', 'dinekit' );
		} elseif ( 429 === $status ) {
			$msg = __( 'Claude is limiting how fast your key can be used. Wait a minute, then press Translate again — finished phrases are kept.', 'dinekit' );
		} elseif ( 529 === $status || $status >= 500 ) {
			$msg = __( 'Claude is busy right now. Try again in a few minutes — finished phrases are kept.', 'dinekit' );
		} elseif ( is_array( $data ) && isset( $data['error']['message'] ) && false !== stripos( (string) $data['error']['message'], 'credit' ) ) {
			$msg = __( 'Your Anthropic account has no credit left. Add credit in your Anthropic account, then try again.', 'dinekit' );
		} else {
			/* translators: %d: HTTP status code. */
			$msg = sprintf( __( 'Claude couldn’t do the translation (error %d).', 'dinekit' ), $status );
		}
		return new \WP_Error( 'dinekit_ai_http', $msg, array( 'status' => 429 === $status ? 429 : 502 ) );
	}

	$stop = is_array( $data ) && isset( $data['stop_reason'] ) ? (string) $data['stop_reason'] : '';
	if ( 'max_tokens' === $stop ) {
		// The batch was too long to answer in one go: the browser retries with
		// smaller batches.
		return new \WP_Error( 'dinekit_ai_too_long', __( 'That batch was too long. Retrying in smaller pieces.', 'dinekit' ), array( 'status' => 413 ) );
	}
	if ( 'refusal' === $stop ) {
		return new \WP_Error( 'dinekit_ai_refused', __( 'Claude declined to translate this batch.', 'dinekit' ), array( 'status' => 422 ) );
	}

	// Thinking blocks can come before the answer: take the text block.
	$json = '';
	foreach ( is_array( $data ) && isset( $data['content'] ) ? (array) $data['content'] : array() as $block ) {
		if ( isset( $block['type'], $block['text'] ) && 'text' === $block['type'] ) {
			$json .= (string) $block['text'];
		}
	}
	$parsed = json_decode( $json, true );
	if ( ! is_array( $parsed ) || ! isset( $parsed['translations'] ) || ! is_array( $parsed['translations'] ) ) {
		return new \WP_Error( 'dinekit_ai_garbled', __( 'Claude’s answer couldn’t be read. Nothing was changed — please try again.', 'dinekit' ), array( 'status' => 502 ) );
	}
	$out = array();
	foreach ( $parsed['translations'] as $row ) {
		if ( is_array( $row ) && isset( $row['id'], $row['text'] ) && is_numeric( $row['id'] ) ) {
			$out[ (int) $row['id'] ] = (string) $row['text'];
		}
	}
	return $out;
}
