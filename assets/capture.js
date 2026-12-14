( function () {
	if ( ! window.wpAiAgentCapture ) {
		return;
	}

	function send( payload ) {
		try {
			window.fetch( window.wpAiAgentCapture.url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': window.wpAiAgentCapture.nonce,
				},
				body: JSON.stringify( payload ),
			} );
		} catch ( e ) {
			// Capture must never break wp-admin.
		}
	}

	window.addEventListener( 'error', function ( event ) {
		send( {
			message: event.message || 'Script error',
			source: event.filename || '',
			line: event.lineno || 0,
			stack: event.error && event.error.stack ? String( event.error.stack ).slice( 0, 2000 ) : '',
		} );
	} );

	window.addEventListener( 'unhandledrejection', function ( event ) {
		var reason = event.reason;
		var message = reason && reason.message ? reason.message : String( reason );
		send( {
			message: message,
			source: '',
			line: 0,
			stack: reason && reason.stack ? String( reason.stack ).slice( 0, 2000 ) : '',
		} );
	} );
}() );
