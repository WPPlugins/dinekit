// Region-aware address terminology for the admin UI. Mirrors the PHP in
// includes/localisation.php — the labels a country uses for its postal code and
// its sub-national region — so the Settings form reads naturally worldwide.

import { __ } from './i18n';

export const COUNTRIES = [
	[ 'GB', __( 'United Kingdom' ) ], [ 'US', __( 'United States' ) ], [ 'IE', __( 'Ireland' ) ],
	[ 'CA', __( 'Canada' ) ], [ 'AU', __( 'Australia' ) ], [ 'NZ', __( 'New Zealand' ) ],
	[ 'AT', __( 'Austria' ) ], [ 'BE', __( 'Belgium' ) ], [ 'BG', __( 'Bulgaria' ) ], [ 'HR', __( 'Croatia' ) ],
	[ 'CY', __( 'Cyprus' ) ], [ 'CZ', __( 'Czechia' ) ], [ 'DK', __( 'Denmark' ) ], [ 'EE', __( 'Estonia' ) ],
	[ 'FI', __( 'Finland' ) ], [ 'FR', __( 'France' ) ], [ 'DE', __( 'Germany' ) ], [ 'GR', __( 'Greece' ) ],
	[ 'HU', __( 'Hungary' ) ], [ 'IS', __( 'Iceland' ) ], [ 'IT', __( 'Italy' ) ], [ 'LV', __( 'Latvia' ) ],
	[ 'LT', __( 'Lithuania' ) ], [ 'LU', __( 'Luxembourg' ) ], [ 'MT', __( 'Malta' ) ], [ 'NL', __( 'Netherlands' ) ],
	[ 'NO', __( 'Norway' ) ], [ 'PL', __( 'Poland' ) ], [ 'PT', __( 'Portugal' ) ], [ 'RO', __( 'Romania' ) ],
	[ 'SK', __( 'Slovakia' ) ], [ 'SI', __( 'Slovenia' ) ], [ 'ES', __( 'Spain' ) ], [ 'SE', __( 'Sweden' ) ],
	[ 'CH', __( 'Switzerland' ) ], [ 'IN', __( 'India' ) ], [ 'SG', __( 'Singapore' ) ], [ 'AE', __( 'United Arab Emirates' ) ],
	[ 'ZA', __( 'South Africa' ) ], [ 'MX', __( 'Mexico' ) ], [ 'BR', __( 'Brazil' ) ], [ 'JP', __( 'Japan' ) ],
];

export function postcodeLabel( country ) {
	const c = String( country || '' ).toUpperCase();
	if ( c === 'US' ) {
		return __( 'ZIP code' );
	}
	if ( [ 'GB', 'IE', 'AU', 'NZ', 'IN', 'ZA', 'SG' ].includes( c ) ) {
		return __( 'Postcode' );
	}
	return __( 'Postal code' );
}

export function regionLabel( country ) {
	const c = String( country || '' ).toUpperCase();
	if ( [ 'US', 'AU', 'IN', 'MX', 'BR' ].includes( c ) ) {
		return __( 'State' );
	}
	if ( c === 'CA' ) {
		return __( 'Province' );
	}
	if ( [ 'GB', __( 'IE' ) ].includes( c ) ) {
		return __( 'County' );
	}
	return __( 'Region' );
}

// The venue's currency symbol + position, as PHP injected them (Settings →
// Currency). Staff screens must never hardcode '£': a rota in Prague or a
// deposit chip in Toronto lies otherwise. Falls back to '£' only when the
// config is missing entirely (a dev shell).
export function currencySymbol() {
	const cfg = window.DINEKIT || {};
	return cfg.currency ? String( cfg.currency ) : '£';
}

export function money( n ) {
	const cfg = window.DINEKIT || {};
	const v = Number( n || 0 ).toFixed( 2 );
	return cfg.currencyPosition === 'after' ? v + currencySymbol() : currencySymbol() + v;
}
