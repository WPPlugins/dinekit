<?php
/**
 * Boxes on the main WordPress Dashboard (wp-admin home), so an owner who logs
 * into WordPress sees the restaurant at a glance without opening DineKit.
 *
 * Read-only. Each box links into the right DineKit screen, shows only to
 * people whose DineKit permission covers it, and can be switched off from
 * WordPress' own Screen Options. Everything runs on the Dashboard only
 * (wp_dashboard_setup), never on other admin pages. Money comes from the
 * same function Reports uses, so the numbers always agree.
 *
 * @package DineKit
 */

namespace DineKit\Admin\WpDashboard;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hook in.
 *
 * @return void
 */
function init() {
	add_action( 'wp_dashboard_setup', __NAMESPACE__ . '\\register' );
}

/**
 * Register the boxes this person may see.
 *
 * @return void
 */
function register() {
	require_once DINEKIT_DIR . 'includes/access.php';
	$can = static function ( $perm ) {
		return \DineKit\Access\can( $perm );
	};
	if ( ! $can( 'orders' ) && ! $can( 'bookings' ) && ! $can( 'reports' ) && ! $can( 'staff' ) && ! $can( 'settings' ) ) {
		return;
	}
	add_action( 'admin_head-index.php', __NAMESPACE__ . '\\styles' );
	if ( $can( 'orders' ) || $can( 'bookings' ) || $can( 'reports' ) ) {
		wp_add_dashboard_widget( 'dinekit_today', esc_html__( 'DineKit: today', 'dinekit' ), __NAMESPACE__ . '\\render_today' );
	}
	if ( $can( 'reports' ) ) {
		wp_add_dashboard_widget( 'dinekit_week', esc_html__( 'DineKit: this week\'s takings', 'dinekit' ), __NAMESPACE__ . '\\render_week' );
	}
	if ( $can( 'staff' ) ) {
		wp_add_dashboard_widget( 'dinekit_staff', esc_html__( 'DineKit: staff today', 'dinekit' ), __NAMESPACE__ . '\\render_staff' );
	}
	$attention = attention_items();
	if ( ! empty( $attention ) ) {
		wp_add_dashboard_widget(
			'dinekit_attention',
			esc_html__( 'DineKit: needs attention', 'dinekit' ),
			static function () use ( $attention ) {
				render_attention( $attention );
			}
		);
	}
}

/**
 * A link into one DineKit screen.
 *
 * @param string $view App view, e.g. "orders".
 * @return string
 */
function screen_url( $view ) {
	return admin_url( 'admin.php?page=dinekit#/' . $view );
}

/**
 * Money in the restaurant's currency.
 *
 * @param float|string $n Amount.
 * @return string
 */
function money( $n ) {
	require_once DINEKIT_DIR . 'includes/settings.php';
	$s      = \DineKit\Settings\get();
	$value  = number_format_i18n( (float) $n, 2 );
	$symbol = (string) $s['currency'];
	return 'after' === $s['currencyPosition'] ? $value . ' ' . $symbol : $symbol . $value;
}

/**
 * Money taken between two dates, exactly as Reports counts it.
 *
 * @param string $from Y-m-d.
 * @param string $to   Y-m-d.
 * @return float
 */
function taken( $from, $to ) {
	require_once DINEKIT_DIR . 'includes/reports.php';
	$refunds = array();
	$m       = \DineKit\Reports\money_between( $from, $to, $refunds );
	return (float) $m['net'];
}

/**
 * Live orders: waiting to be accepted, and open tabs.
 *
 * @return array{waiting:int,tabs:int}
 */
function order_counts() {
	require_once DINEKIT_DIR . 'includes/ordering/ordering.php';
	$ids     = get_posts(
		array(
			'post_type'      => 'dinekit_order',
			'post_status'    => 'publish',
			'posts_per_page' => 300, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- three days of orders, Dashboard only.
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'date_query'     => array( array( 'after' => '-3 days' ) ),
		)
	);
	$waiting = 0;
	$tabs    = 0;
	foreach ( $ids as $id ) {
		if ( '1' === (string) get_post_meta( $id, 'dinekit_order_archived', true ) || \DineKit\Ordering\awaiting_card_payment( (int) $id ) ) {
			continue;
		}
		$status = (string) get_post_meta( $id, 'dinekit_order_status', true );
		if ( 'new' === $status ) {
			++$waiting;
		}
		if ( 'dine_in' === (string) get_post_meta( $id, 'dinekit_order_channel', true ) && ! in_array( $status, array( 'completed', 'cancelled' ), true ) ) {
			++$tabs;
		}
	}
	return array(
		'waiting' => $waiting,
		'tabs'    => $tabs,
	);
}

/**
 * One row of a box: label, value, link.
 *
 * @param string $label Label.
 * @param string $value Value (already plain text).
 * @param string $view  App view to open.
 * @return void
 */
function row( $label, $value, $view ) {
	printf(
		'<li><a href="%1$s"><span>%2$s</span><strong>%3$s</strong></a></li>',
		esc_url( screen_url( $view ) ),
		esc_html( $label ),
		esc_html( $value )
	);
}

/**
 * Box: today. "Do I need to do anything right now?"
 *
 * @return void
 */
function render_today() {
	require_once DINEKIT_DIR . 'includes/access.php';
	echo '<ul class="dinekit-wpd">';
	if ( \DineKit\Access\can( 'bookings' ) ) {
		require_once DINEKIT_DIR . 'includes/dashboard.php';
		$covers   = 0;
		$bookings = 0;
		foreach ( \DineKit\Dashboard\bookings_where(
			array(
				'key'   => 'dinekit_date',
				'value' => current_time( 'Y-m-d' ),
			)
		) as $post ) {
			$status = (string) get_post_meta( $post->ID, 'dinekit_status', true );
			// Waitlist guests ("penciled in") are not coming yet.
			if ( in_array( $status, array( 'cancelled', 'no_show', 'provisional' ), true ) ) {
				continue;
			}
			++$bookings;
			$covers += (int) get_post_meta( $post->ID, 'dinekit_party', true );
		}
		/* translators: 1: number of bookings, 2: number of guests. */
		row( __( 'Bookings today', 'dinekit' ), sprintf( _n( '%1$d booking, %2$d guests', '%1$d bookings, %2$d guests', $bookings, 'dinekit' ), $bookings, $covers ), 'bookings' );
	}
	if ( \DineKit\Access\can( 'orders' ) ) {
		$counts = order_counts();
		row( __( 'Orders waiting to be accepted', 'dinekit' ), (string) $counts['waiting'], 'orders' );
		row( __( 'Open tabs', 'dinekit' ), (string) $counts['tabs'], 'pos' );
	}
	if ( \DineKit\Access\can( 'reports' ) ) {
		$today = current_time( 'Y-m-d' );
		row( __( 'Takings so far', 'dinekit' ), money( taken( $today, $today ) ), 'reports' );
	}
	echo '</ul>';
	printf( '<p class="dinekit-wpd__more"><a href="%1$s">%2$s</a></p>', esc_url( screen_url( 'home' ) ), esc_html__( 'Open DineKit', 'dinekit' ) );
}

/**
 * Box: takings per day for the last 7 days, against the week before.
 *
 * @return void
 */
function render_week() {
	$now   = (int) current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- site-local day maths.
	$days  = array();
	$total = 0.0;
	for ( $i = 6; $i >= 0; $i-- ) {
		$d          = gmdate( 'Y-m-d', $now - $i * DAY_IN_SECONDS );
		$v          = taken( $d, $d );
		$days[ $d ] = $v;
		$total     += $v;
	}
	$prev = taken( gmdate( 'Y-m-d', $now - 13 * DAY_IN_SECONDS ), gmdate( 'Y-m-d', $now - 7 * DAY_IN_SECONDS ) );
	$max  = max( 0.01, max( $days ) );

	echo '<div class="dinekit-wpd__bars" role="img" aria-label="' . esc_attr__( 'Takings per day for the last 7 days', 'dinekit' ) . '">';
	foreach ( $days as $d => $v ) {
		$h = max( 2, (int) round( ( $v / $max ) * 100 ) );
		printf(
			'<div class="dinekit-wpd__bar" title="%1$s"><span style="height:%2$d%%"></span><em>%3$s</em></div>',
			esc_attr( wp_date( 'D j M', (int) strtotime( $d . ' 12:00:00 UTC' ), new \DateTimeZone( 'UTC' ) ) . ': ' . money( $v ) ),
			(int) $h,
			esc_html( wp_date( 'D', (int) strtotime( $d . ' 12:00:00 UTC' ), new \DateTimeZone( 'UTC' ) ) )
		);
	}
	echo '</div>';
	echo '<ul class="dinekit-wpd">';
	row( __( 'Last 7 days', 'dinekit' ), money( $total ), 'reports' );
	row( __( 'The 7 days before', 'dinekit' ), money( $prev ), 'reports' );
	echo '</ul>';
	if ( $prev > 0 ) {
		$change = ( ( $total - $prev ) / $prev ) * 100;
		printf(
			'<p class="dinekit-wpd__note">%s</p>',
			esc_html(
				$change >= 0
					/* translators: %s: percentage. */
					? sprintf( __( '%s%% more than the week before.', 'dinekit' ), number_format_i18n( $change, 0 ) )
					/* translators: %s: percentage. */
					: sprintf( __( '%s%% less than the week before.', 'dinekit' ), number_format_i18n( abs( $change ), 0 ) )
			)
		);
	}
	echo '<p class="dinekit-wpd__note">' . esc_html__( 'Money taken after refunds, the same figure as Reports.', 'dinekit' ) . '</p>';
}

/**
 * Box: who is on shift today, and holiday requests waiting for an answer.
 *
 * @return void
 */
function render_staff() {
	$shift_ids = get_posts(
		array(
			'post_type'      => 'dinekit_shift',
			'post_status'    => 'publish',
			'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- one day's shifts.
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'meta_key'       => 'dinekit_shift_date', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => current_time( 'Y-m-d' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);
	$rows      = array();
	foreach ( $shift_ids as $sid ) {
		$staff_id = (int) get_post_meta( $sid, 'dinekit_shift_staff', true );
		$start    = (string) get_post_meta( $sid, 'dinekit_shift_start', true );
		$rows[]   = array(
			'start' => $start,
			'text'  => ( $staff_id && get_the_title( $staff_id ) ? get_the_title( $staff_id ) : __( 'A team member', 'dinekit' ) ),
			'when'  => clock( $start ) . '–' . clock( (string) get_post_meta( $sid, 'dinekit_shift_end', true ) ),
		);
	}
	usort(
		$rows,
		static function ( $a, $b ) {
			return strcmp( $a['start'], $b['start'] );
		}
	);
	$pending = get_posts(
		array(
			'post_type'      => 'dinekit_leave',
			'post_status'    => 'publish',
			'posts_per_page' => 100,
			'no_found_rows'  => true,
			'fields'         => 'ids',
			'meta_key'       => 'dinekit_leave_status', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'     => 'pending', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		)
	);

	if ( empty( $rows ) ) {
		echo '<p>' . esc_html__( 'Nobody is on the rota today.', 'dinekit' ) . '</p>';
	} else {
		echo '<ul class="dinekit-wpd">';
		foreach ( array_slice( $rows, 0, 12 ) as $r ) {
			row( $r['text'], $r['when'], 'staff' );
		}
		echo '</ul>';
		if ( count( $rows ) > 12 ) {
			/* translators: %d: number of further shifts. */
			echo '<p class="dinekit-wpd__note">' . esc_html( sprintf( _n( 'And %d more shift.', 'And %d more shifts.', count( $rows ) - 12, 'dinekit' ), count( $rows ) - 12 ) ) . '</p>';
		}
	}
	if ( ! empty( $pending ) ) {
		echo '<ul class="dinekit-wpd">';
		row( __( 'Holiday requests waiting for an answer', 'dinekit' ), (string) count( $pending ), 'staff' );
		echo '</ul>';
	}
}

/**
 * A stored H:i time in the site's own Time Format.
 *
 * @param string $hi Time.
 * @return string
 */
function clock( $hi ) {
	require_once DINEKIT_DIR . 'includes/hours.php';
	return \DineKit\Hours\format_time( $hi );
}

/**
 * Things worth a look, only those that exist right now.
 *
 * @return array<int,array{text:string,view:string}>
 */
function attention_items() {
	require_once DINEKIT_DIR . 'includes/access.php';
	$out = array();
	// Menu Builder access follows the WordPress editor capability (as in the app).
	if ( current_user_can( 'edit_others_posts' ) || \DineKit\Access\can( 'orders' ) ) {
		$out_of_stock = get_posts(
			array(
				'post_type'      => 'dinekit_menu_item',
				'post_status'    => 'publish',
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- ids only.
				'no_found_rows'  => true,
				'fields'         => 'ids',
				'meta_key'       => 'dinekit_stock', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => 'out', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		if ( ! empty( $out_of_stock ) ) {
			$out[] = array(
				/* translators: %d: number of dishes. */
				'text' => sprintf( _n( '%d dish is marked out of stock.', '%d dishes are marked out of stock.', count( $out_of_stock ), 'dinekit' ), count( $out_of_stock ) ),
				'view' => 'builder',
			);
		}
	}
	if ( \DineKit\Access\can( 'settings' ) ) {
		require_once DINEKIT_DIR . 'includes/webhooks.php';
		$failed = \DineKit\Webhooks\failed();
		if ( ! empty( $failed ) ) {
			$out[] = array(
				/* translators: %d: number of messages. */
				'text' => sprintf( _n( '%d webhook message could not be delivered.', '%d webhook messages could not be delivered.', count( $failed ), 'dinekit' ), count( $failed ) ),
				'view' => 'integrations',
			);
		}
		require_once DINEKIT_DIR . 'includes/languages.php';
		$langs = \DineKit\Languages\config()['languages'];
		if ( count( $langs ) > 1 ) {
			$todo = 0;
			foreach ( \DineKit\Languages\progress() as $p ) {
				$todo += max( 0, $p['menu']['total'] - $p['menu']['done'] ) + max( 0, $p['text']['total'] - $p['text']['done'] );
			}
			if ( $todo > 0 ) {
				$out[] = array(
					/* translators: %d: number of phrases. */
					'text' => sprintf( _n( '%d phrase is waiting to be translated.', '%d phrases are waiting to be translated.', $todo, 'dinekit' ), $todo ),
					'view' => 'languages',
				);
			}
		}
	}
	return $out;
}

/**
 * Box: needs attention.
 *
 * @param array<int,array{text:string,view:string}> $items Items.
 * @return void
 */
function render_attention( $items ) {
	echo '<ul class="dinekit-wpd dinekit-wpd--list">';
	foreach ( $items as $item ) {
		printf( '<li><a href="%1$s">%2$s</a></li>', esc_url( screen_url( $item['view'] ) ), esc_html( $item['text'] ) );
	}
	echo '</ul>';
}

/**
 * A few lines of CSS for the boxes, on the Dashboard only.
 *
 * @return void
 */
function styles() {
	echo '<style id="dinekit-wpd">'
		. '.dinekit-wpd{margin:0}.dinekit-wpd li{margin:0;border-bottom:1px solid #f0f0f1}.dinekit-wpd li:last-child{border-bottom:0}'
		. '.dinekit-wpd a{display:flex;justify-content:space-between;gap:12px;padding:8px 0;text-decoration:none}'
		. '.dinekit-wpd span{color:#50575e}.dinekit-wpd strong{color:#1d2327;white-space:nowrap}'
		. '.dinekit-wpd--list a{display:block}'
		. '.dinekit-wpd__more{margin:8px 0 0}.dinekit-wpd__note{color:#646970;margin:6px 0 0}'
		. '.dinekit-wpd__bars{display:flex;align-items:flex-end;gap:6px;height:110px;margin:4px 0 10px}'
		. '.dinekit-wpd__bar{flex:1;display:flex;flex-direction:column;justify-content:flex-end;height:100%;text-align:center}'
		. '.dinekit-wpd__bar span{display:block;background:#2271b1;border-radius:3px 3px 0 0;min-height:2px}'
		. '.dinekit-wpd__bar em{font-style:normal;font-size:11px;color:#646970;margin-top:4px}'
		. '</style>';
}
