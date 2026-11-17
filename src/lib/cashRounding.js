// Cash rounding at the till. The venue picks a step (Orders → Settings →
// Money); each cash payment is then rounded to it. The server does the real
// rounding when it records the payment (see round_cash() in ordering.php);
// this mirrors it so the till can show the cash to take and work offline.
//
// The step is remembered on the device so a tablet that starts offline still
// rounds the way the venue asked.

const KEY = 'dinekit_cash_rounding';
let step = null;

const read = () => {
	try {
		return Number( window.localStorage.getItem( KEY ) ) || 0;
	} catch ( e ) {
		return 0;
	}
};

export function cashStep() {
	if ( null === step ) {
		step = read();
	}
	return step > 0 ? step : 0;
}

export function setCashStep( value ) {
	step = Number( value ) > 0 ? Number( value ) : 0;
	try {
		window.localStorage.setItem( KEY, String( step ) );
	} catch ( e ) {
		// Storage unavailable: the step still applies for this visit.
	}
}

// Round an amount to the step (halves round up). Whole cents, like the server.
export function roundCash( amount, s = cashStep() ) {
	const cents = Math.round( ( Number( amount ) || 0 ) * 100 );
	if ( ! ( s > 0 ) ) {
		return cents / 100;
	}
	const unit = Math.max( 1, Math.round( s * 100 ) );
	return ( Math.floor( ( cents + unit / 2 ) / unit ) * unit ) / 100;
}
