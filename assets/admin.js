( function () {
	'use strict';

	if ( typeof window.LinkProbeData === 'undefined' ) {
		return;
	}

	const data = window.LinkProbeData;
	const startButton = document.getElementById( 'linkprobe-start-scan' );
	const progress = document.getElementById( 'linkprobe-progress' );

	function request( action, extra = {} ) {
		const body = new URLSearchParams( Object.assign( { action, nonce: data.nonce }, extra ) );
		return fetch( data.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
		} ).then( ( response ) => response.json() );
	}

	function describe( payload ) {
		const state = payload && payload.data ? payload.data : {};
		const counts = state.counts || {};
		if ( state.phase === 'discover' ) {
			return `Discovering links… ${ state.posts_seen || 0 } posts inspected.`;
		}
		if ( state.phase === 'check' ) {
			const checked = ( counts.all || 0 ) - ( counts.pending || 0 );
			return `Checking URLs… ${ checked } of ${ counts.all || 0 } checked.`;
		}
		return data.i18n.done;
	}

	function processNext() {
		request( 'linkprobe_process_batch' )
			.then( ( payload ) => {
				if ( ! payload.success ) {
					throw new Error( 'Request failed' );
				}
				progress.textContent = describe( payload );
				if ( payload.data.phase === 'done' ) {
					window.location.reload();
					return;
				}
				window.setTimeout( processNext, 50 );
			} )
			.catch( () => {
				progress.textContent = data.i18n.error;
				if ( startButton ) {
					startButton.disabled = false;
				}
			} );
	}

	if ( startButton ) {
		startButton.addEventListener( 'click', function () {
			startButton.disabled = true;
			progress.textContent = data.i18n.starting;
			request( 'linkprobe_start_scan' )
				.then( ( payload ) => {
					if ( ! payload.success ) {
						throw new Error( 'Start failed' );
					}
					progress.textContent = data.i18n.working;
					processNext();
				} )
				.catch( () => {
					progress.textContent = data.i18n.error;
					startButton.disabled = false;
				} );
		} );
	}

	const resumeButton = document.getElementById( 'linkprobe-resume-scan' );
	if ( resumeButton ) {
		resumeButton.addEventListener( 'click', function () {
			resumeButton.disabled = true;
			if ( startButton ) {
				startButton.disabled = true;
			}
			progress.textContent = data.i18n.working;
			processNext();
		} );
	}

	document.addEventListener( 'click', function ( event ) {
		const button = event.target.closest( '.linkprobe-recheck' );
		if ( ! button ) {
			return;
		}
		button.disabled = true;
		request( 'linkprobe_recheck', { link_id: button.dataset.linkId || '' } )
			.then( ( payload ) => {
				if ( ! payload.success ) {
					throw new Error( 'Recheck failed' );
				}
				window.location.reload();
			} )
			.catch( () => {
				button.disabled = false;
			} );
	} );
}() );
