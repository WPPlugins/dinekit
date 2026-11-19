<?php
/**
 * Public event pre-order page (server-rendered) for the [dinekit_event]
 * shortcode. Guests pick one dish per course and flag allergens/dietary needs;
 * assets/js/dinekit-event.js posts it to the public REST endpoint.
 *
 * @package DineKit
 */

namespace DineKit\Events\Form;

// Direct access guard.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Render the event page for a share token.
 *
 * @param string $token Share token.
 * @param string $group Optional group/company id (from a per-group share link).
 * @return string
 */
function render( $token, $group = '' ) {
	require_once DINEKIT_DIR . 'includes/events/events.php';
	$event = \DineKit\Events\event_by_token( $token );

	if ( ! $event || 'published' !== get_post_meta( $event->ID, 'dinekit_event_status', true ) ) {
		return '<div class="dinekit-booking dinekit-booking--off"><p>' .
			esc_html__( 'This event link is not valid.', 'dinekit' ) . '</p></div>';
	}

	wp_enqueue_style( 'dinekit-event' );
	wp_enqueue_script( 'dinekit-event' );
	require_once DINEKIT_DIR . 'includes/frontend/render.php'; // The language links.

	$menu     = (int) get_post_meta( $event->ID, 'dinekit_event_menu', true );
	$date     = (string) get_post_meta( $event->ID, 'dinekit_event_date', true );
	$time     = (string) get_post_meta( $event->ID, 'dinekit_event_time', true );
	$intro    = (string) get_post_meta( $event->ID, 'dinekit_event_intro', true );
	$deadline = (string) get_post_meta( $event->ID, 'dinekit_event_deadline', true );
	$courses  = $menu ? \DineKit\Events\courses( $menu ) : array();

	$closed = ( '' !== $deadline && strtotime( $deadline . ' 23:59:59' ) < (int) current_time( 'timestamp' ) );
	$cap    = (int) get_post_meta( $event->ID, 'dinekit_event_capacity', true );
	if ( ! $closed && $cap > 0 ) {
		$taken = count(
			get_posts(
				array(
					'post_type'      => 'dinekit_guest',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_key'       => 'dinekit_guest_event', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value'     => (int) $event->ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			)
		);
		if ( $taken >= $cap ) {
			$closed = true; // Event is at capacity — a submit is also blocked server-side.
		}
	}

	$group_name = '' !== $group ? \DineKit\Events\group_name( $event->ID, $group ) : '';

	// Events with table bookings: first the table, then the food per guest.
	$tables     = \DineKit\Events\Tables\enabled( $event->ID );
	$booking    = 0;
	$book_token = '';
	$seats_left = 0;
	if ( $tables ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- an unguessable token from the guest's own booking; read-only here.
		$book_token = isset( $_GET['b'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['b'] ) ) ) : '';
		$booking    = '' !== $book_token ? \DineKit\Events\Tables\booking_for( $event->ID, $book_token ) : 0;
		require_once DINEKIT_DIR . 'includes/events/rest.php';
		$deadline_x = \DineKit\Events\Rest\deadline_passed( $deadline );
		// "Closed" now means: no new tables. A booked party can still choose food
		// until the order-by date.
		$closed     = $deadline_x || ( ! $booking && ( 0 === \DineKit\Events\Tables\spaces_left( $event->ID ) || $date < wp_date( 'Y-m-d' ) ) );
		$seats_left = $booking ? max( 0, (int) get_post_meta( $booking, 'dinekit_party', true ) - \DineKit\Events\Tables\guests_in( $booking ) ) : 0;
	}

	$config = wp_json_encode(
		array(
			'restUrl' => esc_url_raw( rest_url( 'dinekit/v1/' ) ),
			'token'   => $token,
			'lang'    => function_exists( '\DineKit\Languages\current' ) ? \DineKit\Languages\current() : '',
			'group'   => '' !== $group_name ? $group : '',
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			// Table events: the booking this guest's choices belong to ('' = none yet).
			'booking' => $booking ? $book_token : '',
			'i18n'    => array(
				'nextGuest'    => __( 'Choose for the next guest', 'dinekit' ),
				'allChosen'    => __( 'Everyone at your table has chosen. See you there!', 'dinekit' ),
				/* translators: %d: guests at the table who still have to choose. */
				'guestsLeft'   => __( 'Guests at your table still to choose: %d', 'dinekit' ),
				'needTable'    => __( 'Please choose a sitting, how many of you are coming, and enter your name and email.', 'dinekit' ),
				'needName'     => __( 'Please enter your name.', 'dinekit' ),
				'needChoice'   => __( 'Please choose a dish for each course.', 'dinekit' ),
				'submitted'    => __( 'Your choices are in', 'dinekit' ),
				'genericError' => __( 'Sorry, something went wrong. Please try again.', 'dinekit' ),
				'networkError' => __( 'Network error — please try again.', 'dinekit' ),
			),
		),
		JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
	);

	$when = trim( $date . ( $time ? ' · ' . $time : '' ) );

	ob_start();
	?>
	<div class="dinekit-booking dinekit-event" data-dinekit-event="<?php echo esc_attr( $config ); ?>">
		<?php echo \DineKit\Render\render_languages(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts. ?>
		<h3 class="dinekit-booking__heading"><?php echo esc_html( $event->post_title ); ?></h3>
		<?php if ( '' !== $when ) : ?>
			<p class="dinekit-event__when"><?php echo esc_html( $when ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $group_name ) : ?>
			<p class="dinekit-booking__note">
				<?php
				/* translators: %s: company/group name. */
				echo esc_html( sprintf( __( 'Ordering as part of: %s', 'dinekit' ), $group_name ) );
				?>
			</p>
		<?php endif; ?>
		<?php if ( '' !== $intro ) : ?>
			<p class="dinekit-booking__intro"><?php echo esc_html( $intro ); ?></p>
		<?php endif; ?>

		<?php if ( $closed ) : ?>
			<p class="dinekit-booking__note"><?php esc_html_e( 'Orders for this event are now closed.', 'dinekit' ); ?></p>
		<?php elseif ( $tables && ! $booking ) : ?>
			<?php
			// Step 1: the table.
			require_once DINEKIT_DIR . 'includes/bookings/settings.php';
			require_once DINEKIT_DIR . 'includes/hours.php';
			$max_party = max( 1, (int) \DineKit\Bookings\Settings\get()['max_party'] );
			$left_all  = \DineKit\Events\Tables\spaces_left( $event->ID );
			if ( null !== $left_all ) {
				$max_party = max( 1, min( $max_party, $left_all ) );
			}
			$sits = \DineKit\Events\Tables\sittings( $event->ID );
			?>
			<form class="dinekit-booking__form dinekit-event__table-form" novalidate data-dk="event-table-form">
				<p class="dinekit-booking__note"><?php esc_html_e( 'First reserve your table. Then each guest chooses their food.', 'dinekit' ); ?></p>
				<div class="dinekit-booking__grid">
					<label class="dinekit-booking__field">
						<span><?php esc_html_e( 'Sitting', 'dinekit' ); ?></span>
						<select name="time" required>
							<?php foreach ( $sits as $sit ) : ?>
								<option value="<?php echo esc_attr( $sit ); ?>"><?php echo esc_html( \DineKit\Hours\format_time( $sit ) ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
					<label class="dinekit-booking__field">
						<span><?php esc_html_e( 'Guests', 'dinekit' ); ?></span>
						<select name="party" required>
							<?php for ( $n = 1; $n <= $max_party; $n++ ) : ?>
								<option value="<?php echo esc_attr( (string) $n ); ?>"<?php selected( 2, $n ); ?>><?php echo esc_html( (string) $n ); ?></option>
							<?php endfor; ?>
						</select>
					</label>
				</div>
				<div class="dinekit-booking__grid">
					<label class="dinekit-booking__field">
						<span><?php esc_html_e( 'Name', 'dinekit' ); ?></span>
						<input type="text" name="name" autocomplete="name" required>
					</label>
					<label class="dinekit-booking__field">
						<span><?php esc_html_e( 'Email', 'dinekit' ); ?></span>
						<input type="email" name="email" autocomplete="email" required>
					</label>
					<label class="dinekit-booking__field">
						<span><?php esc_html_e( 'Phone', 'dinekit' ); ?></span>
						<input type="tel" name="phone" autocomplete="tel">
					</label>
				</div>
				<div class="dinekit-booking__hp" aria-hidden="true">
					<label><?php esc_html_e( 'Leave empty', 'dinekit' ); ?><input type="text" name="hp" tabindex="-1" autocomplete="off"></label>
				</div>
				<button type="submit" class="dinekit-booking__submit"><?php esc_html_e( 'Reserve my table', 'dinekit' ); ?></button>
				<p class="dinekit-booking__result" role="alert"></p>
			</form>
		<?php elseif ( $tables && 0 === $seats_left ) : ?>
			<p class="dinekit-booking__note" data-dk="event-all-chosen"><?php esc_html_e( 'Everyone at your table has chosen. See you there!', 'dinekit' ); ?></p>
		<?php else : ?>
			<?php if ( $tables ) : ?>
				<?php require_once DINEKIT_DIR . 'includes/hours.php'; ?>
				<p class="dinekit-booking__note" data-dk="event-table-note">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: party size, 2: time, 3: guests still to choose. */
							__( 'Your table for %1$d at %2$s is booked. Guests still to choose their food: %3$d. Each guest fills this in once. You can share this page’s address with your party.', 'dinekit' ),
							(int) get_post_meta( $booking, 'dinekit_party', true ),
							\DineKit\Hours\format_time( (string) get_post_meta( $booking, 'dinekit_time', true ) ),
							$seats_left
						)
					);
					?>
				</p>
			<?php endif; ?>
			<form class="dinekit-booking__form dinekit-event__form" novalidate>
				<div class="dinekit-booking__grid">
					<label class="dinekit-booking__field">
						<span><?php esc_html_e( 'Your name', 'dinekit' ); ?></span>
						<input type="text" name="name" autocomplete="name" required>
					</label>
					<label class="dinekit-booking__field">
						<span><?php esc_html_e( 'Email (optional)', 'dinekit' ); ?></span>
						<input type="email" name="email" autocomplete="email">
					</label>
				</div>

				<?php
				$optional = \DineKit\Events\optional_courses( $event->ID );
				foreach ( $courses as $course ) :
					$is_optional = in_array( (int) $course['id'], $optional, true );
					?>
					<fieldset class="dinekit-event__course" data-section="<?php echo esc_attr( (string) $course['id'] ); ?>"<?php echo $is_optional ? ' data-optional="1"' : ''; ?>>
						<legend>
							<?php
							echo esc_html( $course['name'] );
							if ( $is_optional ) {
								echo ' <span class="dinekit-event__optional">' . esc_html__( '(optional)', 'dinekit' ) . '</span>';
							}
							?>
						</legend>
						<?php foreach ( $course['items'] as $item ) : ?>
							<label class="dinekit-event__opt">
								<input type="radio" name="course_<?php echo esc_attr( (string) $course['id'] ); ?>" value="<?php echo esc_attr( (string) $item['id'] ); ?>"<?php echo $is_optional ? '' : ' required'; ?>>
								<span><?php echo esc_html( $item['title'] ); ?></span>
							</label>
						<?php endforeach; ?>
						<?php if ( $is_optional ) : ?>
							<label class="dinekit-event__opt">
								<input type="radio" name="course_<?php echo esc_attr( (string) $course['id'] ); ?>" value="0">
								<span><?php esc_html_e( 'No thanks', 'dinekit' ); ?></span>
							</label>
						<?php endif; ?>
					</fieldset>
				<?php endforeach; ?>

				<?php
				$allergens = get_terms(
					array(
						'taxonomy'   => 'dinekit_allergen',
						'hide_empty' => false,
					)
				);
				$dietary   = get_terms(
					array(
						'taxonomy'   => 'dinekit_dietary',
						'hide_empty' => false,
					)
				);
				?>
				<?php if ( is_array( $allergens ) && $allergens ) : ?>
					<div class="dinekit-event__group" role="group" aria-labelledby="dinekit-ev-allergens-lbl">
						<span class="dinekit-event__group-label" id="dinekit-ev-allergens-lbl"><?php esc_html_e( 'Any allergies? Tick what you must avoid:', 'dinekit' ); ?></span>
						<div class="dinekit-event__chips">
							<?php foreach ( $allergens as $term ) : ?>
								<label class="dinekit-event__chip">
									<input type="checkbox" name="allergens[]" value="<?php echo esc_attr( (string) $term->term_id ); ?>">
									<span><?php echo esc_html( \DineKit\PostTypes\term_label( $term ) ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>
				<?php if ( is_array( $dietary ) && $dietary ) : ?>
					<div class="dinekit-event__group" role="group" aria-labelledby="dinekit-ev-dietary-lbl">
						<span class="dinekit-event__group-label" id="dinekit-ev-dietary-lbl"><?php esc_html_e( 'Dietary preferences:', 'dinekit' ); ?></span>
						<div class="dinekit-event__chips">
							<?php foreach ( $dietary as $term ) : ?>
								<label class="dinekit-event__chip">
									<input type="checkbox" name="dietary[]" value="<?php echo esc_attr( (string) $term->term_id ); ?>">
									<span><?php echo esc_html( \DineKit\PostTypes\term_label( $term ) ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>
					</div>
				<?php endif; ?>

				<label class="dinekit-booking__field dinekit-booking__field--full">
					<span><?php esc_html_e( 'Anything else we should know?', 'dinekit' ); ?></span>
					<textarea name="notes" rows="2"></textarea>
				</label>

				<div class="dinekit-booking__hp" aria-hidden="true">
					<label><?php esc_html_e( 'Leave empty', 'dinekit' ); ?><input type="text" name="hp" tabindex="-1" autocomplete="off"></label>
				</div>

				<button type="submit" class="dinekit-booking__submit"><?php esc_html_e( 'Submit my choices', 'dinekit' ); ?></button>
				<p class="dinekit-booking__result" role="alert"></p>
			</form>
		<?php endif; ?>
	</div>
	<?php
	return trim( (string) ob_get_clean() );
}
