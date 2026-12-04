/**
 * Simline admin: template editor (placeholders, counter, preview), feature switches and the
 * "Send text" box on the order screen. No dependencies.
 */
( function () {
	'use strict';

	var config = window.simlineAdmin || { i18n: {}, sample: {} };
	var GSM = '@£$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !"#¤%&\'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà';
	var GSM_EXT = '^{}\\[~]|€';

	function format( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( template || '' ).replace( /%(\d\$)?[sd]/g, function ( match, pos ) {
			var value = pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ i++ ];
			return value === undefined ? match : String( value );
		} );
	}

	/** Same rules as Simline_Template::segments(). */
	function segments( text ) {
		var chars = Array.from( text );
		var units = 0;
		var gsm = chars.every( function ( c ) {
			if ( GSM_EXT.indexOf( c ) !== -1 ) {
				units += 2;
				return true;
			}
			if ( GSM.indexOf( c ) !== -1 ) {
				units += 1;
				return true;
			}
			return false;
		} );
		if ( ! gsm ) {
			units = text.length; // UTF-16 code units.
		}
		var single = gsm ? 160 : 70;
		var multi = gsm ? 153 : 67;
		var count = units === 0 ? 0 : units <= single ? 1 : Math.ceil( units / multi );
		return { gsm: gsm, units: units, segments: count, chars: chars.length };
	}

	function render( template ) {
		var vars = config.sample || {};
		return template
			.replace( /\{([a-z_]+)\}/g, function ( match, name ) {
				return Object.prototype.hasOwnProperty.call( vars, name ) ? String( vars[ name ] ).replace( /[\s\u00a0\u2007\u202f]+/g, ' ' ).trim() : match;
			} )
			.split( '\n' )
			.map( function ( line ) {
				return line.replace( / {2,}/g, ' ' ).trim();
			} )
			.join( '\n' )
			.trim();
	}

	function counterText( text ) {
		var info = segments( text );
		var out = format( config.i18n.counter, info.chars, info.segments );
		if ( ! info.gsm ) {
			out = config.i18n.unicode + ' · ' + out;
		}
		return { text: out, info: info };
	}

	// Template editor.
	var template = document.querySelector( '.simline-template' );
	if ( template ) {
		var counter = document.querySelector( '.simline-editor .simline-counter' );
		var bubble = document.querySelector( '.simline-bubble' );
		var tip = document.querySelector( '.simline-tip' );
		var update = function () {
			var rendered = render( template.value );
			var result = counterText( rendered );
			if ( counter ) {
				counter.textContent = result.text;
			}
			if ( bubble ) {
				bubble.textContent = rendered;
			}
			if ( tip ) {
				tip.hidden = result.info.gsm || result.info.segments < 2;
				tip.textContent = config.i18n.gsmTip;
			}
		};
		template.addEventListener( 'input', update );
		update();

		document.querySelectorAll( '.simline-chip' ).forEach( function ( chip ) {
			chip.addEventListener( 'click', function () {
				var insert = chip.getAttribute( 'data-insert' );
				var start = template.selectionStart || 0;
				var end = template.selectionEnd || 0;
				template.value = template.value.slice( 0, start ) + insert + template.value.slice( end );
				template.focus();
				template.selectionStart = template.selectionEnd = start + insert.length;
				update();
			} );
		} );
	}

	// Feature switches submit their form.
	document.querySelectorAll( '[data-simline-autosubmit]' ).forEach( function ( input ) {
		input.addEventListener( 'change', function () {
			if ( input.form ) {
				input.form.submit();
			}
		} );
	} );

	// Order screen: "Send text" box.
	var box = document.querySelector( '.simline-order-box' );
	if ( box ) {
		var body = box.querySelector( '#simline-order-body' );
		var to = box.querySelector( '#simline-order-to' );
		var button = box.querySelector( '.simline-order-send' );
		var spinner = box.querySelector( '.spinner' );
		var result = box.querySelector( '.simline-order-result' );
		var boxCounter = box.querySelector( '.simline-counter' );
		var newRequestId = function () {
			return window.crypto && window.crypto.randomUUID ? window.crypto.randomUUID() : String( Date.now() ) + '-' + Math.random().toString( 16 ).slice( 2 );
		};
		var requestId = newRequestId();

		body.addEventListener( 'input', function () {
			boxCounter.textContent = body.value ? counterText( body.value ).text : '';
			requestId = newRequestId();
		} );

		button.addEventListener( 'click', function () {
			if ( ! body.value.trim() ) {
				result.textContent = config.i18n.emptyMsg;
				return;
			}
			button.disabled = true;
			spinner.classList.add( 'is-active' );
			result.textContent = config.i18n.sending;
			var data = new FormData();
			data.append( 'action', 'simline_send_order_text' );
			data.append( 'nonce', config.nonce );
			data.append( 'order_id', box.getAttribute( 'data-order-id' ) );
			data.append( 'to', to.value );
			data.append( 'body', body.value );
			data.append( 'request_id', requestId );
			fetch( config.ajaxUrl, { method: 'POST', body: data, credentials: 'same-origin' } )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( json ) {
					result.textContent = ( json && json.data && json.data.message ) || config.i18n.failed;
					result.className = 'simline-order-result ' + ( json && json.success ? 'is-ok' : 'is-bad' );
					if ( json && json.success ) {
						body.value = '';
						boxCounter.textContent = '';
						requestId = newRequestId();
					}
				} )
				.catch( function () {
					result.textContent = config.i18n.failed;
					result.className = 'simline-order-result is-bad';
				} )
				.finally( function () {
					button.disabled = false;
					spinner.classList.remove( 'is-active' );
				} );
		} );
	}
} )();
