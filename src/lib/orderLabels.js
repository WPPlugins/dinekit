// Display labels for the raw keys orders carry (tender types, prep stations,
// order source, email-log types, card-reader status). DISPLAY ONLY — always
// compare, store and send the raw key; pass it through one of these just where
// a person reads it. Unknown keys fall back to the raw value.
//
// Keys come from the server: tenders (includes/ordering/rest.php tender /
// retype_tender), sources (dinekit_order_source), email types
// (includes/ordering/emails.php log_email), reader status (Stripe Terminal).

import { __ } from './i18n';

const pick = ( labels, key ) => ( Object.prototype.hasOwnProperty.call( labels, key ) ? labels[ key ] : key );

// Every tender type the server accepts, in the order the "Was actually…" chips show them.
export const TENDER_TYPES = [ 'cash', 'card', 'voucher', 'comp', 'account' ]; // wording-ignore

// Standalone label (payment rows, chips, receipt lines).
export const tenderLabel = ( type ) => pick( {
	cash: __( 'Cash' ),
	card: __( 'Card' ),
	voucher: __( 'Voucher' ),
	comp: __( 'Comp' ),
	account: __( 'Account' ),
}, type );

// The same word inside a sentence ("The cash payment of …", "paid by cash, card").
export const tenderWord = ( type ) => pick( {
	cash: __( 'cash' ),
	card: __( 'card' ),
	voucher: __( 'voucher' ),
	comp: __( 'comp' ),
	account: __( 'account' ),
}, type );

export const stationLabel = ( station ) => pick( {
	kitchen: __( 'Kitchen' ),
	bar: __( 'Bar' ),
}, station );

export const sourceLabel = ( source ) => pick( {
	online: __( 'Online' ),
	qr: __( 'QR table' ),
	staff: __( 'Staff' ),
}, source );

export const emailTypeLabel = ( type ) => pick( {
	received: __( 'Order received' ),
	confirmation: __( 'Confirmation' ),
	kitchen: __( 'Kitchen' ),
	accepted: __( 'Accepted' ),
	ready: __( 'Ready to collect' ),
	ready_time: __( 'New ready time' ),
	cancelled: __( 'Cancelled' ),
	receipt: __( 'Receipt' ),
	printer: __( 'Printer' ),
	resend: __( 'Resend' ),
}, type );

// Stripe Terminal reader status, shown after a "·" on the pairing button.
export const readerStatusLabel = ( status ) => pick( {
	online: __( 'online' ),
	offline: __( 'offline' ),
}, status );
