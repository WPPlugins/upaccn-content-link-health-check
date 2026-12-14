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

	function format( template, ...values ) {
		let index = 0;
		return String( template )
			.replace( /%(\d)\$d/g, ( match, position ) => String( values[ Number( position ) - 1 ] ?? 0 ) )
			.replace( /%d/g, () => String( values[ index++ ] ?? 0 ) );
	}

	function describe( payload ) {
		const state = payload && payload.data ? payload.data : {};
		const counts = state.counts || {};
		if ( state.phase === 'discover' ) {
			return format( data.i18n.discovering, state.posts_seen || 0 );
		}
		if ( state.phase === 'check' ) {
			const checked = ( counts.all || 0 ) - ( counts.pending || 0 );
			return format( data.i18n.checking, checked, counts.all || 0 );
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

	function rowFailed( button ) {
		button.disabled = false;
		const cell = button.closest( 'td' );
		if ( cell && ! cell.querySelector( '.linkprobe-row-error' ) ) {
			const note = document.createElement( 'p' );
			note.className = 'linkprobe-row-error';
			note.setAttribute( 'role', 'alert' );
			note.textContent = data.i18n.rowError;
			cell.appendChild( note );
		}
	}

	document.addEventListener( 'click', function ( event ) {
		const ignore = event.target.closest( '.linkprobe-ignore' );
		if ( ignore ) {
			ignore.disabled = true;
			request( 'linkprobe_ignore', { link_id: ignore.dataset.linkId || '', mode: ignore.dataset.mode || 'ignore' } )
				.then( ( payload ) => {
					if ( ! payload.success ) {
						throw new Error( 'Ignore failed' );
					}
					window.location.reload();
				} )
				.catch( () => rowFailed( ignore ) );
			return;
		}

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
			.catch( () => rowFailed( button ) );
	} );
}() );
