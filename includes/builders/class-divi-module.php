<?php
/**
 * The "DineKit" Divi 5 module. Loaded only when Divi 5 builds its module list.
 *
 * @package DineKit
 */

namespace DineKit\Builders;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers module.json with Divi and renders through the shortcode handlers.
 */
class Divi_Module implements \ET\Builder\Framework\DependencyManagement\Interfaces\DependencyInterface {

	/**
	 * Register the module on init, as Divi expects.
	 *
	 * @return void
	 */
	public function load() {
		$folder = DINEKIT_DIR . 'includes/builders/divi5/';
		$cb     = array( self::class, 'render_callback' );
		$fn     = static function () use ( $folder, $cb ) {
			\ET\Builder\Packages\ModuleLibrary\ModuleRegistration::register_module( $folder, array( 'render_callback' => $cb ) );
		};
		if ( did_action( 'init' ) ) {
			$fn();
		} else {
			add_action( 'init', $fn );
		}
	}

	/**
	 * Read one stored module value.
	 *
	 * @param array<string,mixed> $attrs Module attributes.
	 * @param string              $key   Attribute name.
	 * @param string              $fallback Default.
	 * @return string
	 */
	private static function value( $attrs, $key, $fallback ) {
		if ( isset( $attrs[ $key ]['innerContent']['desktop']['value'] ) && is_scalar( $attrs[ $key ]['innerContent']['desktop']['value'] ) ) {
			return (string) $attrs[ $key ]['innerContent']['desktop']['value'];
		}
		return $fallback;
	}

	/**
	 * Front-end render.
	 *
	 * @param array<string,mixed> $attrs    Saved attributes.
	 * @param string              $content  Inner content (unused, no children).
	 * @param \WP_Block           $block    Parsed block.
	 * @param object              $elements Divi ModuleElements.
	 * @return string
	 */
	public static function render_callback( $attrs, $content, $block, $elements ) {
		$attrs = is_array( $attrs ) ? $attrs : array();
		$html  = namespace\render(
			self::value( $attrs, 'dinekitSurface', 'menu' ),
			(int) self::value( $attrs, 'dinekitMenu', '0' ),
			self::value( $attrs, 'dinekitHeading', '' )
		);

		$parsed = isset( $block->parsed_block ) && is_array( $block->parsed_block ) ? $block->parsed_block : array();
		$styles = ( is_object( $elements ) && method_exists( $elements, 'style_components' ) )
			? $elements->style_components( array( 'attrName' => 'module' ) )
			: '';

		return \ET\Builder\Packages\Module\Module::render(
			array(
				'orderIndex'     => isset( $parsed['orderIndex'] ) ? $parsed['orderIndex'] : null,
				'storeInstance'  => isset( $parsed['storeInstance'] ) ? $parsed['storeInstance'] : null,
				'attrs'          => $attrs,
				'elements'       => $elements,
				'id'             => isset( $parsed['id'] ) ? $parsed['id'] : '',
				'name'           => $block->block_type->name,
				'moduleCategory' => $block->block_type->category,
				'children'       => array( $styles, $html ),
			)
		);
	}
}
