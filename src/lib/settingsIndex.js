import { __ } from './i18n';

// Every setting people have looked for, where it lives, and how to get there.
// `title` is the setting's own name on its screen (the same phrase, so it
// matches in every language); `words` are other words people use for it.
// `open` names the panel the screen opens for it (see useFindOpen).
export function settingsIndex() {
	const orders = __( 'Orders → Settings' );
	const bookings = __( 'Bookings → Booking settings' );
	const o = ( title, words, group, extra ) => ( { title, words, where: orders + ' → ' + group, view: 'orders', open: 'orders-settings', perm: 'settings', ...( extra || {} ) } );
	const b = ( title, words, group, extra ) => ( { title, words, where: bookings + ' → ' + group, view: 'bookings', open: 'booking-settings', perm: 'bookings', ...( extra || {} ) } );
	return [
		// Orders.
		o( __( 'Accept online orders' ), __( 'ordering on off online shop takeaway collection' ), __( 'Ordering' ) ),
		o( __( 'Accept table QR orders' ), __( 'qr table scan order at table' ), __( 'Ordering' ) ),
		o( __( 'Auto-accept orders' ), __( 'accept automatically hold confirm kitchen' ), __( 'Ordering' ) ),
		o( __( 'Order page layout' ), __( 'grid pictures photos list look' ), __( 'Ordering' ) ),
		o( __( 'Table QR: pay upfront' ), __( 'pay first card qr table' ), __( 'Ordering' ) ),
		o( __( 'Online ordering page' ), __( 'link share page address url' ), __( 'Ordering' ) ),
		o( __( 'Menu for Take Order' ), __( 'pos till menu staff' ), __( 'Ordering' ) ),
		o( __( 'Prep time (minutes)' ), __( 'ready time preparation kitchen' ), __( 'Times' ) ),
		o( __( 'Max orders per slot' ), __( 'capacity limit slot busy rush' ), __( 'Times' ) ),
		o( __( 'Pre-order days ahead' ), __( 'preorder future day schedule later' ), __( 'Times' ) ),
		o( __( 'Minimum order' ), __( 'minimum spend basket' ), __( 'Money' ) ),
		o( __( 'Let guests pay when they collect' ), __( 'cash on collection pay later' ), __( 'Money' ) ),
		o( __( 'Cancel unpaid card orders after' ), __( 'unpaid expire abandoned' ), __( 'Money' ) ),
		o( __( 'Ask for a tip when guests pay online' ), __( 'tips gratuity online qr' ), __( 'Money' ) ),
		o( __( 'Take vouchers at the till' ), __( 'voucher gift card' ), __( 'Money' ) ),
		o( __( 'Round cash payments' ), __( 'rounding coins cash' ), __( 'Money' ) ),
		o( __( 'Points for every 1 spent' ), __( 'loyalty earn rate points' ), __( 'Loyalty' ) ),
		o( __( 'Points worth 1 off' ), __( 'loyalty redeem value points' ), __( 'Loyalty' ) ),
		o( __( 'Points on online orders' ), __( 'loyalty online collect points' ), __( 'Loyalty' ) ),
		o( __( 'Spend points on online orders' ), __( 'loyalty redeem online use points' ), __( 'Loyalty' ) ),
		o( __( 'Email the guest when their order is ready' ), __( 'ready email collection' ), __( 'Emails' ) ),
		o( __( 'Kitchen email' ), __( 'printer alerts email kitchen' ), __( 'Emails' ) ),
		o( __( 'Offer delivery' ), __( 'delivery deliver collection' ), __( 'Delivery' ) ),
		o( __( 'Delivery fee' ), __( 'delivery charge cost' ), __( 'Delivery' ) ),
		o( __( 'Delivery minimum' ), __( 'delivery minimum spend' ), __( 'Delivery' ) ),
		o( __( 'Delivery zones by postcode' ), __( 'postcode area zones delivery' ), __( 'Delivery' ), { target: '[data-dk="delivery-zones"]' } ),
		// Bookings.
		b( __( 'Accept online bookings' ), __( 'reservations online booking form' ), __( 'Online bookings' ) ),
		b( __( 'Auto-confirm' ), __( 'confirm automatically requests reservations' ), __( 'Online bookings' ) ),
		b( __( 'Waitlist when full' ), __( 'waitlist penciled in full' ), __( 'Online bookings' ) ),
		b( __( 'When a table frees up' ), __( 'waitlist cancelled notify tell next guest' ), __( 'Online bookings' ), { target: '[data-dk="waitlist-auto"]' } ),
		b( __( 'Max party' ), __( 'party size guests largest group' ), __( 'Booking rules' ) ),
		b( __( 'Turn time (min)' ), __( 'table time sitting length how long' ), __( 'Booking rules' ) ),
		b( __( 'Covers / hour' ), __( 'capacity covers limit pacing' ), __( 'Capacity & deposits' ) ),
		b( __( 'Deposit / guest' ), __( 'deposit no-show payment' ), __( 'Capacity & deposits' ) ),
		// Elsewhere.
		{ title: __( 'Badge colours' ), words: __( 'badge label colour color tag new spicy chef' ), where: __( 'Design & Preview → Badges' ), view: 'design', open: 'design-badge', target: '[data-dk="badge-colours"]', perm: 'menu' },
		{ title: __( 'Opening Hours' ), words: __( 'open close times hours holiday closed' ), where: __( 'Opening Hours' ), view: 'hours', perm: 'menu' },
		{ title: __( 'Integrations' ), words: __( 'stripe card payments online twilio text sms webhooks card reader' ), where: __( 'Integrations' ), view: 'integrations', perm: 'settings' },
		{ title: __( 'Emails' ), words: __( 'email templates sender from address wording confirmation' ), where: __( 'Emails' ), view: 'emails', perm: 'settings' },
		{ title: __( 'Access Control' ), words: __( 'staff permissions roles login access manager' ), where: __( 'Access Control' ), view: 'access', perm: 'owner' },
		{ title: __( 'Languages' ), words: __( 'translate translation language german french menu' ), where: __( 'Languages' ), view: 'languages', perm: 'settings' },
		{ title: __( 'Wording' ), words: __( 'rename words text change labels' ), where: __( 'Wording' ), view: 'wording', perm: 'settings' },
		{ title: __( 'QR Code' ), words: __( 'qr poster table cards print' ), where: __( 'QR Code' ), view: 'qr', perm: 'menu' },
		{ title: __( 'Settings' ), words: __( 'currency symbol money tax vat receipt address country business' ), where: __( 'Settings' ), view: 'settings', perm: 'settings' },
	];
}
