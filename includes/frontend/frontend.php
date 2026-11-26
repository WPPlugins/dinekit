<?php
/**
 * Frontend integration: the dinekit/menu block, the [dinekit_menu] shortcode
 * and the scoped stylesheet.
 *
 * @package DineKit
 */

namespace DineKit\Frontend;

use DineKit\Render;
use DineKit\Hours;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hook frontend features.
 *
 * @return void
 */
function init() {
	require_once DINEKIT_DIR . 'includes/frontend/render.php';
	require_once DINEKIT_DIR . 'includes/hours.php';
	add_action( 'init', __NAMESPACE__ . '\\register' );
	add_shortcode( 'dinekit_menu', __NAMESPACE__ . '\\shortcode' );
	add_shortcode( 'dinekit_hours', __NAMESPACE__ . '\\hours_shortcode' );
	add_action( 'admin_bar_menu', __NAMESPACE__ . '\\admin_bar_link', 90 );
}

/**
 * Admin-bar shortcut on DineKit's public pages: viewing your own live menu /
 * ordering / booking page, one click gets you back to the matching DineKit
 * screen — "how do I get back to the system?" answered where it's asked.
 *
 * @param \WP_Admin_Bar $bar Admin bar.
 * @return void
 */
function admin_bar_link( $bar ) {
	if ( is_admin() || ! is_singular() || ! current_user_can( 'edit_posts' ) ) {
		return;
	}
	$post = get_post();
	if ( ! $post ) {
		return;
	}
	$content = (string) $post->post_content;
	$view    = '';
	if ( has_shortcode( $content, 'dinekit_order' ) ) {
		$view = 'orders';
	} elseif ( has_shortcode( $content, 'dinekit_booking' ) ) {
		$view = 'bookings';
	} elseif ( has_shortcode( $content, 'dinekit_menu' ) || str_contains( $content, 'wp:dinekit/menu' ) ) {
		$view = 'builder';
	} elseif ( has_shortcode( $content, 'dinekit_hours' ) ) {
		$view = 'hours';
	}
	if ( '' === $view ) {
		return;
	}
	$bar->add_node(
		array(
			'id'    => 'dinekit-manage',
			'title' => '🍽 ' . __( 'Manage in DineKit', 'dinekit' ),
			'href'  => admin_url( 'admin.php?page=dinekit#/' . $view ),
		)
	);
}

/**
 * Register the stylesheet, the editor script and the block.
 *
 * @return void
 */
function register() {
	wp_register_style( 'dinekit-menu', DINEKIT_URL . 'assets/css/menu.css', array(), DINEKIT_VERSION );
	wp_register_script( 'dinekit-filter', DINEKIT_URL . 'assets/js/dinekit-filter.js', array(), DINEKIT_VERSION, true );

	wp_register_script(
		'dinekit-menu-editor',
		DINEKIT_URL . 'assets/block/menu-editor.js',
		array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-server-side-render', 'wp-i18n', 'wp-api-fetch' ),
		DINEKIT_VERSION,
		true
	);
	wp_set_script_translations( 'dinekit-menu-editor', 'dinekit', DINEKIT_DIR . 'languages' );

	wp_register_script(
		'dinekit-hours-editor',
		DINEKIT_URL . 'assets/block/hours-editor.js',
		array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-server-side-render', 'wp-i18n' ),
		DINEKIT_VERSION,
		true
	);
	wp_set_script_translations( 'dinekit-hours-editor', 'dinekit', DINEKIT_DIR . 'languages' );

	if ( function_exists( 'register_block_type' ) ) {
		register_block_type(
			DINEKIT_DIR . 'blocks/menu',
			array( 'render_callback' => __NAMESPACE__ . '\\render_block' )
		);
		register_block_type(
			DINEKIT_DIR . 'blocks/hours',
			array( 'render_callback' => __NAMESPACE__ . '\\render_hours_block' )
		);
	}
}

/**
 * Render the hours block.
 *
 * @param array<string,mixed> $attributes Block attributes.
 * @return string
 */
function render_hours_block( $attributes ) {
	wp_enqueue_style( 'dinekit-menu' );
	return Hours\render(
		array(
			'show_status' => ! isset( $attributes['showStatus'] ) || (bool) $attributes['showStatus'],
			'title'       => isset( $attributes['title'] ) ? (string) $attributes['title'] : '',
			// The block editor's own alignment control (Align centre / right).
			'align'       => isset( $attributes['align'] ) ? (string) $attributes['align'] : '',
		)
	);
}

/**
 * [dinekit_hours] shortcode.
 *
 * @param array<string,string>|string $atts Attributes.
 * @return string
 */
function hours_shortcode( $atts ) {
	$atts = shortcode_atts(
		array(
			'status' => 'yes',
			'title'  => '',
			'align'  => '',
			'width'  => '',
		),
		$atts,
		'dinekit_hours'
	);
	wp_enqueue_style( 'dinekit-menu' );
	return Hours\render(
		array(
			'show_status' => in_array( strtolower( (string) $atts['status'] ), array( 'yes', 'true', '1', 'on' ), true ),
			'title'       => (string) $atts['title'],
			'align'       => 'centre' === strtolower( (string) $atts['align'] ) ? 'center' : strtolower( (string) $atts['align'] ),
			'width'       => (string) $atts['width'],
		)
	);
}

/**
 * Map block attributes to renderer args and output the menu.
 *
 * @param array<string,mixed> $attributes Block attributes.
 * @return string
 */
function render_block( $attributes ) {
	wp_enqueue_style( 'dinekit-menu' );

	$show_filter = ! isset( $attributes['showFilter'] ) || (bool) $attributes['showFilter'];
	if ( $show_filter ) {
		wp_enqueue_script( 'dinekit-filter' );
	}

	$args = array(
		'menu'             => isset( $attributes['menu'] ) ? (int) $attributes['menu'] : 0,
		'sections'         => isset( $attributes['sections'] ) ? array_map( 'intval', (array) $attributes['sections'] ) : array(),
		'layout'           => isset( $attributes['layout'] ) ? (string) $attributes['layout'] : 'list',
		'columns'          => isset( $attributes['columns'] ) ? (int) $attributes['columns'] : 0,
		'show_images'      => ! isset( $attributes['showImages'] ) || (bool) $attributes['showImages'],
		'show_allergens'   => ! isset( $attributes['showAllergens'] ) || (bool) $attributes['showAllergens'],
		'show_dietary'     => ! isset( $attributes['showDietary'] ) || (bool) $attributes['showDietary'],
		'show_matrix'      => ! isset( $attributes['showMatrix'] ) || (bool) $attributes['showMatrix'],
		'show_filter'      => $show_filter,
		'filter_style'     => isset( $attributes['filterStyle'] ) ? (string) $attributes['filterStyle'] : 'chips',
		'allergen_display' => isset( $attributes['allergensAs'] ) ? (string) $attributes['allergensAs'] : 'icons',
	);

	return Render\menu( $args );
}

/**
 * Turn a shortcode's menu="" value into a dinekit_menu term id.
 *
 * Accepts the id (as the Design view copies it), the slug or the menu's
 * name, so menu="Lunch" works for people writing shortcodes by hand.
 *
 * @param mixed $value Raw attribute value.
 * @return int Term id, 0 for "all menus", -1 when a name matched nothing.
 */
function resolve_menu_attr( $value ) {
	$value = trim( (string) $value );
	if ( '' === $value || '0' === $value ) {
		return 0;
	}
	if ( ctype_digit( $value ) ) {
		return (int) $value;
	}
	$term = get_term_by( 'slug', sanitize_title( $value ), 'dinekit_menu' );
	if ( ! $term ) {
		$term = get_term_by( 'name', $value, 'dinekit_menu' );
	}
	return $term ? (int) $term->term_id : -1;
}

/**
 * [dinekit_menu] shortcode handler.
 *
 * Attributes: menu (id, slug or name), sections (comma ids), layout, images,
 * allergens, dietary, matrix (yes/no).
 *
 * @param array<string,string>|string $atts Shortcode attributes.
 * @return string
 */
function shortcode( $atts ) {
	$atts = shortcode_atts(
		array(
			'menu'         => 0,
			'sections'     => '',
			'layout'       => 'list',
			'columns'      => 0,
			'images'       => 'yes',
			'allergens'    => 'yes',
			'dietary'      => 'yes',
			'matrix'       => 'yes',
			'filter'       => 'yes',
			'filter_style' => 'chips',
			'allergens_as' => 'icons',
			'order_link'   => 'yes',
		),
		$atts,
		'dinekit_menu'
	);

	wp_enqueue_style( 'dinekit-menu' );

	$truthy = static function ( $value ) {
		return in_array( strtolower( (string) $value ), array( 'yes', 'true', '1', 'on' ), true );
	};

	$menu_id     = resolve_menu_attr( $atts['menu'] );
	$sections    = array_filter( array_map( 'intval', explode( ',', (string) $atts['sections'] ) ) );
	$show_filter = $truthy( $atts['filter'] );
	if ( $show_filter ) {
		wp_enqueue_script( 'dinekit-filter' );
	}

	// A menu name we can't match used to fall back to "all menus" with no
	// hint why. Visitors still get that (no blank page on a live site), but
	// whoever can edit the page is told what to fix.
	$notice = '';
	if ( -1 === $menu_id ) {
		$menu_id = 0;
		if ( current_user_can( 'edit_posts' ) ) {
			$notice = '<p class="dinekit-shortcode-notice" style="padding:8px 12px;border-left:4px solid #d63638;background:#fcf0f1;">'
				. sprintf(
					/* translators: %s: the menu value typed into the shortcode. */
					esc_html__( 'DineKit: there is no menu called "%s", so all menus are shown. Check the spelling, or copy the shortcode from DineKit > Design & Preview. (Only people who can edit this page see this note.)', 'dinekit' ),
					esc_html( (string) $atts['menu'] )
				)
				. '</p>';
		}
	}

	return $notice . Render\menu(
		array(
			'menu'             => $menu_id,
			'sections'         => $sections,
			'layout'           => (string) $atts['layout'],
			'columns'          => (int) $atts['columns'],
			'show_images'      => $truthy( $atts['images'] ),
			'show_allergens'   => $truthy( $atts['allergens'] ),
			'show_dietary'     => $truthy( $atts['dietary'] ),
			'show_matrix'      => $truthy( $atts['matrix'] ),
			'show_filter'      => $show_filter,
			'filter_style'     => (string) $atts['filter_style'],
			'allergen_display' => (string) $atts['allergens_as'],
			'order_link'       => $truthy( $atts['order_link'] ),
		)
	);
}
