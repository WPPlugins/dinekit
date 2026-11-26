<?php
/**
 * Post meta registration for menu items.
 *
 * @package DineKit
 */

namespace DineKit\Meta;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register menu item meta.
 *
 * `dinekit_prices` is the canonical price store: an array of { label, amount }
 * rows so items can carry multiple prices (pint/half, small/large). A single
 * price is simply one row with an empty label.
 *
 * @return void
 */
function register() {
	register_post_meta(
		'dinekit_menu_item',
		'dinekit_prices',
		array(
			'type'              => 'array',
			'description'       => __( 'Item prices (label + amount rows).', 'dinekit' ),
			'single'            => true,
			'default'           => array(),
			'show_in_rest'      => array(
				'schema' => array(
					'type'  => 'array',
					'items' => array(
						'type'       => 'object',
						'properties' => array(
							'label'  => array( 'type' => 'string' ),
							'amount' => array( 'type' => 'string' ),
						),
					),
				),
			),
			'sanitize_callback' => __NAMESPACE__ . '\\sanitize_prices',
			'auth_callback'     => __NAMESPACE__ . '\\can_edit_item',
		)
	);

	foreach ( array( 'dinekit_section', 'dinekit_menu' ) as $taxonomy ) {
		register_term_meta(
			$taxonomy,
			'dinekit_order',
			array(
				'type'              => 'integer',
				'description'       => __( 'Display order within DineKit menus.', 'dinekit' ),
				'single'            => true,
				'default'           => 0,
				'show_in_rest'      => true,
				'sanitize_callback' => 'absint',
			)
		);
	}

	register_post_meta(
		'dinekit_menu_item',
		'dinekit_badge',
		array(
			'type'              => 'string',
			'description'       => __( 'Optional badge, e.g. New, Popular, Chef\'s Special.', 'dinekit' ),
			'single'            => true,
			'default'           => '',
			'show_in_rest'      => true,
			'sanitize_callback' => 'sanitize_text_field',
			'auth_callback'     => __NAMESPACE__ . '\\can_edit_item',
		)
	);

	// Prep station for order-ticket routing: 'kitchen' (default) or 'bar'.
	register_post_meta(
		'dinekit_menu_item',
		'dinekit_station',
		array(
			'type'              => 'string',
			'description'       => __( 'Prep station for order tickets: kitchen or bar.', 'dinekit' ),
			'single'            => true,
			'default'           => 'kitchen',
			'show_in_rest'      => false,
			'sanitize_callback' => static function ( $v ) {
				return 'bar' === $v ? 'bar' : 'kitchen';
			},
			'auth_callback'     => __NAMESPACE__ . '\\can_edit_item',
		)
	);

	// Archived (not deleted). Dishes are never hard-deleted: past orders reference
	// them and reports read their titles. Archiving hides a dish from the builder,
	// the public menu and ordering, and is fully reversible. Mirrors the
	// `dinekit_order_archived` flag used for orders.
	register_post_meta(
		'dinekit_menu_item',
		'dinekit_item_archived',
		array(
			'type'              => 'integer',
			'description'       => __( 'Archived dishes are hidden everywhere but never deleted.', 'dinekit' ),
			'single'            => true,
			'default'           => 0,
			'show_in_rest'      => false,
			'sanitize_callback' => static function ( $v ) {
				return $v ? 1 : 0;
			},
			'auth_callback'     => __NAMESPACE__ . '\\can_edit_item',
		)
	);

	// Dish customizations: groups of options a diner can pick or remove.
	register_post_meta(
		'dinekit_menu_item',
		'dinekit_modifiers',
		array(
			'type'              => 'array',
			'description'       => __( 'Customization groups (removable ingredients + choice options).', 'dinekit' ),
			'single'            => true,
			'default'           => array(),
			'show_in_rest'      => false,
			'sanitize_callback' => __NAMESPACE__ . '\\sanitize_modifiers',
			'auth_callback'     => __NAMESPACE__ . '\\can_edit_item',
		)
	);
}

/**
 * Option name holding the shared customization groups ("option groups"): one
 * group defined once, referenced by any number of dishes.
 */
const OPTION_GROUPS = 'dinekit_option_groups';

/**
 * Sanitize the modifiers structure: an array of groups, each with a name, a
 * type ("remove" ingredients | "choose" options), min/max selectable, and a
 * list of options ({ label, price }). One model covers "no onions" and
 * "choose your base / sauce / toppings" for any dish.
 *
 * An entry may instead be a reference to a shared group, { ref: "og_..." },
 * kept in place so a dish can mix its own groups with shared ones in order.
 *
 * @param mixed $value Raw meta value.
 * @return array<int,array<string,mixed>>
 */
function sanitize_modifiers( $value ) {
	if ( ! is_array( $value ) ) {
		return array();
	}
	$clean = array();
	$refs  = array();
	foreach ( $value as $group ) {
		if ( ! is_array( $group ) ) {
			continue;
		}
		if ( isset( $group['ref'] ) ) {
			$ref = sanitize_group_id( $group['ref'] );
			if ( '' !== $ref && ! isset( $refs[ $ref ] ) ) {
				$refs[ $ref ] = true;
				$clean[]      = array( 'ref' => $ref );
			}
			continue;
		}
		$row = sanitize_group( $group );
		if ( null !== $row ) {
			$clean[] = $row;
		}
	}
	return $clean;
}

/**
 * Sanitize one customization group. Null when it has no name and no options.
 *
 * @param array<string,mixed> $group Raw group.
 * @return array<string,mixed>|null
 */
function sanitize_group( $group ) {
	$name = isset( $group['name'] ) ? sanitize_text_field( (string) $group['name'] ) : '';
	$type = ( isset( $group['type'] ) && 'remove' === $group['type'] ) ? 'remove' : 'choose';
	$min  = isset( $group['min'] ) ? absint( $group['min'] ) : 0;
	$max  = isset( $group['max'] ) ? absint( $group['max'] ) : 0;

	$options = array();
	if ( isset( $group['options'] ) && is_array( $group['options'] ) ) {
		foreach ( $group['options'] as $opt ) {
			if ( ! is_array( $opt ) ) {
				continue;
			}
			$label = isset( $opt['label'] ) ? sanitize_text_field( (string) $opt['label'] ) : '';
			if ( '' === $label ) {
				continue;
			}
			$options[] = array(
				'label'    => $label,
				'price'    => isset( $opt['price'] ) ? tidy_amount( sanitize_text_field( (string) $opt['price'] ) ) : '',
				// Optional per-option cost (private) + calories, for ingredient-level detail.
				'cost'     => isset( $opt['cost'] ) ? preg_replace( '/[^0-9.]/', '', (string) $opt['cost'] ) : '',
				'calories' => isset( $opt['calories'] ) ? preg_replace( '/[^0-9]/', '', (string) $opt['calories'] ) : '',
				// Optional tax rate id for this option ('' = the group's, else the dish's).
				'tax'      => isset( $opt['tax'] ) && preg_match( '/^tr_[a-z0-9]{4,20}$/', (string) $opt['tax'] ) ? (string) $opt['tax'] : '',
			);
		}
	}
	if ( '' === $name && empty( $options ) ) {
		return null;
	}
	return array(
		'name'    => $name,
		'type'    => $type,
		'min'     => $min,
		'max'     => $max,
		'tax'     => isset( $group['tax'] ) && preg_match( '/^tr_[a-z0-9]{4,20}$/', (string) $group['tax'] ) ? (string) $group['tax'] : '',
		'options' => $options,
	);
}

/**
 * A shared group id ("og_" + lowercase letters/digits), or '' if malformed.
 *
 * @param mixed $id Raw id.
 * @return string
 */
function sanitize_group_id( $id ) {
	$id = is_scalar( $id ) ? (string) $id : '';
	return preg_match( '/^og_[a-z0-9]{6,20}$/', $id ) ? $id : '';
}

/**
 * All shared customization groups, keyed by id. Each row has an `id` plus the
 * same fields as a dish's own group.
 *
 * @param bool $refresh Drop the per-request cache first.
 * @return array<string,array<string,mixed>>
 */
function option_groups( $refresh = false ) {
	static $cache = null;
	if ( null !== $cache && ! $refresh ) {
		return $cache;
	}
	$raw = get_option( OPTION_GROUPS, array() );
	if ( ! is_array( $raw ) ) {
		$cache = array();
		return $cache;
	}
	$out = array();
	foreach ( $raw as $id => $group ) {
		$id = sanitize_group_id( $id );
		if ( '' === $id || ! is_array( $group ) ) {
			continue;
		}
		$row = sanitize_group( $group );
		if ( null === $row ) {
			$row = array(
				'name'    => '',
				'type'    => 'choose',
				'min'     => 0,
				'max'     => 0,
				'options' => array(),
			);
		}
		$out[ $id ] = array( 'id' => $id ) + $row;
	}
	$cache = $out;
	return $out;
}

/**
 * Persist the shared groups (keyed by id, without the id inside each row).
 *
 * @param array<string,array<string,mixed>> $groups Groups keyed by id.
 * @return void
 */
function save_option_groups( $groups ) {
	$store = array();
	foreach ( $groups as $id => $group ) {
		unset( $group['id'] );
		$store[ $id ] = $group;
	}
	update_option( OPTION_GROUPS, $store, false );
	option_groups( true );
}

/**
 * A dish's customizations with every shared-group reference expanded into the
 * live group. This is what guests, the POS and the price check see. References
 * to a deleted group are dropped. Expanded groups carry `shared` (their id).
 *
 * @param int|array<int,mixed> $item_or_mods Item ID, or an already-loaded raw array.
 * @return array<int,array<string,mixed>>
 */
function resolved_modifiers( $item_or_mods ) {
	$mods = is_array( $item_or_mods ) ? $item_or_mods : get_post_meta( (int) $item_or_mods, 'dinekit_modifiers', true );
	if ( ! is_array( $mods ) ) {
		return array();
	}
	$shared = null;
	$out    = array();
	foreach ( $mods as $group ) {
		if ( ! is_array( $group ) ) {
			continue;
		}
		if ( isset( $group['ref'] ) ) {
			if ( null === $shared ) {
				$shared = option_groups();
			}
			$ref = (string) $group['ref'];
			if ( isset( $shared[ $ref ] ) ) {
				$row = $shared[ $ref ];
				unset( $row['id'] );
				$row['shared'] = $ref;
				$out[]         = $row;
			}
			continue;
		}
		$out[] = $group;
	}
	return $out;
}

/**
 * The one rule for turning a typed price into money. Used wherever a price is
 * charged or added up (ordering, the till, QR ordering, Google's price data),
 * so every screen agrees. The order page and the till follow the same rule
 * (assets/js/dinekit-order.js priceNum(), src/lib/numbers.js priceNumber()).
 *
 * - Anything that is not a digit, dot, comma or minus is ignored ("£12" = 12).
 * - With both a dot and a comma, the last one is the decimal mark
 *   ("1,250.50" and "1.250,50" = 1250.5).
 * - A single comma followed by one or two digits is a decimal mark
 *   ("12,5" = 12.5); any other comma groups thousands ("1,250" = 1250).
 * - More than one dot groups thousands ("1.250.000").
 * - The result is whole cents (halves round up). No number = 0.
 *
 * @param mixed $raw Typed price.
 * @return float
 */
function price_number( $raw ) {
	if ( is_int( $raw ) || is_float( $raw ) ) {
		return round( (float) $raw, 2 );
	}
	$s   = preg_replace( '/[^0-9.,\-]/', '', (string) $raw );
	$neg = '' !== $s && '-' === $s[0];
	$s   = str_replace( '-', '', $s );
	$dot = strrpos( $s, '.' );
	$com = strrpos( $s, ',' );
	if ( false !== $dot && false !== $com ) {
		$s = $dot > $com ? str_replace( ',', '', $s ) : str_replace( ',', '.', str_replace( '.', '', $s ) );
	} elseif ( false !== $com ) {
		$s = preg_match( '/^[0-9]*,[0-9]{1,2}$/', $s ) ? str_replace( ',', '.', $s ) : str_replace( ',', '', $s );
	} elseif ( substr_count( $s, '.' ) > 1 ) {
		$s = str_replace( '.', '', $s );
	}
	$n = round( (float) $s, 2 );
	return $neg ? -$n : $n;
}

/**
 * Tidy a typed price before it is saved: a plain number with more than two
 * decimal places is rounded to two ("12.345" becomes "12.35"), because that
 * is what is charged. Everything else is kept exactly as typed ("12.5",
 * "12,50", "59", "Market price").
 *
 * @param string $amount Typed price.
 * @return string
 */
function tidy_amount( $amount ) {
	$amount = trim( (string) $amount );
	if ( preg_match( '/^([0-9]+)([.,])([0-9]{3,})$/', $amount, $m ) ) {
		$n = number_format( round( (float) ( $m[1] . '.' . $m[3] ), 2 ), 2, '.', '' );
		return '.' === $m[2] ? $n : str_replace( '.', ',', $n );
	}
	return $amount;
}

/**
 * Sanitize the prices array.
 *
 * @param mixed $value Raw meta value.
 * @return array<int,array{label:string,amount:string}>
 */
function sanitize_prices( $value ) {
	if ( ! is_array( $value ) ) {
		return array();
	}
	$clean = array();
	foreach ( $value as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$label  = isset( $row['label'] ) ? sanitize_text_field( (string) $row['label'] ) : '';
		$amount = isset( $row['amount'] ) ? tidy_amount( sanitize_text_field( (string) $row['amount'] ) ) : '';
		if ( '' === $label && '' === $amount ) {
			continue;
		}
		$clean[] = array(
			'label'  => $label,
			'amount' => $amount,
		);
	}
	return $clean;
}

/**
 * Meta edit permission check.
 *
 * @return bool
 */
function can_edit_item() {
	return current_user_can( 'edit_posts' );
}
