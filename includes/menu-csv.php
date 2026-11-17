<?php
/**
 * Menu CSV import / export — switcher-friendly bulk editing.
 *
 * Export gives one row per dish (ID, Section, Dish, Description, Price, Dietary,
 * Allergens, Calories, Cost, Available, Published, Image URL, Tax Rate, Option
 * Groups, Station) — hidden/unpublished dishes included, so a round-trip never
 * loses the seasonal part of a menu. It can cover one menu or the whole site,
 * and starts with a UTF-8 byte order mark so Excel reads it correctly.
 *
 * Import updates a dish by its ID and adds a row with no ID as a new dish. It
 * never guesses: an unknown ID, or an ID-less row whose name is already in
 * that section, is skipped with a warning. (A file with no ID column at all,
 * from another system, still matches by Dish within Section.) Columns that are
 * not in the file are left alone; missing sections and dietary tags are
 * created; allergens, tax rates and shared option groups are matched to
 * existing ones only. A dry run reports what would change without changing
 * anything. Nothing is ever deleted by an import.
 *
 * @package DineKit
 */

namespace DineKit\MenuCsv;

use DineKit\Meta;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boot: register the REST routes.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
}

/**
 * Register export/import routes (menu-management permission).
 *
 * @return void
 */
function register_routes() {
	require_once DINEKIT_DIR . 'includes/rest.php';
	$perm = 'DineKit\\Rest\\can_menu';
	register_rest_route(
		'dinekit/v1',
		'/menu/export',
		array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => __NAMESPACE__ . '\\export_menu',
			'permission_callback' => $perm,
		)
	);
	register_rest_route(
		'dinekit/v1',
		'/menu/import',
		array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => __NAMESPACE__ . '\\import_menu',
			'permission_callback' => $perm,
		)
	);
}

/**
 * The export column order (also the accepted import headers, case-insensitive).
 *
 * @return string[]
 */
function columns() {
	return array( 'ID', 'Section', 'Dish', 'Description', 'Price', 'Dietary', 'Allergens', 'Calories', 'Cost', 'Available', 'Published', 'Image URL', 'Tax Rate', 'Option Groups', 'Station' );
}

/**
 * Format a dish's price rows as "Label:Amount|Label:Amount" (or just "Amount"
 * when there's a single unlabelled price).
 *
 * @param array<int,array{label:string,amount:string}> $prices Price rows.
 * @return string
 */
function format_prices( $prices ) {
	if ( ! is_array( $prices ) ) {
		return '';
	}
	$parts = array();
	foreach ( $prices as $row ) {
		$label  = isset( $row['label'] ) ? (string) $row['label'] : '';
		$amount = isset( $row['amount'] ) ? (string) $row['amount'] : '';
		if ( '' === $label && '' === $amount ) {
			continue;
		}
		$parts[] = '' !== $label ? $label . ':' . $amount : $amount;
	}
	return implode( '|', $parts );
}

/**
 * Parse a "Label:Amount|Amount" price string back into price rows.
 *
 * @param string $value Encoded price string.
 * @return array<int,array{label:string,amount:string}>
 */
function parse_prices( $value ) {
	$rows = array();
	foreach ( explode( '|', (string) $value ) as $part ) {
		$part = trim( $part );
		if ( '' === $part ) {
			continue;
		}
		$label  = '';
		$amount = $part;
		if ( false !== strpos( $part, ':' ) ) {
			list( $label, $amount ) = array_map( 'trim', explode( ':', $part, 2 ) );
		}
		$rows[] = array(
			'label'  => $label,
			'amount' => $amount,
		);
	}
	return Meta\sanitize_prices( $rows );
}

/**
 * Term names for a post + taxonomy, pipe-safe.
 *
 * @param \WP_Post $post     Post.
 * @param string   $taxonomy Taxonomy.
 * @return string[]
 */
function term_names( $post, $taxonomy ) {
	$terms = get_the_terms( $post, $taxonomy );
	if ( ! is_array( $terms ) ) {
		return array();
	}
	return wp_list_pluck( $terms, 'name' );
}

/**
 * Build one CSV row (RFC-4180 quoting).
 *
 * @param array<int,string> $fields Field values.
 * @return string
 */
function csv_row( $fields ) {
	$out = array();
	foreach ( $fields as $f ) {
		$f = (string) $f;
		if ( preg_match( '/[",;\r\n]/', $f ) ) {
			$f = '"' . str_replace( '"', '""', $f ) . '"';
		}
		$out[] = $f;
	}
	return implode( ',', $out );
}

/**
 * Lower-case a name for matching (multibyte safe where available).
 *
 * @param string $name Name.
 * @return string
 */
function fold( $name ) {
	$name = trim( (string) $name );
	return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name ) : strtolower( $name );
}

/**
 * The ids of the shared option groups a dish uses, in order.
 *
 * @param int $post_id Dish id.
 * @return string[]
 */
function shared_group_ids( $post_id ) {
	$mods = get_post_meta( (int) $post_id, 'dinekit_modifiers', true );
	$ids  = array();
	foreach ( is_array( $mods ) ? $mods : array() as $group ) {
		if ( is_array( $group ) && isset( $group['ref'] ) && '' !== Meta\sanitize_group_id( $group['ref'] ) ) {
			$ids[] = (string) $group['ref'];
		}
	}
	return $ids;
}

/**
 * The section of a dish to show for a menu: the one that belongs to that menu
 * (or a shared one), else the dish's first section.
 *
 * @param \WP_Post $post Dish.
 * @param int      $menu Menu term id (0 = any).
 * @return string Section name, or ''.
 */
function section_name_for( $post, $menu ) {
	$terms = get_the_terms( $post, 'dinekit_section' );
	if ( ! is_array( $terms ) || ! $terms ) {
		return '';
	}
	if ( $menu ) {
		foreach ( array( (int) $menu, 0 ) as $owner ) {
			foreach ( $terms as $t ) {
				if ( (int) get_term_meta( $t->term_id, 'dinekit_section_menu', true ) === $owner ) {
					return (string) $t->name;
				}
			}
		}
	}
	return (string) $terms[0]->name;
}

/**
 * GET /menu/export — the menu as CSV text. With `menu` (a menu id) only that
 * menu's dishes are exported; without it, every dish on the site.
 *
 * The file starts with a UTF-8 byte order mark so Excel reads accented and
 * non-Latin text correctly.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function export_menu( $request ) {
	require_once DINEKIT_DIR . 'includes/items.php';
	require_once DINEKIT_DIR . 'includes/tax.php';
	$menu = absint( $request->get_param( 'menu' ) );
	$term = $menu ? get_term( $menu, 'dinekit_menu' ) : null;
	if ( ! $term || is_wp_error( $term ) ) {
		$menu = 0;
		$term = null;
	}
	$args = array(
		'post_type'      => 'dinekit_menu_item',
		'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
		'posts_per_page' => 2000, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- full menu export.
		'orderby'        => array(
			'menu_order' => 'ASC',
			'title'      => 'ASC',
		),
		'no_found_rows'  => true,
		'meta_query'     => \DineKit\Items\exclude_archived_meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
	);
	if ( $menu ) {
		$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			array(
				'taxonomy' => 'dinekit_menu',
				'terms'    => $menu,
			),
		);
	}
	$query  = new \WP_Query( $args );
	$rates  = \DineKit\Tax\rates();
	$groups = Meta\option_groups();

	$lines = array( csv_row( columns() ) );
	foreach ( $query->posts as $post ) {
		$stock   = (string) get_post_meta( $post->ID, 'dinekit_stock', true );
		$cal     = (int) get_post_meta( $post->ID, 'dinekit_calories', true );
		$image   = (string) get_the_post_thumbnail_url( $post->ID, 'full' );
		$rate_id = \DineKit\Tax\clean_id( get_post_meta( $post->ID, \DineKit\Tax\META, true ) );
		$shared  = array();
		foreach ( shared_group_ids( $post->ID ) as $gid ) {
			if ( isset( $groups[ $gid ] ) && '' !== (string) $groups[ $gid ]['name'] ) {
				$shared[] = (string) $groups[ $gid ]['name'];
			}
		}
		$lines[] = csv_row(
			array(
				(string) $post->ID,
				section_name_for( $post, $menu ),
				$post->post_title,
				(string) $post->post_content,
				format_prices( get_post_meta( $post->ID, 'dinekit_prices', true ) ),
				implode( '|', term_names( $post, 'dinekit_dietary' ) ),
				implode( '|', term_names( $post, 'dinekit_allergen' ) ),
				$cal ? (string) $cal : '',
				(string) get_post_meta( $post->ID, 'dinekit_cost', true ),
				'out' === $stock ? 'no' : 'yes',
				'publish' === $post->post_status ? 'yes' : 'no',
				$image,
				// The dish's own tax rate (empty = it follows its section, menu or the default).
				( '' !== $rate_id && isset( $rates[ $rate_id ] ) ) ? (string) $rates[ $rate_id ]['name'] : '',
				implode( '|', $shared ),
				'bar' === get_post_meta( $post->ID, 'dinekit_station', true ) ? 'bar' : 'kitchen',
			)
		);
	}

	return rest_ensure_response(
		array(
			'csv'      => "\xEF\xBB\xBF" . implode( "\r\n", $lines ) . "\r\n",
			'filename' => 'dinekit-menu-' . ( $term ? sanitize_title( $term->name ) . '-' : '' ) . gmdate( 'Y-m-d' ) . '.csv',
			'count'    => count( $lines ) - 1,
			'menu'     => $menu,
		)
	);
}

/**
 * Find (or optionally create) a term id by exact name within a taxonomy.
 *
 * @param string $taxonomy Taxonomy.
 * @param string $name     Term name.
 * @param bool   $create   Create when missing.
 * @param bool   $created  Set true (by-ref) if a term was created.
 * @return int Term id, or 0.
 */
function term_id_by_name( $taxonomy, $name, $create, &$created = false ) {
	$name = trim( $name );
	if ( '' === $name ) {
		return 0;
	}
	$term = get_term_by( 'name', $name, $taxonomy );
	if ( $term ) {
		return (int) $term->term_id;
	}
	if ( ! $create ) {
		return 0;
	}
	$res = wp_insert_term( $name, $taxonomy );
	if ( is_wp_error( $res ) ) {
		return 0;
	}
	$created = true;
	return (int) $res['term_id'];
}

/**
 * The section a row means. Two menus can each have a "Starters", so with a
 * target menu the section that belongs to that menu wins, then a shared one;
 * a same-named section of another menu is never used.
 *
 * @param string $name Section name.
 * @param int    $menu Target menu id (0 = none).
 * @return int Term id, or 0 when there is no such section yet.
 */
function find_section( $name, $menu ) {
	$name = trim( (string) $name );
	if ( '' === $name ) {
		return 0;
	}
	$terms = get_terms(
		array(
			'taxonomy'   => 'dinekit_section',
			'name'       => $name,
			'hide_empty' => false,
		)
	);
	if ( is_wp_error( $terms ) || ! $terms ) {
		return 0;
	}
	if ( ! $menu ) {
		return (int) $terms[0]->term_id;
	}
	foreach ( array( (int) $menu, 0 ) as $owner ) {
		foreach ( $terms as $t ) {
			if ( (int) get_term_meta( $t->term_id, 'dinekit_section_menu', true ) === $owner ) {
				return (int) $t->term_id;
			}
		}
	}
	return 0;
}

/**
 * Create a section, inside a menu when one is given.
 *
 * @param string $name Section name.
 * @param int    $menu Menu id (0 = a shared section).
 * @return int Term id, or 0.
 */
function create_section( $name, $menu ) {
	$args = array();
	if ( $menu && get_term_by( 'name', $name, 'dinekit_section' ) ) {
		// Another menu already has a section with this name: give ours its own slug.
		$args['slug'] = sanitize_title( $name ) . '-m' . (int) $menu;
	}
	$res = wp_insert_term( $name, 'dinekit_section', $args );
	if ( is_wp_error( $res ) ) {
		return 0;
	}
	if ( $menu ) {
		update_term_meta( (int) $res['term_id'], 'dinekit_section_menu', (int) $menu );
	}
	return (int) $res['term_id'];
}

/**
 * Find an existing dish by title (optionally scoped to a section).
 *
 * @param string $title      Dish title.
 * @param int    $section_id Section term id, or 0 for any.
 * @return int Post id, or 0.
 */
function find_dish( $title, $section_id ) {
	$args = array(
		'post_type'        => 'dinekit_menu_item',
		'post_status'      => array( 'publish', 'draft', 'pending', 'private' ),
		'posts_per_page'   => 1,
		'no_found_rows'    => true,
		'fields'           => 'ids',
		'title'            => $title,
		'suppress_filters' => false,
	);
	if ( $section_id ) {
		$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			array(
				'taxonomy' => 'dinekit_section',
				'terms'    => $section_id,
			),
		);
	}
	$q = new \WP_Query( $args );
	return $q->posts ? (int) $q->posts[0] : 0;
}

/**
 * Set a dish's photo from a URL: reuse the media-library attachment when the
 * URL is already ours, otherwise sideload the remote image once (cached per
 * request so repeated rows don't refetch).
 *
 * @param int    $post_id Dish post id.
 * @param string $url     Image URL.
 * @return void
 */
function set_dish_image( $post_id, $url ) {
	static $cache = array();

	$url = esc_url_raw( trim( $url ) );
	if ( '' === $url ) {
		return;
	}
	if ( ! isset( $cache[ $url ] ) ) {
		$att_id = attachment_url_to_postid( $url );
		if ( ! $att_id && wp_http_validate_url( $url ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$side   = media_sideload_image( $url, $post_id, null, 'id' );
			$att_id = is_wp_error( $side ) ? 0 : (int) $side;
		}
		$cache[ $url ] = (int) $att_id;
	}
	if ( $cache[ $url ] && (int) get_post_thumbnail_id( $post_id ) !== $cache[ $url ] ) {
		set_post_thumbnail( $post_id, $cache[ $url ] );
	}
}

/**
 * Split CSV text into rows. Drops a UTF-8 byte order mark, and reads files
 * saved with semicolons (Excel in many European languages) as well as commas.
 *
 * @param string $csv CSV text.
 * @return array<int,array<int,string|null>>
 */
function parse_csv( $csv ) {
	if ( 0 === strpos( $csv, "\xEF\xBB\xBF" ) ) {
		$csv = substr( $csv, 3 );
	}
	$first = (string) strtok( $csv, "\r\n" );
	$delim = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';

	// An in-memory stream (php://temp — not the filesystem) so quoted commas
	// and newlines are handled correctly by fgetcsv.
	$rows = array();
	$fh   = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- in-memory stream, not a file.
	fwrite( $fh, $csv ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- in-memory stream.
	rewind( $fh );
	$row = fgetcsv( $fh, 0, $delim, '"', '\\' );
	while ( false !== $row ) {
		if ( array( null ) !== $row ) { // Skip fully-blank lines.
			$rows[] = $row;
		}
		$row = fgetcsv( $fh, 0, $delim, '"', '\\' );
	}
	fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- in-memory stream.
	return $rows;
}

/**
 * Point a dish at a set of shared option groups, leaving its own groups and
 * the order of everything it keeps exactly as they were.
 *
 * @param int      $post_id Dish id.
 * @param string[] $want    Shared group ids the dish should use.
 * @return void
 */
function set_shared_groups( $post_id, $want ) {
	$mods = get_post_meta( (int) $post_id, 'dinekit_modifiers', true );
	$out  = array();
	$seen = array();
	foreach ( is_array( $mods ) ? $mods : array() as $group ) {
		if ( is_array( $group ) && isset( $group['ref'] ) ) {
			if ( in_array( (string) $group['ref'], $want, true ) ) {
				$out[]  = $group;
				$seen[] = (string) $group['ref'];
			}
			continue;
		}
		$out[] = $group;
	}
	foreach ( $want as $id ) {
		if ( ! in_array( $id, $seen, true ) ) {
			$out[] = array( 'ref' => $id );
		}
	}
	update_post_meta( (int) $post_id, 'dinekit_modifiers', Meta\sanitize_modifiers( $out ) );
}

/**
 * POST /menu/import — add and update dishes from CSV text.
 *
 * Body: { csv, menu?, dryRun? }.
 * - `menu`: the menu being edited. New dishes join it; existing dishes keep
 *   the menus they are on.
 * - `dryRun`: change nothing, only report what the import would do.
 *
 * How a row finds its dish:
 * - An ID that is a dish: that dish is updated.
 * - An ID that is not a dish: the row is skipped with a warning (it is never
 *   matched to another dish by name).
 * - An empty ID in a file that has an ID column: a new dish, unless a dish of
 *   that name is already in that section, in which case the row is skipped
 *   with a warning so nothing is overwritten by accident.
 * - A file with no ID column at all (a spreadsheet from another system):
 *   dishes are matched by name within their section, as before.
 *
 * A column that is missing from the file is left alone. So are empty Tax
 * Rate, Station, Calories, Cost, Published and Image URL cells.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response|\WP_Error
 */
function import_menu( $request ) {
	$csv = (string) $request->get_param( 'csv' );
	if ( '' === trim( str_replace( "\xEF\xBB\xBF", '', $csv ) ) ) {
		return new \WP_Error( 'dinekit_csv_empty', __( 'Paste or upload a CSV first.', 'dinekit' ), array( 'status' => 400 ) );
	}
	require_once DINEKIT_DIR . 'includes/tax.php';
	$dry  = rest_sanitize_boolean( $request->get_param( 'dryRun' ) );
	$menu = absint( $request->get_param( 'menu' ) );
	if ( $menu && ! term_exists( $menu, 'dinekit_menu' ) ) {
		$menu = 0;
	}

	$rows = parse_csv( $csv );
	if ( count( $rows ) < 2 ) {
		return new \WP_Error( 'dinekit_csv_thin', __( 'The CSV needs a header row and at least one dish.', 'dinekit' ), array( 'status' => 400 ) );
	}

	$header = array_map(
		static function ( $h ) {
			return strtolower( trim( (string) $h ) );
		},
		array_shift( $rows )
	);
	$col    = array_flip( $header );
	if ( ! isset( $col['dish'] ) ) {
		return new \WP_Error( 'dinekit_csv_header', __( 'The CSV needs a "Dish" column. Export your menu first to see the format.', 'dinekit' ), array( 'status' => 400 ) );
	}
	$has_id = isset( $col['id'] );

	// Tax rates and shared option groups, by name (and rates by id).
	$rates = array();
	foreach ( \DineKit\Tax\rates() as $r ) {
		$rates[ fold( $r['name'] ) ] = $r['id'];
		$rates[ $r['id'] ]           = $r['id'];
	}
	$groups = array();
	foreach ( Meta\option_groups() as $g ) {
		if ( '' !== (string) $g['name'] ) {
			$groups[ fold( $g['name'] ) ] = $g['id'];
		}
	}

	$created   = 0;
	$updated   = 0;
	$unchanged = 0;
	$skipped   = 0;
	$shared    = 0;
	$new_secs  = array(); // Folded name => term id (0 on a dry run).
	$notes     = array();
	$warnings  = array();
	$line      = 1;

	foreach ( $rows as $r ) {
		++$line;
		$get  = static function ( $name ) use ( $col, $r ) {
			return isset( $col[ $name ], $r[ $col[ $name ] ] ) ? trim( (string) $r[ $col[ $name ] ] ) : '';
		};
		$dish = $get( 'dish' );
		if ( '' === $dish ) {
			++$skipped;
			continue;
		}

		$section    = $get( 'section' );
		$section_id = '' !== $section ? find_section( $section, $menu ) : 0;
		if ( '' !== $section && ! $section_id && ! empty( $new_secs[ fold( $section ) ] ) ) {
			$section_id = (int) $new_secs[ fold( $section ) ]; // Made by an earlier row.
		}
		$new_section = '' !== $section && ! $section_id;

		// Which dish is this row?
		$existing = 0;
		$raw_id   = $has_id ? $get( 'id' ) : '';
		if ( '' !== $raw_id ) {
			$maybe = ctype_digit( $raw_id ) ? get_post( (int) $raw_id ) : null;
			if ( ! $maybe || 'dinekit_menu_item' !== $maybe->post_type || 'trash' === $maybe->post_status ) {
				++$skipped;
				/* translators: 1: row number in the file, 2: dish name, 3: the ID in the file. */
				$warnings[] = sprintf( __( 'Row %1$d (%2$s): the ID %3$s is not one of your dishes, so this row was skipped. Clear the ID to add it as a new dish.', 'dinekit' ), $line, $dish, $raw_id );
				continue;
			}
			$existing = (int) $maybe->ID;
		} else {
			$match = $new_section ? 0 : find_dish( $dish, $section_id );
			if ( $match && $has_id ) {
				++$skipped;
				/* translators: 1: row number in the file, 2: dish name. */
				$warnings[] = sprintf( __( 'Row %1$d (%2$s): a dish with this name is already in this section, so this row was skipped. To update that dish, put its ID in the ID column.', 'dinekit' ), $line, $dish );
				continue;
			}
			$existing = (int) $match;
		}
		$post = $existing ? get_post( $existing ) : null;

		// What the row asks for. Only the columns in the file are touched.
		$title   = sanitize_text_field( $dish );
		$content = isset( $col['description'] ) ? wp_kses_post( $get( 'description' ) ) : null;
		$status  = '';
		if ( isset( $col['published'] ) && '' !== $get( 'published' ) ) {
			$status = in_array( strtolower( $get( 'published' ) ), array( 'no', 'n', '0', 'false', 'draft', 'hidden' ), true ) ? 'draft' : 'publish';
		}
		$prices   = isset( $col['price'] ) ? parse_prices( $get( 'price' ) ) : null;
		$calories = ( isset( $col['calories'] ) && '' !== $get( 'calories' ) ) ? max( 0, (int) $get( 'calories' ) ) : null;
		$cost     = ( isset( $col['cost'] ) && '' !== $get( 'cost' ) ) ? number_format( max( 0, (float) $get( 'cost' ) ), 2, '.', '' ) : null;
		$stock    = null;
		if ( isset( $col['available'] ) ) {
			$stock = in_array( strtolower( $get( 'available' ) ), array( 'no', 'n', '0', 'false', 'out' ), true ) ? 'out' : '';
		}
		$image = ( isset( $col['image url'] ) && '' !== $get( 'image url' ) ) ? esc_url_raw( $get( 'image url' ) ) : null;

		$dietary     = null;
		$dietary_new = array();
		if ( isset( $col['dietary'] ) ) {
			$dietary = array();
			foreach ( array_filter( array_map( 'trim', explode( '|', $get( 'dietary' ) ) ) ) as $n ) {
				$id = term_id_by_name( 'dinekit_dietary', $n, false );
				if ( $id ) {
					$dietary[] = $id;
				} else {
					$dietary_new[] = $n;
				}
			}
		}
		$allergens = null;
		if ( isset( $col['allergens'] ) ) {
			$allergens = array();
			foreach ( array_filter( array_map( 'trim', explode( '|', $get( 'allergens' ) ) ) ) as $n ) {
				$id = term_id_by_name( 'dinekit_allergen', $n, false );
				if ( $id ) {
					$allergens[] = $id;
				} elseif ( ! in_array( $n, $notes, true ) ) {
					$notes[] = $n;
				}
			}
		}

		// Tax rate: a rate's name. Empty = leave as it is; "inherit" = no own rate.
		$tax = null;
		if ( isset( $col['tax rate'] ) && '' !== $get( 'tax rate' ) ) {
			$key = fold( $get( 'tax rate' ) );
			if ( 'inherit' === $key ) {
				$tax = '';
			} elseif ( isset( $rates[ $key ] ) ) {
				$tax = $rates[ $key ];
			} else {
				/* translators: 1: row number in the file, 2: dish name, 3: the tax rate in the file. */
				$warnings[] = sprintf( __( 'Row %1$d (%2$s): there is no tax rate called "%3$s", so the dish keeps the rate it has.', 'dinekit' ), $line, $dish, $get( 'tax rate' ) );
			}
		}
		// Station: kitchen or bar. Empty = leave as it is.
		$station = null;
		if ( isset( $col['station'] ) && '' !== $get( 'station' ) ) {
			$key = fold( $get( 'station' ) );
			if ( in_array( $key, array( 'kitchen', 'bar' ), true ) ) {
				$station = $key;
			} else {
				/* translators: 1: row number in the file, 2: dish name, 3: the station in the file. */
				$warnings[] = sprintf( __( 'Row %1$d (%2$s): the station "%3$s" is not kitchen or bar, so the dish keeps the station it has.', 'dinekit' ), $line, $dish, $get( 'station' ) );
			}
		}
		// Shared option groups, by name. They are linked, never copied.
		$shared_groups = null;
		if ( isset( $col['option groups'] ) ) {
			$shared_groups = array();
			foreach ( array_filter( array_map( 'trim', explode( '|', $get( 'option groups' ) ) ) ) as $n ) {
				if ( isset( $groups[ fold( $n ) ] ) ) {
					$shared_groups[] = $groups[ fold( $n ) ];
				} else {
					/* translators: 1: row number in the file, 2: dish name, 3: the option group in the file. */
					$warnings[]    = sprintf( __( 'Row %1$d (%2$s): there is no shared option group called "%3$s", so the dish keeps the option groups it has.', 'dinekit' ), $line, $dish, $n );
					$shared_groups = null;
					break;
				}
			}
			if ( is_array( $shared_groups ) ) {
				$shared_groups = array_values( array_unique( $shared_groups ) );
			}
		}

		// An existing dish that already matches the row is left untouched.
		if ( $post ) {
			$have_sections = wp_get_object_terms( $post->ID, 'dinekit_section', array( 'fields' => 'ids' ) );
			$have_sections = is_wp_error( $have_sections ) ? array() : array_map( 'intval', $have_sections );
			$ids_of        = static function ( $taxonomy ) use ( $post ) {
				$ids = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
				$ids = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
				sort( $ids );
				return $ids;
			};
			$sorted        = static function ( $ids_list ) {
				sort( $ids_list );
				return $ids_list;
			};
			$norm          = static function ( $text ) {
				return trim( str_replace( "\r\n", "\n", (string) $text ) );
			};
			$same          = $post->post_title === $title
				&& ( null === $content || $norm( $post->post_content ) === $norm( $content ) )
				&& ( '' === $status || $post->post_status === $status )
				&& ( '' === $section || ( ! $new_section && in_array( $section_id, $have_sections, true ) ) )
				&& ( null === $prices || format_prices( get_post_meta( $post->ID, 'dinekit_prices', true ) ) === format_prices( $prices ) )
				&& ( null === $calories || (int) get_post_meta( $post->ID, 'dinekit_calories', true ) === $calories )
				&& ( null === $cost || abs( (float) get_post_meta( $post->ID, 'dinekit_cost', true ) - (float) $cost ) < 0.005 )
				&& ( null === $stock || ( 'out' === (string) get_post_meta( $post->ID, 'dinekit_stock', true ) ? 'out' : '' ) === $stock )
				&& ( null === $image || (string) get_the_post_thumbnail_url( $post->ID, 'full' ) === $image )
				&& ( null === $dietary || ( ! $dietary_new && $ids_of( 'dinekit_dietary' ) === $sorted( $dietary ) ) )
				&& ( null === $allergens || $ids_of( 'dinekit_allergen' ) === $sorted( $allergens ) )
				&& ( null === $tax || \DineKit\Tax\clean_id( get_post_meta( $post->ID, \DineKit\Tax\META, true ) ) === $tax )
				&& ( null === $station || ( 'bar' === get_post_meta( $post->ID, 'dinekit_station', true ) ? 'bar' : 'kitchen' ) === $station )
				&& ( null === $shared_groups || $sorted( shared_group_ids( $post->ID ) ) === $sorted( $shared_groups ) );
			if ( $same ) {
				++$unchanged;
				continue;
			}
			// A change to a dish that is on more than one menu shows on all of them.
			$on_menus = wp_get_object_terms( $post->ID, 'dinekit_menu', array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $on_menus ) && count( $on_menus ) > 1 ) {
				++$shared;
			}
		}

		if ( $new_section && ! isset( $new_secs[ fold( $section ) ] ) ) {
			$new_secs[ fold( $section ) ] = $dry ? 0 : create_section( $section, $menu );
		}
		if ( $dry ) {
			if ( $post ) {
				++$updated;
			} else {
				++$created;
			}
			continue;
		}
		if ( $new_section ) {
			$section_id = (int) $new_secs[ fold( $section ) ];
		}

		// Write it.
		if ( $post ) {
			$post_id = (int) $post->ID;
			$update  = array(
				'ID'         => $post_id,
				'post_title' => $title,
			);
			if ( null !== $content ) {
				$update['post_content'] = $content;
			}
			if ( '' !== $status ) {
				$update['post_status'] = $status;
			}
			wp_update_post( $update );
			++$updated;
		} else {
			$post_id = wp_insert_post(
				array(
					'post_type'    => 'dinekit_menu_item',
					'post_status'  => '' !== $status ? $status : 'publish',
					'post_title'   => $title,
					'post_content' => null !== $content ? $content : '',
				),
				true
			);
			if ( is_wp_error( $post_id ) ) {
				++$skipped;
				continue;
			}
			$post_id = (int) $post_id;
			++$created;
			// A new dish joins the menu being edited.
			if ( $menu ) {
				wp_set_object_terms( $post_id, array( $menu ), 'dinekit_menu', false );
			}
		}

		// Section: replace the dish's section in this menu's view only, so the
		// sections it sits in on other menus are kept.
		if ( $section_id ) {
			$owner = (int) get_term_meta( $section_id, 'dinekit_section_menu', true );
			$keep  = array();
			$have  = wp_get_object_terms( $post_id, 'dinekit_section', array( 'fields' => 'ids' ) );
			foreach ( is_wp_error( $have ) ? array() : $have as $sid ) {
				$sid_owner = (int) get_term_meta( (int) $sid, 'dinekit_section_menu', true );
				if ( $sid_owner && $sid_owner !== $owner && $sid_owner !== $menu ) {
					$keep[] = (int) $sid;
				}
			}
			wp_set_object_terms( $post_id, array_merge( $keep, array( $section_id ) ), 'dinekit_section', false );
			// A dish in a menu's own section is on that menu.
			if ( $owner ) {
				wp_add_object_terms( $post_id, array( $owner ), 'dinekit_menu' );
			}
		}
		if ( null !== $prices ) {
			update_post_meta( $post_id, 'dinekit_prices', $prices );
		}
		if ( null !== $calories ) {
			update_post_meta( $post_id, 'dinekit_calories', $calories );
		}
		if ( null !== $cost ) {
			update_post_meta( $post_id, 'dinekit_cost', $cost );
		}
		if ( null !== $stock ) {
			update_post_meta( $post_id, 'dinekit_stock', $stock );
		}
		// Dietary (create missing) + allergens (match existing only).
		if ( null !== $dietary ) {
			foreach ( $dietary_new as $n ) {
				$id = term_id_by_name( 'dinekit_dietary', $n, true );
				if ( $id ) {
					$dietary[] = $id;
				}
			}
			wp_set_object_terms( $post_id, $dietary, 'dinekit_dietary' );
		}
		if ( null !== $allergens ) {
			wp_set_object_terms( $post_id, $allergens, 'dinekit_allergen' );
		}
		if ( null !== $tax ) {
			if ( '' === $tax ) {
				delete_post_meta( $post_id, \DineKit\Tax\META );
			} else {
				update_post_meta( $post_id, \DineKit\Tax\META, $tax );
			}
		}
		if ( null !== $station ) {
			update_post_meta( $post_id, 'dinekit_station', $station );
		}
		if ( null !== $shared_groups ) {
			set_shared_groups( $post_id, $shared_groups );
		}
		// Image URL — blank leaves the current photo alone.
		if ( null !== $image ) {
			set_dish_image( $post_id, $image );
		}
	}

	$summary = array(
		'dryRun'          => (bool) $dry,
		'created'         => $created,
		'updated'         => $updated,
		'unchanged'       => $unchanged,
		'sectionsCreated' => count( $new_secs ),
		'skipped'         => $skipped,
		// Updated dishes that are on more than one menu (the change shows on all).
		'sharedUpdated'   => $shared,
		'warnings'        => array_slice( $warnings, 0, 30 ),
		'moreWarnings'    => max( 0, count( $warnings ) - 30 ),
	);
	if ( $notes ) {
		$summary['unknownAllergens'] = $notes;
	}
	return rest_ensure_response( $summary );
}
