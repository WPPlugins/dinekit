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
		'1.2.41' => array(
			array(
				'kind'  => 'new',
				'title' => __( 'Find a setting', 'dinekit' ),
				'text'  => __( 'Use the magnifying glass at the top of any screen and type what you are looking for, such as delivery, tips or badge colour. DineKit opens the right screen and points at the setting.', 'dinekit' ),
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Tips on online orders and Pay by QR', 'dinekit' ),
				'text'  => __( 'Guests paying by card at the online checkout, or on the Pay by QR page, can add a tip of 5%, 10% or 12.5%, or their own amount. Off until you switch it on in Orders, Settings, Money. Tips show in Reports with the tips from the till.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Members can spend points online', 'dinekit' ),
				'text'  => __( 'Switch on "Spend points on online orders" in Orders, Settings, Loyalty. A guest asks for a code, which is emailed to the address on their membership, and uses their points at the checkout. Points are given back if the order is cancelled.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'A colour for each badge', 'dinekit' ),
				'text'  => __( 'In Design & Preview, click a badge on the preview and pick a colour for each one, such as red for Spicy and green for New. The colour is used on every menu and on the order page.', 'dinekit' ),
				'view'  => 'design',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'The waitlist moves on its own', 'dinekit' ),
				'text'  => __( 'In Booking settings, choose what happens when a table frees up: tell the next guest on the waitlist, or confirm their booking and tell them. Off until you choose.', 'dinekit' ),
				'view'  => 'bookings',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'DineKit on your WordPress Dashboard', 'dinekit' ),
				'text'  => __( 'The WordPress Dashboard now shows today at a glance (bookings, orders waiting, open tabs and takings), this week’s takings, who is on shift, and anything that needs a look. Each box only shows to staff allowed to see it, and can be hidden from Screen Options.', 'dinekit' ),
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Staff screens follow your time format', 'dinekit' ),
				'text'  => __( 'On a site set to 12-hour time, the booking diary, the service timeline, the floor plan, Take Order and the rota now show times such as 7:30 PM.', 'dinekit' ),
				'view'  => 'bookings',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Translations save reliably', 'dinekit' ),
				'text'  => __( 'Your own wording and translations are now stored in a safer way, so a phrase that is only a number, or one with an emoji, can no longer stop the others from saving. Nothing to do: your words are moved over on update.', 'dinekit' ),
			),
		),
		'1.2.40' => array(
			array(
				'kind'  => 'important',
				'title' => __( 'Unpaid card orders wait off your screens', 'dinekit' ),
				'text'  => __( 'An online order waiting for its card payment no longer shows on Orders or the Kitchen Display, and sends no emails or alerts, until it is paid. If a card is declined, a collection guest can choose to pay when they collect instead, and a guest who refreshes the page goes back to the payment. Orders nobody pays for are cancelled after the time you choose in Orders, Settings.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Guests paying separately at a table', 'dinekit' ),
				'text'  => __( 'In Bill & pay, dishes paid By item stay marked as paid. Each guest’s tip goes on their own payment, worked out from their share or their dishes, including on the card reader. A guest who wants their own bill: select their dishes and choose Move to a new bill.', 'dinekit' ),
				'view'  => 'pos',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Vouchers can be switched off', 'dinekit' ),
				'text'  => __( 'If you do not take vouchers, switch them off in Orders, Settings, Money, and the Voucher button goes away. When vouchers are on, staff confirm the amount before it is recorded. Pay by QR is greyed out until card payments are set up.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Pay online link for pay on collection', 'dinekit' ),
				'text'  => __( 'A guest who chose to pay on collection gets a Pay online link in their email, in case they would rather pay before they come. It stops working once the order is paid, cancelled or completed.', 'dinekit' ),
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Reports follow a payment method change', 'dinekit' ),
				'text'  => __( 'When a payment’s method is changed, for example from Cash to Card, Money taken now counts it under the new method, so the split matches your drawer and card terminal. Reports also say how many payments were changed. You can add a reason when you change one.', 'dinekit' ),
				'view'  => 'reports',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Fully comped counter orders reach the kitchen', 'dinekit' ),
				'text'  => __( 'A quick takeaway order made fully complimentary, such as a staff meal, is now sent to the kitchen like a paid one.', 'dinekit' ),
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Prices in Menu Builder show your currency', 'dinekit' ),
				'text'  => __( 'Every dish in Menu Builder now shows its price with your currency, as on the menu.', 'dinekit' ),
				'view'  => 'builder',
			),
		),
		'1.2.39' => array(
			array(
				'kind'  => 'important',
				'title' => __( 'Table QR orders have their own switch', 'dinekit' ),
				'text'  => __( 'Orders, Settings now has “Accept table QR orders” next to “Accept online orders”, so you can take table orders with collection closed, or the other way round. If you chose a separate page for table QR codes, that page now only takes table orders: opened without scanning a table code, it asks the guest to scan one. Each order page also only accepts dishes from its own menu, so dine-in and online prices stay apart.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Close for several weeks in one go', 'dinekit' ),
				'text'  => __( 'A holiday override in Opening Hours can now have a first and a last day. Every day in between is closed for bookings and online orders. A single day added inside the range wins, so you can open on one day in the middle.', 'dinekit' ),
				'view'  => 'hours',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Choose the language of printed receipts', 'dinekit' ),
				'text'  => __( 'Receipts no longer follow the language of the person at the till. On the Languages screen, choose your own language, the language the guest ordered in, or one fixed language.', 'dinekit' ),
				'view'  => 'languages',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Typing in number boxes', 'dinekit' ),
				'text'  => __( 'Number boxes no longer change the number while you type. Select it, clear it and type a new value as usual.', 'dinekit' ),
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Printing tells you when it did not work', 'dinekit' ),
				'text'  => __( 'If a ticket or receipt could not be printed, you now see a message, and it is not marked as printed. Table QR cards printed from Take Order come out right again.', 'dinekit' ),
			),
		),
		'1.2.38' => array(
			array(
				'kind'  => 'important',
				'title' => __( 'Reports and takings are now for managers', 'dinekit' ),
				'text'  => __( 'Access Control has a new permission, Reports and takings. By default only managers have it, so other staff no longer see the Reports screen or the revenue figures on the dashboard. Changing the booking and ordering settings now needs the Settings permission; staff can still pause online orders. Tick the boxes on Access Control to change who sees what.', 'dinekit' ),
				'view'  => 'access',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Link a team member to a login they already have', 'dinekit' ),
				'text'  => __( 'If a team member’s email already has a login on your website, Give login access now offers to link it, and they sign in with their usual password.', 'dinekit' ),
				'view'  => 'staff',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'The app has its own sign-in screen', 'dinekit' ),
				'text'  => __( 'When your team opens the DineKit app signed out, they now see a sign-in screen with your restaurant’s name instead of the WordPress one. It is the same secure sign-in underneath.', 'dinekit' ),
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Events: guests reserve a table, then choose their food', 'dinekit' ),
				'text'  => __( 'For a bottomless brunch or a tasting night, switch on “Guests reserve a table for this event”. The event page then asks for a sitting and how many are coming, books a real table in your diary, and lets each guest at that table choose their food. The event’s capacity counts seats booked.', 'dinekit' ),
				'view'  => 'events',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Delivery zones by postcode', 'dinekit' ),
				'text'  => __( 'Charge a different delivery fee and minimum for nearer and further postcodes. The checkout asks for the postcode, shows the right fee, and tells anyone outside your zones that you do not deliver there. It is under Orders, Settings, Delivery.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Ask your own questions on the booking form', 'dinekit' ),
				'text'  => __( 'Add up to eight questions of your own, such as a highchair, an occasion or how many children, and choose which must be answered. The answers show on the booking and in your emails. You will find it in the booking settings.', 'dinekit' ),
				'view'  => 'bookings',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Areas: let guests choose, and block a room or a time', 'dinekit' ),
				'text'  => __( 'Guests can now ask for an area from your floor plan when they book. You can also block an area, or the whole restaurant, for online bookings on a date and time, for a private party. You can still add bookings there yourself.', 'dinekit' ),
				'view'  => 'bookings',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Reminders, and guests can change or cancel', 'dinekit' ),
				'text'  => __( 'Send a reminder email before each booking. Let guests cancel or pick a new time from a link in their emails, up to the number of hours you choose, and you are emailed when they do. Confirmations also get an Add to your calendar link. All of it is in the booking settings and is off until you switch it on.', 'dinekit' ),
				'view'  => 'bookings',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Ask large parties to pre-order', 'dinekit' ),
				'text'  => __( 'Choose a party size and write a note, with a link if you like. Parties of that size or more see it when they book and in their emails, and the booking is marked Pre-order asked.', 'dinekit' ),
				'view'  => 'bookings',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'A language for your kitchen', 'dinekit' ),
				'text'  => __( 'If your kitchen team reads another language than your menu, choose a Kitchen language on the Languages screen. Dish names, sizes and options on the Kitchen Display and on kitchen tickets are then shown in it, using your menu translations. Receipts, reports and what guests see stay as they are.', 'dinekit' ),
				'view'  => 'languages',
				'when'  => 'languages',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Guest emails and messages in the guest’s language', 'dinekit' ),
				'text'  => __( 'A guest who orders or books in one of your languages now gets their emails in that language, with the dishes named as they read them. Messages at the checkout and on the booking form follow it too. Wording you typed yourself on the Emails screen is sent as you typed it.', 'dinekit' ),
				'view'  => 'languages',
				'when'  => 'languages',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Language links on your booking, event and feedback pages', 'dinekit' ),
				'text'  => __( 'Guests can now switch language on the booking form, the event pre-order page and the feedback page, the same way as on your menu.', 'dinekit' ),
				'when'  => 'languages',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Tell guests when their order will be ready', 'dinekit' ),
				'text'  => __( 'When you accept an online order you can now choose how long it will take, for example Ready in 30 min. The guest is told the time by email. Running late? Press +10 min on the order and the guest is told the new time.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Guests can follow their order', 'dinekit' ),
				'text'  => __( 'Every online order now has its own page showing where it has got to: received, being prepared, ready, collected. The link is on the order-placed screen and in the guest’s emails, and the page updates by itself. You can also email guests when their order is ready: Orders, Settings, Notifications.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Pause online ordering when the kitchen is swamped', 'dinekit' ),
				'text'  => __( 'A new Pause ordering button on the Orders screen stops new online orders for 15, 30 or 60 minutes, or until you switch it back on. Guests still see your menu and are asked to try again later. The till and table orders carry on.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'A sound for new online orders', 'dinekit' ),
				'text'  => __( 'Press the speaker button on the Orders screen and this device plays a sound whenever a new online order arrives. It is chosen per device, so the tablet by the pass can ring while the office laptop stays quiet.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Order page: a picture grid, and your badges', 'dinekit' ),
				'text'  => __( 'Your order page can now show dishes as a picture grid with large photos side by side. Choose it under Orders, Settings, Order page layout. Dish badges such as New or Chef’s pick now show on the order page too, in the same colours as on your menu.', 'dinekit' ),
				'view'  => 'orders',
			),
			array(
				'kind'  => 'improved',
				'title' => __( 'Order page: section headings stand out', 'dinekit' ),
				'text'  => __( 'Section headings on the order page are now larger than the dish names under them, with a line in your colour, so guests can find their way around a long menu.', 'dinekit' ),
			),
			array(
				'kind'  => 'new',
				'title' => __( 'Give a menu section its own colour, and a caption for its photo', 'dinekit' ),
				'text'  => __( 'In the Menu Builder, the photo button on a section now also lets you pick a colour for that section’s heading, on your menu and your order page, and show the photo’s description under it as a caption.', 'dinekit' ),
				'view'  => 'builder',
			),
			array(
				'kind'  => 'fix',
				'title' => __( 'Opening hours box keeps its width when centred', 'dinekit' ),
				'text'  => __( 'The opening hours box no longer shrinks when your page centres it. You can also set it yourself: [dinekit_hours align="center" width="600"].', 'dinekit' ),
			),
		),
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
	require_once DINEKIT_DIR . 'includes/wording.php';
	$map = \DineKit\Wording\read_map( 'dinekit_wording' );
	$ai  = get_option( 'dinekit_wording_ai' );
	if ( ! empty( $map ) && is_array( $ai ) && ! empty( $ai['language'] ) ) {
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
