/* global revenue_legacy_v2 jQuery */
// the below line ignores revenue_legacy_v2 not camel case warning
/* eslint-disable camelcase */

( function ( $ ) {
	'use strict';

	$( function () {
		init();
	} );

	// ------------------
	// Functions
	// ------------------

	function init() {
		$( '.revenue-block-slot' ).each( function () {
			const $slot = $( this );
			const position = $slot.data( 'position' ); // e.g., revenue-before-cart

			if ( ! position ) {
				return true;
			}

			$.ajax( {
				url: revenue_legacy_v2.ajax, // from wp_localize_script
				method: 'GET',
				data: {
					action: 'revenue_get_campaign_html',
					position,
					security: revenue_legacy_v2.nonce,
				},
				success: ( response ) => {
					if ( response.success ) {
						$slot.html( response.data.innerHtml );
						$( document.body ).trigger( 'updated_checkout' );
					}
				},
			} );
		} );
	}

	// ------------------
	// Block Register Filters and Functions
	// ------------------

	const { registerCheckoutFilters } = window.wc.blocksCheckout;

	const getRevenueExtension = ( extensions ) =>
		extensions?.revenue_legacy_v2?.runtime === 'v2'
			? extensions.revenue_legacy_v2
			: extensions?.revenue;

	// Register filters for the bundle discount campaign
	// combinely handle the bundle discount on the block cart page and the checkout page
	registerCheckoutFilters( 'revenue-bundle-discount', {
		subtotalPriceFormat: ( value, extensions, args ) => {
			// Apply only to the Cart and checkout context
			// checkout = summary
			if ( ! [ 'cart', 'summary' ].includes( args?.context ) ) {
				return value;
			}
			if (
				! getRevenueExtension( extensions )?.is_bundle_parent ||
				! getRevenueExtension( extensions )?.line_subtotal_price
			) {
				return value;
			}
			const price = getRevenueExtension( extensions )?.line_subtotal_price;
			const formatedPrice = window.Revenue.formatPrice( price );
			// Return modified format; must include <price/> tag
			return `${ formatedPrice } <price/> `;
		},
		cartItemPrice: ( value, extensions, args ) => {
			// Apply only to the Cart and checkout context
			// checkout = summary
			if ( ! [ 'cart', 'summary' ].includes( args?.context ) ) {
				return value;
			}
			if (
				! getRevenueExtension( extensions )?.is_bundle_parent ||
				! getRevenueExtension( extensions )?.line_total_price
			) {
				return value;
			}
			const price = getRevenueExtension( extensions )?.line_total_price;

			const formatedPrice = window.Revenue.formatPrice( price );
			// Return modified format; must include <price/> tag
			return `${ formatedPrice } <price/> `;
		},
		cartItemClass: ( className, extensions, args ) => {
			// Apply only to the Cart and checkout context
			// checkout = summary
			if ( ! [ 'cart', 'summary' ].includes( args?.context ) ) {
				return className;
			}

			if ( getRevenueExtension( extensions )?.is_bundle_child ) {
				return className + ' is-bundle-child';
			}
			if ( getRevenueExtension( extensions )?.is_bundle_parent ) {
				return className + ' is-bundle-parent';
			}
			// Return modified format; must include <price/> tag
			return className;
		},
		showRemoveItemLink: ( showRemoveItemLink, extensions, args ) => {
			// Apply only to the Cart context
			if ( args?.context !== 'cart' ) {
				return showRemoveItemLink;
			}
			if ( getRevenueExtension( extensions )?.is_bundle_child ) {
				return false;
			}

			return showRemoveItemLink;
		},
	} );
} )( jQuery );
