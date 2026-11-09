/**
 * The "DineKit" module for the Divi 5 Visual Builder.
 *
 * Settings come from module.json (Divi draws the panel). The canvas preview is
 * the real server output, fetched from DineKit's builder-preview REST route,
 * so it always matches the live page. Plain ES5, no build step.
 */
( function () {
	'use strict';

	var vendor = window.vendor || {};
	var divi = window.divi || {};
	var React = vendor.React || window.React;
	var hooks = vendor.wp && vendor.wp.hooks;
	var library = divi.moduleLibrary;
	var moduleApi = divi.module;

	function findData() {
		if ( window.DinekitDivi5Data ) {
			return window.DinekitDivi5Data;
		}
		var keys = Object.keys( window );
		for ( var i = 0; i < keys.length; i++ ) {
			if ( /^dinekit[\W_]*divi5[\W_]*data$/i.test( keys[ i ] ) ) {
				return window[ keys[ i ] ];
			}
		}
		return null;
	}

	var data = findData();
	if ( ! React || ! hooks || ! library || ! library.registerModule || ! moduleApi || ! moduleApi.ModuleContainer || ! data || ! data.metadata ) {
		return;
	}

	var h = React.createElement;

	function value( attrs, key, fallback ) {
		var a = attrs && attrs[ key ];
		var v = a && a.innerContent && a.innerContent.desktop && a.innerContent.desktop.value;
		return ( v === undefined || v === null || v === '' ) ? fallback : String( v );
	}

	function Edit( props ) {
		var attrs = props.attrs || {};
		var surface = value( attrs, 'dinekitSurface', 'menu' );
		var menu = value( attrs, 'dinekitMenu', '0' );
		var heading = value( attrs, 'dinekitHeading', '' );
		var state = React.useState( '' );
		var html = state[ 0 ];
		var setHtml = state[ 1 ];

		React.useEffect( function () {
			var live = true;
			var url = data.previewUrl + ( data.previewUrl.indexOf( '?' ) === -1 ? '?' : '&' ) +
				'surface=' + encodeURIComponent( surface ) +
				'&menu=' + encodeURIComponent( menu ) +
				'&heading=' + encodeURIComponent( heading );
			setHtml( '' );
			window.fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': data.nonce } } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( body ) {
					if ( live ) {
						setHtml( ( body && body.html ) || '' );
					}
				} )
				.catch( function () {} );
			return function () {
				live = false;
			};
		}, [ surface, menu, heading ] );

		React.useEffect( function () {
			if ( html && window.DineKit && typeof window.DineKit.scan === 'function' ) {
				window.DineKit.scan();
			}
		}, [ html ] );

		var children = [];
		if ( props.elements && typeof props.elements.styleComponents === 'function' ) {
			children.push( props.elements.styleComponents( { attrName: 'module' } ) );
		}
		children.push(
			html
				? h( 'div', { key: 'dk', className: 'dinekit-builder-preview', dangerouslySetInnerHTML: { __html: html } } )
				: h( 'div', { key: 'dk', className: 'dinekit-builder-preview is-loading' }, data.loading || 'DineKit' )
		);

		return h(
			moduleApi.ModuleContainer,
			{
				attrs: attrs,
				elements: props.elements,
				id: props.id,
				name: props.name,
				isLooped: props.isLooped,
				loopIndex: props.loopIndex,
			},
			children
		);
	}

	hooks.addAction( 'divi.moduleLibrary.registerModuleLibraryStore.after', 'dinekit', function () {
		library.registerModule( data.metadata, {
			renderers: { edit: Edit },
			placeholderContent: {},
		} );
	} );
} )();
