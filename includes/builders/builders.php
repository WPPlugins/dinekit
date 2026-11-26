<?php
/**
 * Page builder adapters: a native "DineKit" element for Elementor and Divi 5.
 *
 * Every adapter is deliberately thin. It offers one choice ("what to show"),
 * renders through the same shortcode handlers as everywhere else, and leaves
 * colours, fonts and layout to DineKit's own Design screen. Builders change
 * their styling APIs often; "render this shortcode" hardly ever changes, so
 * there is very little here to maintain. If a builder update ever breaks an
 * adapter, the shortcodes underneath keep every page working.
 *
 * Nothing here runs unless that builder is active: each hook below only
 * fires inside its own builder.
 *
 * @package DineKit
 */

namespace DineKit\Builders;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hook the adapters.
 *
 * @return void
 */
function init() {
	// Elementor.
	add_action( 'elementor/widgets/register', __NAMESPACE__ . '\\register_elementor_widget' );
	add_action( 'elementor/preview/enqueue_scripts', __NAMESPACE__ . '\\enqueue_preview_assets' );

	// Divi 5.
	add_action( 'divi_module_library_modules_dependency_tree', __NAMESPACE__ . '\\register_divi_module' );
	add_action( 'divi_visual_builder_assets_before_enqueue_scripts', __NAMESPACE__ . '\\register_divi_vb_script' );
	add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\maybe_enqueue_divi_preview_assets', 20 );

	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
}

/**
 * What the element can show, keyed by the value stored in the builder.
 *
 * @return array<string,string>
 */
function surfaces() {
	$list = array(
		'menu'     => __( 'Menu', 'dinekit' ),
		'order'    => __( 'Order page (takeaway and delivery)', 'dinekit' ),
		'booking'  => __( 'Booking form', 'dinekit' ),
		'hours'    => __( 'Opening hours', 'dinekit' ),
		'event'    => __( 'Event pre-order page', 'dinekit' ),
		'feedback' => __( 'Feedback page', 'dinekit' ),
	);
	if ( ! function_exists( '\\DineKit\\Ordering\\order_shortcode' ) ) {
		unset( $list['order'] );
	}
	if ( ! function_exists( '\\DineKit\\Bookings\\booking_shortcode' ) ) {
		unset( $list['booking'] );
	}
	return $list;
}

/**
 * The restaurant's menus, for the "Which menu" choice.
 *
 * @return array<string,string> Term id (as a string) => name. "0" = all menus.
 */
function menus() {
	$out   = array( '0' => __( 'All menus', 'dinekit' ) );
	$terms = get_terms(
		array(
			'taxonomy'   => 'dinekit_menu',
			'hide_empty' => false,
		)
	);
	if ( is_array( $terms ) ) {
		foreach ( $terms as $term ) {
			$out[ (string) $term->term_id ] = $term->name;
		}
	}
	return $out;
}

/**
 * Render one surface through its shortcode handler.
 *
 * @param string $surface Key from surfaces().
 * @param int    $menu    Menu term id, 0 = all.
 * @param string $heading Optional heading for the order page and booking form.
 * @return string HTML.
 */
function render( $surface, $menu = 0, $heading = '' ) {
	$surface = sanitize_key( (string) $surface );
	$menu    = max( 0, (int) $menu );
	$heading = trim( wp_strip_all_tags( (string) $heading ) );
	$atts    = array();
	if ( '' !== $heading ) {
		$atts['heading'] = $heading;
	}

	switch ( $surface ) {
		case 'order':
			if ( function_exists( '\\DineKit\\Ordering\\order_shortcode' ) ) {
				$atts['menu'] = $menu;
				return \DineKit\Ordering\order_shortcode( $atts );
			}
			break;
		case 'booking':
			if ( function_exists( '\\DineKit\\Bookings\\booking_shortcode' ) ) {
				return \DineKit\Bookings\booking_shortcode( $atts );
			}
			break;
		case 'hours':
			return \DineKit\Frontend\hours_shortcode( array() );
		case 'event':
			if ( function_exists( '\\DineKit\\Events\\event_shortcode' ) ) {
				return \DineKit\Events\event_shortcode( array() );
			}
			break;
		case 'feedback':
			if ( function_exists( '\\DineKit\\Reviews\\feedback_shortcode' ) ) {
				return \DineKit\Reviews\feedback_shortcode();
			}
			break;
		default:
			return \DineKit\Frontend\shortcode( array( 'menu' => $menu ) );
	}
	return '';
}

/**
 * The note shown under the element's settings in every builder.
 *
 * @return string Plain text.
 */
function design_note() {
	return __( 'Colours, fonts and layout come from DineKit > Design, so the menu looks the same on every page.', 'dinekit' );
}

/**
 * Link to DineKit's Design screen.
 *
 * @return string URL.
 */
function design_url() {
	return admin_url( 'admin.php?page=dinekit#/design' );
}

/**
 * Enqueue every DineKit front-end asset plus the builder re-scan script.
 *
 * Builder canvases insert elements after the page has loaded, often by AJAX,
 * so the assets a shortcode would normally enqueue never reach the canvas.
 * Loading them all up front (only inside the builder) lets the menu filter,
 * order page and booking form start up as soon as they appear.
 *
 * @return void
 */
function enqueue_preview_assets() {
	foreach ( array( 'dinekit-menu', 'dinekit-order', 'dinekit-booking', 'dinekit-event' ) as $handle ) {
		if ( wp_style_is( $handle, 'registered' ) ) {
			wp_enqueue_style( $handle );
		}
	}
	$deps = array();
	foreach ( array( 'dinekit-filter', 'dinekit-order', 'dinekit-booking', 'dinekit-event', 'dinekit-feedback' ) as $handle ) {
		if ( wp_script_is( $handle, 'registered' ) ) {
			wp_enqueue_script( $handle );
			$deps[] = $handle;
		}
	}
	wp_enqueue_script( 'dinekit-builders', DINEKIT_URL . 'assets/js/dinekit-builders.js', $deps, DINEKIT_VERSION, true );
}

/**
 * Register the Elementor widget.
 *
 * @param object $widgets_manager Elementor's widgets manager.
 * @return void
 */
function register_elementor_widget( $widgets_manager ) {
	if ( ! class_exists( '\\Elementor\\Widget_Base' ) || ! is_object( $widgets_manager ) || ! method_exists( $widgets_manager, 'register' ) ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/builders/class-elementor-widget.php';
	$widgets_manager->register( new Elementor_Widget() );
}

/**
 * Whether the Divi 5 builder APIs DineKit uses are present.
 *
 * @return bool
 */
function divi5_available() {
	return class_exists( '\\ET\\Builder\\Packages\\ModuleLibrary\\ModuleRegistration' )
		&& interface_exists( '\\ET\\Builder\\Framework\\DependencyManagement\\Interfaces\\DependencyInterface' );
}

/**
 * Add the DineKit module to Divi 5's module list.
 *
 * @param object $dependency_tree Divi's dependency tree.
 * @return void
 */
function register_divi_module( $dependency_tree ) {
	if ( ! divi5_available() || ! is_object( $dependency_tree ) || ! method_exists( $dependency_tree, 'add_dependency' ) ) {
		return;
	}
	require_once DINEKIT_DIR . 'includes/builders/class-divi-module.php';
	$dependency_tree->add_dependency( new Divi_Module() );
}

/**
 * Divi 5 module metadata, with translated labels and the live choices.
 *
 * The same file Divi registers on the server; the Visual Builder gets this
 * copy so the "Show" and "Which menu" lists hold real values.
 *
 * @return array<string,mixed>
 */
function divi_metadata() {
	$meta = wp_json_file_decode( DINEKIT_DIR . 'includes/builders/divi5/module.json', array( 'associative' => true ) );
	if ( ! is_array( $meta ) ) {
		return array();
	}

	$options = array();
	foreach ( surfaces() as $key => $label ) {
		$options[ $key ] = array( 'label' => $label );
	}
	$menu_options = array();
	foreach ( menus() as $id => $name ) {
		$menu_options[ (string) $id ] = array( 'label' => $name );
	}

	$fields = array(
		'dinekitSurface' => array( __( 'Show', 'dinekit' ), design_note(), $options ),
		'dinekitMenu'    => array( __( 'Which menu', 'dinekit' ), __( 'Used by Menu and Order page.', 'dinekit' ), $menu_options ),
		'dinekitHeading' => array( __( 'Heading', 'dinekit' ), __( 'Used by Order page and Booking form. Leave empty for the default.', 'dinekit' ), null ),
	);
	foreach ( $fields as $attr => $field ) {
		if ( ! isset( $meta['attributes'][ $attr ]['settings']['innerContent']['item'] ) ) {
			continue;
		}
		$item                = $meta['attributes'][ $attr ]['settings']['innerContent']['item'];
		$item['label']       = $field[0];
		$item['description'] = $field[1];
		if ( null !== $field[2] ) {
			$item['component']['props']['options'] = $field[2];
		}
		$meta['attributes'][ $attr ]['settings']['innerContent']['item'] = $item;
	}

	$meta['settings']['groups']['contentDineKit']['component']['props']['groupLabel'] = 'DineKit';

	return $meta;
}

/**
 * Register the Divi 5 Visual Builder script (runs only inside the builder).
 *
 * @return void
 */
function register_divi_vb_script() {
	if ( ! divi5_available() || ! class_exists( '\\ET\\Builder\\VisualBuilder\\Assets\\PackageBuildManager' ) ) {
		return;
	}
	\ET\Builder\VisualBuilder\Assets\PackageBuildManager::register_package_build(
		array(
			'name'    => 'dinekit-divi5',
			'version' => DINEKIT_VERSION,
			'script'  => array(
				'src'                => DINEKIT_URL . 'assets/js/dinekit-divi5.js',
				'deps'               => array( 'divi-module-library', 'divi-vendor-wp-hooks', 'divi-module', 'divi-vendor-react' ),
				'enqueue_top_window' => false,
				'enqueue_app_window' => true,
				'data_app_window'    => array(
					'metadata'   => divi_metadata(),
					'previewUrl' => esc_url_raw( rest_url( 'dinekit/v1/builder-preview' ) ),
					'nonce'      => wp_create_nonce( 'wp_rest' ),
					'loading'    => __( 'Loading DineKit…', 'dinekit' ),
				),
			),
		)
	);
}

/**
 * Inside the Divi Visual Builder canvas, load DineKit's front-end assets.
 *
 * @return void
 */
function maybe_enqueue_divi_preview_assets() {
	if ( divi5_available() && function_exists( 'et_core_is_fb_enabled' ) && et_core_is_fb_enabled() ) {
		enqueue_preview_assets();
	}
}

/**
 * REST route the Divi Visual Builder uses to draw the live preview.
 *
 * @return void
 */
function register_routes() {
	register_rest_route(
		'dinekit/v1',
		'/builder-preview',
		array(
			'methods'             => 'GET',
			'callback'            => __NAMESPACE__ . '\\preview',
			'permission_callback' => static function () {
				return current_user_can( 'edit_posts' );
			},
			'args'                => array(
				'surface' => array(
					'type'              => 'string',
					'default'           => 'menu',
					'sanitize_callback' => 'sanitize_key',
				),
				'menu'    => array(
					'type'              => 'integer',
					'default'           => 0,
					'sanitize_callback' => 'absint',
				),
				'heading' => array(
					'type'              => 'string',
					'default'           => '',
					'sanitize_callback' => 'sanitize_text_field',
				),
			),
		)
	);
}

/**
 * Preview HTML for one surface.
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function preview( $request ) {
	$surface = (string) $request->get_param( 'surface' );
	if ( ! array_key_exists( $surface, surfaces() ) ) {
		$surface = 'menu';
	}
	return rest_ensure_response(
		array(
			'html' => render( $surface, (int) $request->get_param( 'menu' ), (string) $request->get_param( 'heading' ) ),
		)
	);
}
