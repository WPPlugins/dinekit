<?php
/**
 * The "DineKit" Elementor widget. Loaded only when Elementor registers widgets.
 *
 * @package DineKit
 */

namespace DineKit\Builders;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One widget for every DineKit surface. No style controls on purpose: the
 * design lives in DineKit > Design (see builders.php).
 */
class Elementor_Widget extends \Elementor\Widget_Base {

	/**
	 * Widget slug.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'dinekit';
	}

	/**
	 * Widget title.
	 *
	 * @return string
	 */
	public function get_title() {
		return 'DineKit';
	}

	/**
	 * Widget icon.
	 *
	 * @return string
	 */
	public function get_icon() {
		return 'eicon-menu-card';
	}

	/**
	 * Panel categories.
	 *
	 * @return string[]
	 */
	public function get_categories() {
		return array( 'general' );
	}

	/**
	 * Search keywords.
	 *
	 * @return string[]
	 */
	public function get_keywords() {
		return array( 'dinekit', 'menu', 'restaurant', 'order', 'booking', 'allergens', 'hours' );
	}

	/**
	 * Our output changes with menus and opening hours, so never cache it.
	 *
	 * @return bool
	 */
	protected function is_dynamic_content(): bool {
		return true;
	}

	/**
	 * Controls: what to show, which menu, an optional heading.
	 *
	 * @return void
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'dinekit_content',
			array(
				'label' => 'DineKit',
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'surface',
			array(
				'label'   => __( 'Show', 'dinekit' ),
				'type'    => \Elementor\Controls_Manager::SELECT,
				'default' => 'menu',
				'options' => surfaces(),
			)
		);

		$this->add_control(
			'menu',
			array(
				'label'     => __( 'Which menu', 'dinekit' ),
				'type'      => \Elementor\Controls_Manager::SELECT,
				'default'   => '0',
				'options'   => menus(),
				'condition' => array( 'surface' => array( 'menu', 'order' ) ),
			)
		);

		$this->add_control(
			'heading',
			array(
				'label'       => __( 'Heading', 'dinekit' ),
				'type'        => \Elementor\Controls_Manager::TEXT,
				'default'     => '',
				'placeholder' => __( 'Leave empty for the default', 'dinekit' ),
				'condition'   => array( 'surface' => array( 'order', 'booking' ) ),
			)
		);

		$this->add_control(
			'design_note',
			array(
				'type' => \Elementor\Controls_Manager::RAW_HTML,
				'raw'  => esc_html( design_note() ) . ' <a href="' . esc_url( design_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open DineKit Design', 'dinekit' ) . '</a>',
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Front end and editor preview: the same output as the shortcode.
	 *
	 * @return void
	 */
	protected function render() {
		$settings = $this->get_settings_for_display();
		$html     = namespace\render(
			isset( $settings['surface'] ) ? (string) $settings['surface'] : 'menu',
			isset( $settings['menu'] ) ? (int) $settings['menu'] : 0,
			isset( $settings['heading'] ) ? (string) $settings['heading'] : ''
		);
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the shortcode handlers escape their own output.
	}
}
