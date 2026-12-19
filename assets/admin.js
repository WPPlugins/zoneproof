/**
 * ZoneProof admin page: keeps the state list in step with the
 * selected country. Data comes from window.zoneproofData.
 *
 * @package ZoneProof
 */

( function () {
	'use strict';

	var data = window.zoneproofData;
	if ( ! data || ! data.states ) {
		return;
	}

	function init() {
		var country = document.getElementById( 'zoneproof-country' );
		var state   = document.getElementById( 'zoneproof-state' );
		if ( ! country || ! state ) {
			return;
		}

		function addOption( value, text, isSelected ) {
			var option         = document.createElement( 'option' );
			option.value       = value;
			option.textContent = text;
			option.selected    = isSelected;
			state.appendChild( option );
		}

		country.addEventListener( 'change', function () {
			var list = data.states[ country.value ];

			while ( state.firstChild ) {
				state.removeChild( state.firstChild );
			}

			if ( ! list ) {
				addOption( '', data.i18n.none, true );
				state.disabled = true;
				return;
			}

			state.disabled = false;
			addOption( '', data.i18n.any, true );
			Object.keys( list ).forEach( function ( code ) {
				addOption( code, list[ code ], false );
			} );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
