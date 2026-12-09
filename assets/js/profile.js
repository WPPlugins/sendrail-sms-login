/* Buttons of the "SMS login" box. */
( function () {
	'use strict';

	var config = window.sendrailLogin;
	if ( ! config ) {
		return;
	}

	function value( box, selector ) {
		var input = box.querySelector( selector );
		return input ? input.value : '';
	}

	function show( box, html ) {
		box.innerHTML = html;
		var first = box.querySelector( '.sendrail-login-code' ) || box.querySelector( '.sendrail-login-msg' );
		if ( first && first.focus && first.tagName === 'INPUT' ) {
			first.focus();
		}
	}

	function fail( box, text ) {
		var old = box.querySelector( '.sendrail-login-msg.sendrail-login-js' );
		if ( old ) {
			old.remove();
		}
		var message = document.createElement( 'p' );
		message.className = 'sendrail-login-msg sendrail-login-error sendrail-login-js';
		message.setAttribute( 'role', 'status' );
		message.textContent = text;
		box.insertBefore( message, box.firstChild );
	}

	function run( box, step ) {
		var data = new FormData();
		data.append( 'action', 'sendrail_login' );
		data.append( 'nonce', config.nonce );
		data.append( 'step', step );
		data.append( 'user', box.getAttribute( 'data-user' ) || '' );
		data.append( 'context', box.getAttribute( 'data-context' ) || '' );
		data.append( 'phone', value( box, '.sendrail-login-phone' ) );
		data.append( 'code', value( box, '.sendrail-login-code' ) );

		box.classList.add( 'is-busy' );
		fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( json && json.success && json.data && typeof json.data.html === 'string' ) {
					show( box, json.data.html );
				} else {
					fail( box, json && json.data && json.data.message ? json.data.message : config.failed );
				}
			} )
			.catch( function () {
				fail( box, config.failed );
			} )
			.then( function () {
				box.classList.remove( 'is-busy' );
			} );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '[data-sendrail-step]' ) : null;
		var box = button ? button.closest( '.sendrail-login-box' ) : null;
		if ( ! box ) {
			return;
		}
		event.preventDefault();

		var step = button.getAttribute( 'data-sendrail-step' );
		if ( step === 'toggle' ) {
			var setup = box.querySelector( '.sendrail-login-setup' );
			if ( setup ) {
				setup.hidden = ! setup.hidden;
			}
			return;
		}
		var question = button.getAttribute( 'data-confirm' );
		if ( question && ! window.confirm( question ) ) {
			return;
		}
		run( box, step );
	} );

	// The form around the box in WooCommerce My account only gives it the look of the account form.
	document.addEventListener( 'submit', function ( event ) {
		if ( event.target.classList && event.target.classList.contains( 'sendrail-login-form' ) ) {
			event.preventDefault();
		}
	} );

	// The box can sit inside the profile form: Enter must press its own button, not save the profile.
	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key !== 'Enter' || ! event.target.closest ) {
			return;
		}
		var box = event.target.closest( '.sendrail-login-box' );
		if ( ! box || event.target.tagName !== 'INPUT' ) {
			return;
		}
		event.preventDefault();
		run( box, event.target.classList.contains( 'sendrail-login-code' ) ? 'confirm' : 'start' );
	} );
}() );
