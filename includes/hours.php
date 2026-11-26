<?php
/**
 * Opening hours: storage, open-now logic, frontend render + LocalBusiness
 * schema. Data lives in the `dinekit_hours` option (portable, no tables).
 *
 * @package DineKit
 */

namespace DineKit\Hours;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const OPTION = 'dinekit_hours';

/**
 * Ordered day keys (Mon–Sun) with their display labels.
 *
 * @return array<string,string>
 */
function days() {
	return array(
		'mon' => __( 'Monday', 'dinekit' ),
		'tue' => __( 'Tuesday', 'dinekit' ),
		'wed' => __( 'Wednesday', 'dinekit' ),
		'thu' => __( 'Thursday', 'dinekit' ),
		'fri' => __( 'Friday', 'dinekit' ),
		'sat' => __( 'Saturday', 'dinekit' ),
		'sun' => __( 'Sunday', 'dinekit' ),
	);
}

/**
 * Default hours structure.
 *
 * @return array<string,mixed>
 */
function defaults() {
	$week = array();
	foreach ( array_keys( days() ) as $key ) {
		$week[ $key ] = array(); // Empty = closed.
	}
	return array(
		'week'     => $week,
		'holidays' => array(), // [ { date:Y-m-d, until:Y-m-d|'', closed:bool, periods:[{open,close}], note } ].
		'name'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
	);
}

/**
 * A sensible starting week — open 12:00–22:00 every day. Seeded on first install
 * and pre-filled in the setup wizard so the owner adjusts real, visible hours
 * rather than inheriting an invisible default.
 *
 * @return array<string,array<int,array{open:string,close:string}>>
 */
function default_week() {
	$week = array();
	foreach ( array_keys( days() ) as $key ) {
		$week[ $key ] = array(
			array(
				'open'  => '12:00',
				'close' => '22:00',
			),
		);
	}
	return $week;
}

/**
 * Seed the default week on first install. No-op if hours already exist, so an
 * upgrade never overwrites a venue's real hours.
 *
 * @return bool True if hours were seeded.
 */
function seed() {
	if ( false !== get_option( OPTION ) ) {
		return false;
	}
	$hours         = defaults();
	$hours['week'] = default_week();
	update_option( OPTION, $hours );
	return true;
}

/**
 * Get the stored hours (merged over defaults).
 *
 * @return array<string,mixed>
 */
function get() {
	$stored = get_option( OPTION );
	if ( ! is_array( $stored ) ) {
		return defaults();
	}
	return wp_parse_args( $stored, defaults() );
}

/**
 * Sanitize + save hours.
 *
 * @param array<string,mixed> $input Raw hours.
 * @return array<string,mixed> The saved (sanitized) hours.
 */
function save( $input ) {
	$clean = defaults();

	if ( isset( $input['name'] ) ) {
		$clean['name'] = sanitize_text_field( (string) $input['name'] );
	}

	if ( isset( $input['week'] ) && is_array( $input['week'] ) ) {
		foreach ( array_keys( days() ) as $key ) {
			$clean['week'][ $key ] = isset( $input['week'][ $key ] )
				? sanitize_periods( $input['week'][ $key ] )
				: array();
		}
	}

	if ( isset( $input['holidays'] ) && is_array( $input['holidays'] ) ) {
		foreach ( $input['holidays'] as $holiday ) {
			if ( ! is_array( $holiday ) || empty( $holiday['date'] ) ) {
				continue;
			}
			$date = preg_replace( '/[^0-9\-]/', '', (string) $holiday['date'] );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
				continue;
			}
			// Optional last day: the entry then covers every day from date to until.
			$until = isset( $holiday['until'] ) ? (string) $holiday['until'] : '';
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $until ) || $until <= $date ) {
				$until = '';
			}
			$clean['holidays'][] = array(
				'date'    => $date,
				'until'   => $until,
				'closed'  => ! empty( $holiday['closed'] ),
				'periods' => isset( $holiday['periods'] ) ? sanitize_periods( $holiday['periods'] ) : array(),
				'note'    => isset( $holiday['note'] ) ? sanitize_text_field( (string) $holiday['note'] ) : '',
			);
		}
	}

	update_option( OPTION, $clean );
	return $clean;
}

/**
 * Sanitize a list of {open,close} periods into HH:MM 24h strings.
 *
 * @param mixed $periods Raw periods.
 * @return array<int,array{open:string,close:string}>
 */
function sanitize_periods( $periods ) {
	if ( ! is_array( $periods ) ) {
		return array();
	}
	$clean = array();
	foreach ( $periods as $period ) {
		if ( ! is_array( $period ) ) {
			continue;
		}
		$open  = sanitize_time( isset( $period['open'] ) ? $period['open'] : '' );
		$close = sanitize_time( isset( $period['close'] ) ? $period['close'] : '' );
		if ( '' === $open || '' === $close ) {
			continue;
		}
		$clean[] = array(
			'open'  => $open,
			'close' => $close,
		);
	}
	return $clean;
}

/**
 * Normalise a time to HH:MM (24h) or '' if invalid.
 *
 * @param mixed $value Raw time.
 * @return string
 */
function sanitize_time( $value ) {
	$value = trim( (string) $value );
	if ( ! preg_match( '/^(\d{1,2}):(\d{2})$/', $value, $m ) ) {
		return '';
	}
	$h = (int) $m[1];
	$i = (int) $m[2];
	if ( $h > 23 || $i > 59 ) {
		return '';
	}
	return sprintf( '%02d:%02d', $h, $i );
}

/**
 * The holiday override for a date, or null. An entry for that one date wins
 * over a range covering it, so a venue can open for one day of a long closure.
 *
 * @param string $date Y-m-d.
 * @return array<string,mixed>|null
 */
function holiday_for( $date ) {
	$data  = get();
	$range = null;
	foreach ( (array) $data['holidays'] as $holiday ) {
		if ( ! is_array( $holiday ) || empty( $holiday['date'] ) ) {
			continue;
		}
		$until = empty( $holiday['until'] ) ? '' : (string) $holiday['until'];
		if ( '' === $until ) {
			if ( $holiday['date'] === $date ) {
				return $holiday;
			}
		} elseif ( null === $range && $date >= $holiday['date'] && $date <= $until ) {
			$range = $holiday;
		}
	}
	return $range;
}

/**
 * Current open/closed state and the next change, computed in the site timezone.
 *
 * @return array{open:bool,label:string,until:string,today_periods:array}
 */
function status() {
	$tz   = wp_timezone();
	$now  = new \DateTimeImmutable( 'now', $tz );
	$data = get();

	$day_key   = strtolower( $now->format( 'D' ) ); // mon, tue...
	$day_key   = substr( $day_key, 0, 3 );
	$today_str = $now->format( 'Y-m-d' );

	// Holiday override for today?
	$periods = null;
	$holiday = holiday_for( $today_str );
	if ( $holiday ) {
		// An "Open" date with no hours of its own is open as normal.
		if ( ! empty( $holiday['closed'] ) ) {
			$periods = array();
		} elseif ( ! empty( $holiday['periods'] ) ) {
			$periods = $holiday['periods'];
		}
	}
	if ( null === $periods ) {
		$periods = isset( $data['week'][ $day_key ] ) ? $data['week'][ $day_key ] : array();
	}

	$open     = false;
	$until    = '';
	$until_ts = 0;
	foreach ( $periods as $p ) {
		$start = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $today_str . ' ' . $p['open'], $tz );
		$end   = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $today_str . ' ' . $p['close'], $tz );
		if ( ! $start || ! $end ) {
			continue;
		}
		if ( $end <= $start ) {
			$end = $end->modify( '+1 day' ); // Over-midnight period.
		}
		if ( $now >= $start && $now < $end ) {
			$open = true;
			// `until` is display-only and loses the day for over-midnight periods;
			// `until_ts` is what callers should do arithmetic on (order cutoffs).
			$until    = $end->format( 'H:i' );
			$until_ts = $end->getTimestamp();
			break;
		}
	}

	return array(
		'open'          => $open,
		'label'         => $open ? __( 'Open now', 'dinekit' ) : __( 'Closed now', 'dinekit' ),
		'until'         => $until,
		'until_ts'      => $until_ts,
		'today_periods' => $periods,
	);
}

/**
 * Format a stored "H:i" time for display, following Settings → General → Time
 * format — so a US site shows "7:30 PM" while a UK one keeps "19:30". This is
 * the one place that rule lives: every diner-facing time (booking slots,
 * confirmations, emails, SMS) must go through here rather than printing the
 * stored value raw. Storage stays H:i; only the display changes.
 *
 * @param string $hi Time as H:i (or H:i:s).
 * @return string Formatted time, or the input untouched if it isn't a time.
 */
function format_time( $hi ) {
	$clean = sanitize_time( substr( trim( (string) $hi ), 0, 5 ) );
	if ( '' === $clean ) {
		return (string) $hi;
	}
	$fmt = (string) get_option( 'time_format' );
	if ( '' === $fmt ) {
		$fmt = 'g:i A';
	}
	$tz = wp_timezone();
	$dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', wp_date( 'Y-m-d', null, $tz ) . ' ' . $clean, $tz );
	if ( ! $dt ) {
		return (string) $hi;
	}
	// wp_date() (not ->format()) so "AM"/"PM" come out translated.
	return wp_date( $fmt, $dt->getTimestamp(), $tz );
}

/**
 * Format a period for display, e.g. "9:00 AM – 5:00 PM".
 *
 * @param array{open:string,close:string} $p Period.
 * @return string
 */
function format_period( $p ) {
	if ( '' === sanitize_time( $p['open'] ) || '' === sanitize_time( $p['close'] ) ) {
		return '';
	}
	return format_time( $p['open'] ) . ' – ' . format_time( $p['close'] );
}

/**
 * Render the opening-hours table (block + shortcode).
 *
 * @param array<string,mixed> $args show_status (bool), title (string), align (left | center | right), width (e.g. 600px, 100%).
 * @return string
 */
function render( $args = array() ) {
	$args  = wp_parse_args(
		$args,
		array(
			'show_status' => true,
			'title'       => '',
			'align'       => '',
			'width'       => '',
		)
	);
	$align = in_array( $args['align'], array( 'center', 'right' ), true ) ? ' dinekit-hours--' . $args['align'] : '';
	// A plain number means pixels; otherwise a simple CSS length or "none"/"full".
	$width = strtolower( trim( (string) $args['width'] ) );
	if ( in_array( $width, array( 'full', 'none' ), true ) ) {
		$width = '100%';
	} elseif ( preg_match( '/^[0-9]+(\.[0-9]+)?$/', $width ) ) {
		$width .= 'px';
	} elseif ( ! preg_match( '/^[0-9]+(\.[0-9]+)?(px|%|em|rem|vw|ch)$/', $width ) ) {
		$width = '';
	}
	$style = '' !== $width ? ' style="--dinekit-hours-width:' . esc_attr( $width ) . '"' : '';
	$data  = get();
	$state = status();
	$today = strtolower( substr( ( new \DateTimeImmutable( 'now', wp_timezone() ) )->format( 'D' ), 0, 3 ) );

	ob_start();
	?>
	<div class="dinekit-hours<?php echo esc_attr( $align ); ?>"<?php echo $style; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from an escaped, pattern-checked length. ?>>
		<?php if ( $args['title'] ) : ?>
			<h3 class="dinekit-hours__title"><?php echo esc_html( $args['title'] ); ?></h3>
		<?php endif; ?>

		<?php if ( $args['show_status'] ) : ?>
			<p class="dinekit-hours__status <?php echo $state['open'] ? 'is-open' : 'is-closed'; ?>">
				<span class="dinekit-hours__dot" aria-hidden="true"></span>
				<span class="dinekit-hours__state"><?php echo esc_html( $state['label'] ); ?></span>
				<?php if ( $state['open'] && $state['until'] ) : ?>
					<span class="dinekit-hours__until">
						<?php
						/* translators: %s: closing time. */
						printf( esc_html__( 'until %s', 'dinekit' ), esc_html( $state['until'] ) );
						?>
					</span>
				<?php endif; ?>
			</p>
		<?php endif; ?>

		<table class="dinekit-hours__table">
			<tbody>
				<?php foreach ( days() as $key => $label ) : ?>
					<?php $periods = isset( $data['week'][ $key ] ) ? $data['week'][ $key ] : array(); ?>
					<tr class="<?php echo $key === $today ? 'is-today' : ''; ?>">
						<th scope="row"><?php echo esc_html( $label ); ?></th>
						<td>
							<?php
							if ( empty( $periods ) ) {
								echo '<span class="dinekit-hours__closed">' . esc_html__( 'Closed', 'dinekit' ) . '</span>';
							} else {
								$parts = array();
								foreach ( $periods as $p ) {
									$parts[] = esc_html( format_period( $p ) );
								}
								echo implode( ', ', $parts ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php
	echo schema_jsonld( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	return (string) ob_get_clean();
}

/**
 * LocalBusiness openingHoursSpecification JSON-LD.
 *
 * @param array<string,mixed> $data Hours data.
 * @return string
 */
function schema_jsonld( $data ) {
	$map  = array(
		'mon' => 'Monday',
		'tue' => 'Tuesday',
		'wed' => 'Wednesday',
		'thu' => 'Thursday',
		'fri' => 'Friday',
		'sat' => 'Saturday',
		'sun' => 'Sunday',
	);
	$spec = array();
	foreach ( $map as $key => $schema_day ) {
		$periods = isset( $data['week'][ $key ] ) ? $data['week'][ $key ] : array();
		foreach ( $periods as $p ) {
			$spec[] = array(
				'@type'     => 'OpeningHoursSpecification',
				'dayOfWeek' => $schema_day,
				'opens'     => $p['open'],
				'closes'    => $p['close'],
			);
		}
	}
	// The restaurant's own address, region-aware, for local SEO.
	require_once DINEKIT_DIR . 'includes/settings.php';
	$s       = \DineKit\Settings\get();
	$address = array_filter(
		array(
			'streetAddress'   => (string) $s['addr_street'],
			'addressLocality' => (string) $s['addr_city'],
			'addressRegion'   => (string) $s['addr_region'],
			'postalCode'      => (string) $s['addr_postcode'],
			'addressCountry'  => (string) $s['country'],
		),
		static function ( $v ) {
			return '' !== $v;
		}
	);

	// Emit the LocalBusiness node if we have EITHER opening hours or an address.
	if ( empty( $spec ) && empty( $address ) ) {
		return '';
	}

	$node = array(
		'@context' => 'https://schema.org',
		'@type'    => \DineKit\Settings\venue_schema_type(),
		'name'     => $data['name'] ? $data['name'] : wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
	);
	if ( ! empty( $address ) ) {
		$node['address'] = array_merge( array( '@type' => 'PostalAddress' ), $address );
	}
	if ( ! empty( $spec ) ) {
		$node['openingHoursSpecification'] = $spec;
	}
	// JSON_HEX_TAG hex-escapes < and > so no stored value can break out of the
	// <script> element.
	return '<script type="application/ld+json">' .
		wp_json_encode( $node, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE ) . '</script>';
}
