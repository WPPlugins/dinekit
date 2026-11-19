<?php
/**
 * What's new: the changes since a person last opened DineKit.
 *
 * After an update, the Home screen shows each person (once, on their own
 * login) what changed in every version since the one they last saw, newest
 * first, with a button to the right screen. Items that need doing ("12
 * phrases now show in English") are shown first, and only to restaurants that
 * use that feature. A fresh install shows nothing: the getting-started guide
 * covers that. Only inside DineKit's own screens, never a redirect or a
 * notice elsewhere in wp-admin.
 *
 * The notes ship inside the plugin (entries() below); add one per release.
 *
 * @package DineKit
 */

namespace DineKit\WhatsNew;

defined( 'ABSPATH' ) || exit;

const SEEN_META    = 'dinekit_seen_version';
const UPDATED_FROM = 'dinekit_updated_from';
const MAX_VERSIONS = 6;

/**
 * Hook in.
 *
 * @return void
 */
function init() {
	add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );
}

/**
 * Remember the version a site updated from, so people who have not opened
 * DineKit since see everything after it. Keeps the oldest one.
 *
 * @param string $from Version stored before this update ('' on a fresh install).
 * @return void
 */
function note_update( $from ) {
	$from = (string) $from;
	if ( '' === $from || version_compare( $from, DINEKIT_VERSION, '>=' ) ) {
		return;
	}
	$had = (string) get_option( UPDATED_FROM, '' );
	if ( '' === $had || version_compare( $from, $had, '<' ) ) {
		update_option( UPDATED_FROM, $from, false );
	}
}

/**
 * The version this person last saw the notes for. Someone who has never
 * dismissed them starts from the version the site updated from, or (fresh
 * install) from the current version, so they see nothing.
 *
 * @param int $user_id User id.
 * @return string
 */
function seen_version( $user_id ) {
	$seen = (string) get_user_meta( (int) $user_id, SEEN_META, true );
	if ( '' !== $seen ) {
		return $seen;
	}
	$from = (string) get_option( UPDATED_FROM, '' );
	return '' !== $from ? $from : DINEKIT_VERSION;
}

/**
 * Release notes, newest first. Each item: kind (new | fix | important),
 * title, text, and optionally view (the screen its button opens) and when
 * (a feature the restaurant must be using for the item to show).
 *
 * @return array<string,array<int,array<string,string>>>
 */
function entries() {
	return array(
		'1.2.37' => array(
			array(
				'kind'  => 'new',
				'title' => __( 'Let guests pay when they collect', 'dinekit' ),
				'text'  => __( 'If you take card payments online, you can now let guests ordering for collection choose between paying by card and paying when they collect. It is under Orders, Settings, Money, and is off until you switch it on.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Loyalty: your own rates, and points on online orders', 'dinekit' ),
				'text'  => __( 'Choose how many points a guest earns for what they spend and how many points take money off a bill. You can also add a tick-box to your online checkout so guests collect points there too. It is under Orders, Settings, Loyalty points. Your rates stay as they were until you change them.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'See who is signed in, and sign out', 'dinekit' ),
				'text'  => __( 'The DineKit app now shows the name of the person signed in at the top right of every screen. Tap it to sign out, so the next person on a shared tablet signs in as themselves.', 'dinekit' ),
			),
			array(
				'kind'  => 'improved',
				'title' => __( 'Prices are read the same way everywhere', 'dinekit' ),
				'text'  => __( 'A price typed with a comma, such as 12,50, or with its currency symbol is now charged and shown as the same amount on your menu, your order page and the till. A price with more than two decimal places is rounded to two the next time you save the dish.', 'dinekit' ),
				'view'  => 'builder',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Tell your own system about bookings and orders', 'dinekit' ),
				'text'  => __( 'For your developer: the web address that already hears about payments can now hear about new bookings and orders and their status changes too. Tick them under Integrations, Webhooks. Nothing extra is sent until you do.', 'dinekit' ),
				'view'  => 'integrations',
				'when'  => 'webhooks',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Languages: the app follows your screen language', 'dinekit' ),
				'text'  => __( 'The installed DineKit app now shows the language each person chose for their own screens, and your own wording. On the order page, the heading now switches back with the rest of the page, and the language picker no longer keeps a dark ring after a choice.', 'dinekit' ),
				'when'  => 'languages',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Translations: imports tell the truth, and the menu follows your language', 'dinekit' ),
				'text'  => __( 'Importing a translations spreadsheet now says so plainly if your website could not save it, instead of reporting success. Phrases with emoji can be saved on older databases, and the phrase 86 is no longer lost. The DineKit menu in WordPress now follows the language you chose for your screens.', 'dinekit' ),
				'when'  => 'languages',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Phones: the menu no longer scrolls sideways', 'dinekit' ),
				'text'  => __( 'A dish with several prices no longer pushes your menu page wider than a phone screen. In the DineKit app, the side menu now starts as a narrow icon bar on a phone.', 'dinekit' ),
			),
		),
		'1.2.36' => array(
			array(
				'kind'  => 'new',
				'title' => __( 'Round cash payments', 'dinekit' ),
				'text'  => __( 'For countries where small coins are not used: each cash payment at the till can be rounded to the nearest step you choose, for example 99.70 becomes 100.00. Card payments stay exact. It is under Orders, Settings, Money, and is off until you choose a step.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Stop online bookings for today at a set time', 'dinekit' ),
				'text'  => __( 'Choose a time after which guests can no longer book online for the same day. Other days stay open and you can still add bookings yourself. It is in the booking settings and is empty until you set it.', 'dinekit' ),
				'view'  => 'bookings',
			),
			array(
				'kind'  => 'improved',
				'title' => __( 'Menu spreadsheets: one menu at a time, with a preview', 'dinekit' ),
				'text'  => __( 'Export CSV now covers the menu you are looking at and opens correctly in Excel. Import CSV first shows how many dishes will be added, updated or left as they are, and nothing is saved until you press Import. The file also carries each dish’s tax rate, shared option groups and kitchen or bar station.', 'dinekit' ),
				'view'  => 'builder',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Choose the address your emails come from, and send yourself a test', 'dinekit' ),
				'text'  => __( 'On the Emails screen you can now set the address guests see your emails come from, and send any email to yourself to check that it arrives and how it looks.', 'dinekit' ),
				'view'  => 'emails',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Fixed sitting times', 'dinekit' ),
				'text'  => __( 'Run set sittings, such as 18:00 and 20:00 for dinner, while lunch keeps a time every half hour. You will find it in the booking settings. Nothing changes until you type your times.', 'dinekit' ),
				'view'  => 'bookings',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'A longer table time for large parties', 'dinekit' ),
				'text'  => __( 'Give parties of a size you choose a longer turn time, so a table of eight is not offered again too soon. It is in the booking settings and is switched off until you set a party size.', 'dinekit' ),
				'view'  => 'bookings',
			),
		),
		'1.2.34' => array(
			array(
				'kind'  => 'new',
				'title' => __( 'Your menu in more than one language', 'dinekit' ),
				'text'  => __( 'Add the languages your guests read and translate your dishes, sizes and options by hand, in a spreadsheet, or with AI using your own key. Guests then choose their language on your menu, Order Online and Table QR pages. Your own menu, prices, orders and kitchen tickets stay exactly as they are. Nothing changes until you add a language.', 'dinekit' ),
				'view'  => 'languages',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Each person can pick the language of their own screens', 'dinekit' ),
				'text'  => __( 'Once a language is added, everyone on your team can choose it for their own DineKit screens from the globe in the top bar.', 'dinekit' ),
				'view'  => 'languages',
			),
		),
		'1.2.33' => array(
			array(
				'kind'  => 'new',
				'title' => __( 'Cancelled dishes stay on the tab', 'dinekit' ),
				'text'  => __( 'When a dish that was already sent to the kitchen is cancelled in Take Order, it stays on the tab greyed out and marked Cancelled, so everyone can see what was ordered. It is not part of the total.', 'dinekit' ),
				'view'  => 'pos',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Pop-up windows match the rest of the app', 'dinekit' ),
				'text'  => __( 'In the DineKit app on a desktop computer, windows such as Bill & pay and the order details showed a different font. They now look the same everywhere.', 'dinekit' ),
			),
		),
		'1.2.32' => array(
			array(
				'kind'  => 'important',
				'title' => __( 'Once a bill has a payment, only a manager can take things off it', 'dinekit' ),
				'text'  => __( 'Removing items, lowering the service charge or giving a discount on a part-paid bill now needs the “Refunds, voids, discounts and comps” permission, and can never bring the bill below what was already paid. A bill paid in full changes only through Refund. Every item taken off is recorded with who did it.', 'dinekit' ),
				'view'  => 'access',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Discounts and complimentary items in Bill & pay', 'dinekit' ),
				'text'  => __( 'Give a discount as an amount or a percentage, or make one dish complimentary, with an optional reason. The original prices stay on the bill, receipt and order, and Reports shows discounts and complimentary items separately.', 'dinekit' ),
				'view'  => 'pos',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'The kitchen sees cancelled dishes', 'dinekit' ),
				'text'  => __( 'A dish removed after it was sent stays on its Kitchen Display ticket as “Cancelled — do not make” until the kitchen taps Got it.', 'dinekit' ),
				'view'  => 'kds',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Reports: your own dates, totals and an accounting summary', 'dinekit' ),
				'text'  => __( 'Choose any From and To dates, see totals across every tax rate, and print a one-page summary for your accountant. Reports now always count every order and payment in the dates, however many you have.', 'dinekit' ),
				'view'  => 'reports',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'A reason for each refund', 'dinekit' ),
				'text'  => __( 'Pick an optional reason and add a note when you refund. It is saved with the refund’s payment record and shown in the order history.', 'dinekit' ),
				'view'  => 'orders',
			),
		),
		'1.2.31' => array(
			array(
				'kind'  => 'important',
				'title' => __( 'The till won’t close a table with dishes not sent to the kitchen', 'dinekit' ),
				'text'  => __( 'If a dine-in bill still has dishes nobody sent, Bill & pay now asks you to send them (or remove them) before the final payment. Part payments work as before.', 'dinekit' ),
				'view'  => 'pos',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'A refund Stripe refuses no longer changes the order', 'dinekit' ),
				'text'  => __( 'The dishes stay refundable and the totals and tax stay as they were, so you can simply try again.', 'dinekit' ),
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Reports: money taken, and clearer names', 'dinekit' ),
				'text'  => __( 'A new Money taken panel shows payments, refunds and what is left, on the day the money moved. “Revenue” is now called Food & drink sales, and tax shows sales, refunds and the result separately.', 'dinekit' ),
				'view'  => 'reports',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Tax history kept for every sale and refund', 'dinekit' ),
				'text'  => __( 'Each paid order keeps a permanent copy of its original tax by rate, and every refund records the tax it took back, for your accountant or accounting software.', 'dinekit' ),
				'when'  => 'tax',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Payment webhooks: nothing gets lost', 'dinekit' ),
				'text'  => __( 'Every delivery is saved before it is sent, and anything that failed every retry can now be sent again from Integrations.', 'dinekit' ),
				'view'  => 'integrations',
				'when'  => 'webhooks',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Receipt numbers are even safer', 'dinekit' ),
				'text'  => __( 'If the database is busy when a bill is paid, the number is issued a minute later instead of risking a duplicate.', 'dinekit' ),
				'when'  => 'receipts',
			),
		),
		'1.2.30' => array(
			array(
				'kind'  => 'new',
				'title' => __( 'Prices before tax', 'dinekit' ),
				'text'  => __( 'Menu prices can now be before tax, with tax added at checkout (the US and Canada way).', 'dinekit' ),
				'view'  => 'settings',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Numbered receipts', 'dinekit' ),
				'text'  => __( 'Switch on receipt numbers in Settings → Tax and receipts. Reprints say COPY.', 'dinekit' ),
				'view'  => 'settings',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Payment webhooks', 'dinekit' ),
				'text'  => __( 'Send every payment to your own system or your accountant’s, signed with your own secret.', 'dinekit' ),
				'view'  => 'integrations',
			),
		),
		'1.2.29' => array(
			array(
				'kind'  => 'new',
				'title' => __( 'Tax on orders and receipts', 'dinekit' ),
				'text'  => __( 'Add your own tax rates and your business details; receipts show a tax table and Reports show tax by rate.', 'dinekit' ),
				'view'  => 'settings',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'A permanent payment record', 'dinekit' ),
				'text'  => __( 'Every payment, refund and correction is kept for good, so the books always tally.', 'dinekit' ),
			),
		),
		'1.2.28' => array(
			array(
				'kind'  => 'new',
				'title' => __( 'Phone orders take dish options', 'dinekit' ),
				'text'  => __( 'New order opens the same options sheet as the till, and Bill & pay lists everything being charged.', 'dinekit' ),
				'view'  => 'orders',
			),
		),
		'1.2.27' => array(
			array(
				'kind'  => 'new',
				'title' => __( 'DineKit in Elementor and Divi 5', 'dinekit' ),
				'text'  => __( 'Drag a DineKit element onto any page and choose the menu, order page or booking form.', 'dinekit' ),
			),
		),
		'1.2.26' => array(
			array(
				'kind'  => 'new',
				'title' => __( 'Your own words, in any language', 'dinekit' ),
				'text'  => __( 'Setup → Wording lets you change or translate every phrase DineKit shows.', 'dinekit' ),
				'view'  => 'wording',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Allergens on the order page', 'dinekit' ),
				'text'  => __( 'Every dish on the online order page shows what it contains and any “may contain” traces.', 'dinekit' ),
			),
		),
	);
}

/**
 * Is the restaurant using a feature? (For items that only matter then.)
 *
 * @param string $feature tax | receipts | webhooks | wording.
 * @return bool
 */
function uses( $feature ) {
	switch ( $feature ) {
		case 'tax':
			require_once DINEKIT_DIR . 'includes/tax.php';
			return \DineKit\Tax\active();
		case 'receipts':
			require_once DINEKIT_DIR . 'includes/tax.php';
			return ! empty( \DineKit\Tax\settings()['receipt_numbers'] );
		case 'webhooks':
			$w = get_option( 'dinekit_webhooks' );
			return is_array( $w ) && ! empty( $w['url'] );
		case 'wording':
			$map = get_option( 'dinekit_wording' );
			return is_array( $map ) && ! empty( $map );
		case 'languages':
			// Extra languages, or the restaurant's own wording.
			$langs = get_option( 'dinekit_languages' );
			$map   = get_option( 'dinekit_wording' );
			return ( is_array( $langs ) && ! empty( $langs['languages'] ) ) || ( is_array( $map ) && ! empty( $map ) );
	}
	return true;
}

/**
 * Things to do now, worked out from this site (not from the notes): today,
 * phrases a translated site still shows in English after an update.
 *
 * @return array<int,array<string,string>>
 */
function actions() {
	$out = array();
	$map = get_option( 'dinekit_wording' );
	$ai  = get_option( 'dinekit_wording_ai' );
	if ( is_array( $map ) && ! empty( $map ) && is_array( $ai ) && ! empty( $ai['language'] ) ) {
		require_once DINEKIT_DIR . 'includes/wording.php';
		$missing = 0;
		foreach ( \DineKit\Wording\catalog() as $row ) {
			if ( ! isset( $map[ $row['text'] ] ) ) {
				++$missing;
			}
		}
		if ( $missing > 0 ) {
			$out[] = array(
				'kind'  => 'action',
				'title' => sprintf(
					/* translators: %d: number of phrases. */
					_n( '%d phrase still shows in English', '%d phrases still show in English', $missing, 'dinekit' ),
					$missing
				),
				'text'  => __( 'New versions add new phrases. Open Wording and press “Translate new text”: only the missing phrases are sent, and your existing translations stay as they are.', 'dinekit' ),
				'view'  => 'wording',
			);
		}
	}
	return $out;
}

/**
 * The notes for one person: versions after $since (newest first, at most
 * MAX_VERSIONS), with items for unused features left out, and the to-dos.
 *
 * @param string $since Version last seen ('' = every version we have notes for).
 * @return array<string,mixed>
 */
function for_since( $since ) {
	$versions = array();
	foreach ( entries() as $version => $items ) {
		if ( '' !== $since && version_compare( $version, $since, '<=' ) ) {
			continue;
		}
		if ( version_compare( $version, DINEKIT_VERSION, '>' ) ) {
			continue;
		}
		$keep = array();
		foreach ( $items as $item ) {
			if ( empty( $item['when'] ) || uses( $item['when'] ) ) {
				$keep[] = $item;
			}
		}
		if ( $keep ) {
			$versions[] = array(
				'version' => (string) $version,
				'items'   => $keep,
			);
		}
	}
	usort(
		$versions,
		static function ( $a, $b ) {
			return version_compare( $b['version'], $a['version'] );
		}
	);
	return array(
		'since'    => $since,
		'current'  => DINEKIT_VERSION,
		'versions' => array_slice( $versions, 0, MAX_VERSIONS ),
		'actions'  => $versions ? actions() : array(),
	);
}

/**
 * Register routes.
 *
 * @return void
 */
function register_routes() {
	$can = static function () {
		require_once DINEKIT_DIR . 'includes/access.php';
		return \DineKit\Access\can_access();
	};
	register_rest_route(
		'dinekit/v1',
		'/whats-new',
		array(
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => __NAMESPACE__ . '\\rest_get',
				'permission_callback' => $can,
			),
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => __NAMESPACE__ . '\\rest_seen',
				'permission_callback' => $can,
			),
		)
	);
}

/**
 * GET /whats-new — what this person has not seen yet (all=1: recent notes).
 *
 * @param \WP_REST_Request $request Request.
 * @return \WP_REST_Response
 */
function rest_get( $request ) {
	// Staff who only use the standalone app never load wp-admin, where the
	// upgrade routine runs; note the update here too.
	$stored = (string) get_option( 'dinekit_version', '' );
	if ( '' !== $stored && DINEKIT_VERSION !== $stored ) {
		note_update( $stored );
	}
	$since = $request->get_param( 'all' ) ? '' : seen_version( get_current_user_id() );
	return rest_ensure_response( for_since( $since ) );
}

/**
 * POST /whats-new — this person has read the notes up to this version.
 *
 * @return \WP_REST_Response
 */
function rest_seen() {
	update_user_meta( get_current_user_id(), SEEN_META, DINEKIT_VERSION );
	return rest_ensure_response( for_since( DINEKIT_VERSION ) );
}
