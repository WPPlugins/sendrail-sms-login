/* "Test connection" button on the settings page. */
( function () {
	'use strict';

	var config = window.sendrailLoginSettings;
	var button = document.getElementById( 'sendrail-login-test' );
	var result = document.getElementById( 'sendrail-login-test-result' );
	var details = document.getElementById( 'sendrail-login-test-details' );
	if ( ! config || ! button || ! result || ! details ) {
		return;
	}

	// The technical text of a connection error, folded away under the plain-words message.
	function showDetail( text ) {
		details.textContent = '';
		if ( ! text ) {
			return;
		}
		var box = document.createElement( 'details' );
		var summary = document.createElement( 'summary' );
		var code = document.createElement( 'code' );
		summary.textContent = config.details;
		code.textContent = text;
		box.appendChild( summary );
		box.appendChild( code );
		details.appendChild( box );
	}

	button.addEventListener( 'click', function () {
		var data = new FormData();
		data.append( 'action', 'sendrail_login_test' );
		data.append( 'nonce', config.nonce );
		button.disabled = true;
		result.textContent = '…';
		showDetail( '' );
		fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				var ok = !! ( json && json.success );
				result.textContent = json && json.data && json.data.message ? json.data.message : config.failed;
				result.style.color = ok ? '#007017' : '#b32d2e';
				showDetail( ! ok && json && json.data ? json.data.detail : '' );
				// The server has forgotten the failed sends; the warning about them goes too.
				var notice = ok ? document.getElementById( 'sendrail-login-problem' ) : null;
				if ( notice ) {
					notice.remove();
				}
			} )
			.catch( function () {
				result.textContent = config.failed;
				result.style.color = '#b32d2e';
			} )
			.then( function () {
				button.disabled = false;
			} );
	} );
}() );
