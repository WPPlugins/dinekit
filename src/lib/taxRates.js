import { useEffect, useState } from 'react';
import { api } from '../api/client';

// The restaurant's tax rates ([{ id, name, rate }]), fetched once and shared by
// every editor that offers a "Tax" choice. Empty until rates are set up, so
// those choices simply don't appear for restaurants that don't use tax.
let cache = null;
let pending = null;
const listeners = new Set();

export function loadTaxRates( force = false ) {
	if ( cache && ! force ) {
		return Promise.resolve( cache );
	}
	if ( ! pending || force ) {
		pending = api
			.getTaxRates()
			.then( ( r ) => ( Array.isArray( r ) ? r : [] ) )
			.catch( () => [] )
			.then( ( r ) => {
				cache = r;
				pending = null;
				listeners.forEach( ( fn ) => fn( r ) );
				return r;
			} );
	}
	return pending;
}

// Tell every open editor the rates changed (after saving them in Settings).
export function setTaxRates( rates ) {
	cache = Array.isArray( rates ) ? rates : [];
	listeners.forEach( ( fn ) => fn( cache ) );
}

export function useTaxRates() {
	const [ rates, setRates ] = useState( cache || [] );
	useEffect( () => {
		listeners.add( setRates );
		loadTaxRates().then( setRates );
		return () => listeners.delete( setRates );
	}, [] );
	return rates;
}

export function rateLabel( r ) {
	return `${ r.name } (${ Number( r.rate ) }%)`;
}
