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

	const handoffToggle = document.getElementById( 'linkprobe-handoff-toggle' );
	const handoffDetails = document.getElementById( 'linkprobe-handoff-details' );
	const handoffText = document.getElementById( 'linkprobe-handoff-text' );
	const handoffMeta = document.getElementById( 'linkprobe-handoff-meta' );
	const handoffStatus = document.getElementById( 'linkprobe-handoff-status' );
	const handoffCopy = document.getElementById( 'linkprobe-handoff-copy' );
	const handoffDownloadPdf = document.getElementById( 'linkprobe-handoff-download-pdf' );
	const handoffOptions = Array.from( document.querySelectorAll( '.linkprobe-handoff-option' ) );
	const handoffItemsInput = document.getElementById( 'linkprobe-handoff-include-items' );
	const handoffHostsInput = document.getElementById( 'linkprobe-handoff-include-public-hosts' );
	let currentHandoffPayload = data.handoff && typeof data.handoff === 'object' ? data.handoff : null;
	let handoffRequestId = 0;

	function syncHandoffDependencies() {
		if ( ! handoffItemsInput || ! handoffHostsInput ) {
			return;
		}
		if ( ! handoffItemsInput.checked ) {
			handoffHostsInput.checked = false;
			handoffHostsInput.disabled = true;
		} else {
			handoffHostsInput.disabled = false;
		}
	}

	function formatString( template, ...values ) {
		let index = 0;
		return String( template )
			.replace( /%(\d)\$([ds])/g, ( match, position ) => String( values[ Number( position ) - 1 ] ?? '' ) )
			.replace( /%[ds]/g, () => String( values[ index++ ] ?? '' ) );
	}

	function setHandoffStatus( text, isError = false ) {
		if ( ! handoffStatus ) {
			return;
		}
		handoffStatus.textContent = text;
		handoffStatus.classList.toggle( 'is-error', Boolean( isError ) );
	}

	const WINANSI_SPECIAL = {
		0x2013: 0x96, // en-dash
		0x2014: 0x97, // em-dash
		0x2018: 0x91, // left single quote
		0x2019: 0x92, // right single quote
		0x201c: 0x93, // left double quote
		0x201d: 0x94, // right double quote
		0x2022: 0x95, // bullet
		0x2026: 0x85, // ellipsis
	};

	function pdfLiteral( text ) {
		const raw = String( text || '' );
		let out = '';
		for ( let i = 0; i < raw.length; i++ ) {
			const code = raw.charCodeAt( i );
			let byte = 0;
			if ( code >= 0x20 && code <= 0x7e ) {
				byte = code;
			} else if ( code >= 0xa0 && code <= 0xff ) {
				byte = code;
			} else if ( Object.prototype.hasOwnProperty.call( WINANSI_SPECIAL, code ) ) {
				byte = WINANSI_SPECIAL[ code ];
			} else if ( code === 0x09 || code === 0x0a || code === 0x0d ) {
				byte = 0x20;
			} else {
				byte = 0x3f;
			}
			if ( byte === 0x5c || byte === 0x28 || byte === 0x29 ) {
				out += '\\' + String.fromCharCode( byte );
			} else if ( byte >= 0x20 && byte <= 0x7e ) {
				out += String.fromCharCode( byte );
			} else {
				out += '\\' + byte.toString( 8 ).padStart( 3, '0' );
			}
		}
		return '(' + out + ')';
	}

	function wrapPdfText( text, maxWidthPt, fontSize, factor ) {
		const normalized = String( text || '' ).replace( /\s+/g, ' ' ).trim();
		if ( ! normalized ) {
			return [ '' ];
		}
		const maxChars = Math.max( 6, Math.floor( maxWidthPt / ( fontSize * factor ) ) );
		const words = normalized.split( ' ' );
		const lines = [];
		let line = '';
		words.forEach( ( word ) => {
			if ( ! line ) {
				if ( word.length <= maxChars ) {
					line = word;
				} else {
					for ( let pos = 0; pos < word.length; pos += maxChars ) {
						lines.push( word.slice( pos, pos + maxChars ) );
					}
				}
				return;
			}
			if ( line.length + 1 + word.length <= maxChars ) {
				line += ' ' + word;
			} else {
				lines.push( line );
				if ( word.length <= maxChars ) {
					line = word;
				} else {
					line = '';
					for ( let pos = 0; pos < word.length; pos += maxChars ) {
						lines.push( word.slice( pos, pos + maxChars ) );
					}
				}
			}
		} );
		if ( line ) {
			lines.push( line );
		}
		return lines.length ? lines : [ '' ];
	}

	/**
	 * Build a standalone PDF 1.4 binary strictly from the closed-schema payload.
	 * Uses neutral fixed PDF metadata and never reads document.title or window.location.
	 */
	function buildStandalonePdf( payload ) {
		const i18n = data.i18n || {};
		const coverage = payload.coverage || {};
		const options = payload.options || {};
		const buckets = Array.isArray( payload.buckets ) ? payload.buckets : [];
		const items = Array.isArray( payload.items ) ? payload.items : [];

		const PAGE_W = 612;
		const PAGE_H = 792;
		const MARGIN_X = 44;
		const MARGIN_TOP = 48;
		const MARGIN_BOTTOM = 48;
		const CONTENT_W = PAGE_W - MARGIN_X * 2;

		const pages = [];
		let cmds = [];
		let y = PAGE_H - MARGIN_TOP;

		function newPage() {
			if ( cmds.length > 0 ) {
				pages.push( cmds.join( '\n' ) );
			}
			cmds = [];
			y = PAGE_H - MARGIN_TOP;
		}

		function ensureSpace( heightPt ) {
			if ( y - heightPt < MARGIN_BOTTOM ) {
				newPage();
				return true;
			}
			return false;
		}

		function drawText( x, baselineY, text, font, size, color = '0.114 0.137 0.153' ) {
			cmds.push( 'BT ' + color + ' rg /' + font + ' ' + size + ' Tf 1 0 0 1 ' + x.toFixed( 2 ) + ' ' + baselineY.toFixed( 2 ) + ' Tm ' + pdfLiteral( text ) + ' Tj ET' );
		}

		function drawRect( x, bottomY, w, h, strokeColor, fillColor = '', lineWidth = 0.6 ) {
			const ops = [ 'q', lineWidth.toFixed( 2 ) + ' w' ];
			if ( fillColor ) {
				ops.push( fillColor + ' rg' );
			}
			ops.push( strokeColor + ' RG' );
			ops.push( x.toFixed( 2 ) + ' ' + bottomY.toFixed( 2 ) + ' ' + w.toFixed( 2 ) + ' ' + h.toFixed( 2 ) + ' re ' + ( fillColor ? 'B' : 'S' ) );
			ops.push( 'Q' );
			cmds.push( ops.join( ' ' ) );
		}

		function drawLine( x1, y1, x2, y2, strokeColor, lineWidth = 0.8 ) {
			cmds.push( 'q ' + lineWidth.toFixed( 2 ) + ' w ' + strokeColor + ' RG ' + x1.toFixed( 2 ) + ' ' + y1.toFixed( 2 ) + ' m ' + x2.toFixed( 2 ) + ' ' + y2.toFixed( 2 ) + ' l S Q' );
		}

		function drawTable( columns, rows ) {
			const headerH = 20;
			function drawHeaderRow() {
				let cx = MARGIN_X;
				columns.forEach( ( col ) => {
					drawRect( cx, y - headerH, col.width, headerH, '0.765 0.769 0.780', '0.965 0.969 0.969', 0.5 );
					drawText( cx + 5, y - 13.5, col.label, 'F2', 8.5 );
					cx += col.width;
				} );
				y -= headerH;
			}

			ensureSpace( headerH + 24 );
			drawHeaderRow();

			rows.forEach( ( row ) => {
				const cellLines = columns.map( ( col, idx ) => {
					const cell = row[ idx ] || { text: '' };
					const font = cell.font || 'F1';
					const size = cell.size || 8.5;
					const factor = font === 'F3' ? 0.62 : ( font === 'F2' ? 0.56 : 0.52 );
					return {
						lines: wrapPdfText( cell.text, col.width - 10, size, factor ),
						font,
						size,
						color: cell.color || '0.114 0.137 0.153',
					};
				} );
				const maxLines = Math.max( 1, ...cellLines.map( ( c ) => c.lines.length ) );
				const rowH = Math.max( 20, maxLines * 11 + 8 );

				if ( ensureSpace( rowH ) ) {
					drawHeaderRow();
				}

				let cx = MARGIN_X;
				columns.forEach( ( col, idx ) => {
					const info = cellLines[ idx ];
					drawRect( cx, y - rowH, col.width, rowH, '0.765 0.769 0.780', '', 0.5 );
					info.lines.forEach( ( ln, lineIdx ) => {
						drawText( cx + 5, y - 12 - lineIdx * 11, ln, info.font, info.size, info.color );
					} );
					cx += col.width;
				} );
				y -= rowH;
			} );
		}

		// Header block.
		drawText( MARGIN_X, y - 14, i18n.pdfHeading || 'Content Link Health Summary', 'F2', 15 );
		y -= 24;

		const metaRows = [
			[ i18n.pdfScope || 'Scope', String( payload.scope_label || '' ) ],
			[ i18n.pdfScanned || 'Scanned', String( payload.scanned_at || '' ) ],
			[ i18n.pdfPrivacy || 'Privacy', String( payload.privacy_note || '' ) ],
		];
		metaRows.forEach( ( [ label, value ] ) => {
			const wrapped = wrapPdfText( value, CONTENT_W - 64, 8.5, 0.52 );
			drawText( MARGIN_X, y - 9, label, 'F2', 8.5 );
			wrapped.forEach( ( ln, idx ) => {
				drawText( MARGIN_X + 60, y - 9 - idx * 11, ln, 'F1', 8.5, '0.235 0.263 0.290' );
			} );
			y -= wrapped.length * 11 + 3;
		} );

		y -= 4;
		drawLine( MARGIN_X, y, MARGIN_X + CONTENT_W, y, '0.114 0.137 0.153', 1.2 );
		y -= 14;

		// 6-column coverage strip.
		const covItems = [
			[ i18n.pdfChecked || 'Checked', String( coverage.checked || 0 ) ],
			[ i18n.pdfBroken || 'Broken', String( coverage.broken || 0 ) ],
			[ i18n.pdfRedirects || 'Redirects', String( coverage.redirect || 0 ) ],
			[ i18n.pdfRetry || 'Retry / Unknown', String( ( coverage.retry || 0 ) + ( coverage.unknown || 0 ) ) ],
			[ i18n.pdfOk || 'OK', String( coverage.ok || 0 ) ],
			[ i18n.pdfIgnored || 'Ignored', String( coverage.ignored || 0 ) ],
		];
		const gap = 4;
		const boxW = ( CONTENT_W - gap * 5 ) / 6;
		const boxH = 38;
		covItems.forEach( ( [ label, num ], idx ) => {
			const bx = MARGIN_X + idx * ( boxW + gap );
			drawRect( bx, y - boxH, boxW, boxH, '0.765 0.769 0.780', '0.980 0.984 0.984', 0.6 );
			drawText( bx + 6, y - 13, label.toUpperCase(), 'F1', 6.8, '0.314 0.341 0.369' );
			drawText( bx + 6, y - 30, num, 'F2', 13.5 );
		} );
		y -= boxH + 18;

		// Priority Breakdown (Aggregated).
		ensureSpace( 36 );
		drawText( MARGIN_X, y - 11, i18n.pdfBucketsHeading || 'Priority Breakdown (Aggregated)', 'F2', 11 );
		y -= 18;

		if ( buckets.length === 0 ) {
			const emptyMsg = options.include_review ? ( i18n.pdfEmptyAll || '' ) : ( i18n.pdfEmptyBroken || '' );
			const wrapped = wrapPdfText( emptyMsg, CONTENT_W, 9, 0.52 );
			wrapped.forEach( ( ln, idx ) => {
				drawText( MARGIN_X, y - 10 - idx * 12, ln, 'F1', 9, '0.314 0.341 0.369' );
			} );
			y -= wrapped.length * 12 + 10;
		} else {
			drawTable(
				[
					{ label: i18n.pdfColStatus || 'Status', width: 76 },
					{ label: i18n.pdfColHttp || 'HTTP Code', width: 64 },
					{ label: i18n.pdfColLinks || 'Links', width: 44 },
					{ label: i18n.pdfColPostRefs || 'Post Refs', width: 56 },
					{ label: i18n.pdfColAction || 'Recommended Action', width: 284 },
				],
				buckets.map( ( bucket ) => {
					const code = Number( bucket.http_code || 0 );
					return [
						{ text: String( bucket.status_label || '' ), font: 'F2' },
						{ text: code > 0 ? 'HTTP ' + String( code ) : ( i18n.pdfNoHttpCode || 'None' ) },
						{ text: String( bucket.item_count || 0 ) },
						{ text: String( bucket.public_post_references || 0 ) },
						{ text: String( bucket.action_hint || '' ) },
					];
				} )
			);
			y -= 14;
		}

		// Opt-in Admin-Only Item Checklist.
		if ( options.include_items && items.length > 0 ) {
			ensureSpace( 44 );
			drawText( MARGIN_X, y - 11, i18n.pdfItemsHeading || 'Admin-Only Item Checklist (Opt-In)', 'F2', 11 );
			y -= 18;

			const hostsOn = Boolean( options.include_public_hosts );
			const itemCols = hostsOn
				? [
					{ label: i18n.pdfColItemRef || 'Item Ref', width: 62 },
					{ label: i18n.pdfColStatus || 'Status', width: 70 },
					{ label: i18n.pdfColExternalHost || 'External Domain', width: 120 },
					{ label: i18n.pdfColPublicPosts || 'Public Post IDs', width: 96 },
					{ label: i18n.pdfColAction || 'Recommended Action', width: 176 },
				]
				: [
					{ label: i18n.pdfColItemRef || 'Item Ref', width: 68 },
					{ label: i18n.pdfColStatus || 'Status', width: 78 },
					{ label: i18n.pdfColPublicPosts || 'Public Post IDs', width: 138 },
					{ label: i18n.pdfColAction || 'Recommended Action', width: 240 },
				];

			drawTable(
				itemCols,
				items.map( ( item ) => {
					const code = Number( item.http_code || 0 );
					const statusStr = String( item.status_label || '' ) + ( code > 0 ? ' (HTTP ' + String( code ) + ')' : '' );
					const refs = Array.isArray( item.source_refs ) ? item.source_refs.map( String ) : [];
					if ( Number( item.more_sources || 0 ) > 0 ) {
						refs.push( formatString( i18n.pdfMoreSources || '+%d more', item.more_sources ) );
					}
					if ( hostsOn ) {
						const dest = String( item.destination_domain || '' );
						const hostStr = item.redirect_domain ? dest + ' -> ' + String( item.redirect_domain ) : dest;
						return [
							{ text: String( item.item_ref || '' ), font: 'F3', size: 8 },
							{ text: statusStr, font: 'F2', size: 8 },
							{ text: hostStr, font: 'F3', size: 8 },
							{ text: refs.join( ', ' ), size: 8 },
							{ text: String( item.action_hint || '' ), size: 8 },
						];
					}
					return [
						{ text: String( item.item_ref || '' ), font: 'F3', size: 8.5 },
						{ text: statusStr, font: 'F2', size: 8.5 },
						{ text: refs.join( ', ' ), size: 8.5 },
						{ text: String( item.action_hint || '' ), size: 8.5 },
					];
				} )
			);

			if ( payload.truncated ) {
				ensureSpace( 18 );
				drawText( MARGIN_X, y - 11, formatString( i18n.pdfTruncated || '', payload.shown_count || 0, payload.total_matching || 0 ), 'F1', 8, '0.314 0.341 0.369' );
				y -= 16;
			}
			y -= 8;
		}

		// Independent optional attribution footer.
		if ( payload.attribution ) {
			const footerLines = wrapPdfText( String( payload.attribution ), CONTENT_W, 8.5, 0.52 );
			ensureSpace( footerLines.length * 11 + 16 );
			drawLine( MARGIN_X, y, MARGIN_X + CONTENT_W, y, '0.765 0.769 0.780', 0.6 );
			y -= 12;
			footerLines.forEach( ( ln, idx ) => {
				drawText( MARGIN_X, y - idx * 11, ln, 'F1', 8.5, '0.314 0.341 0.369' );
			} );
		}

		pages.push( cmds.join( '\n' ) );

		// Assemble PDF 1.4 objects with neutral fixed metadata only.
		// Objects: 1=Catalog, 2=Pages, 3=F1(Helvetica), 4=F2(Helvetica-Bold), 5=F3(Courier), 6=Info, then pairs of (Page, Stream).
		const objects = [];
		const pageObjIds = [];
		const firstPageObjId = 7;
		pages.forEach( ( _, idx ) => {
			pageObjIds.push( firstPageObjId + idx * 2 );
		} );

		objects.push( '1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n' );
		objects.push( '2 0 obj\n<< /Type /Pages /Kids [' + pageObjIds.map( ( id ) => id + ' 0 R' ).join( ' ' ) + '] /Count ' + pages.length + ' >>\nendobj\n' );
		objects.push( '3 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>\nendobj\n' );
		objects.push( '4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>\nendobj\n' );
		objects.push( '5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>\nendobj\n' );
		objects.push(
			'6 0 obj\n<< /Title ' + pdfLiteral( 'Content Link Health Summary' ) +
			' /Subject ' + pdfLiteral( 'Closed-Schema Link Health Summary' ) +
			' /Creator ' + pdfLiteral( 'Content Link Health Check' ) +
			' /Producer ' + pdfLiteral( 'Local Standalone PDF Export' ) +
			' >>\nendobj\n'
		);

		pages.forEach( ( stream, idx ) => {
			const pageId = firstPageObjId + idx * 2;
			const contentId = pageId + 1;
			objects.push(
				pageId + ' 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' + PAGE_W + ' ' + PAGE_H + '] /Resources << /Font << /F1 3 0 R /F2 4 0 R /F3 5 0 R >> >> /Contents ' + contentId + ' 0 R >>\nendobj\n'
			);
			objects.push(
				contentId + ' 0 obj\n<< /Length ' + stream.length + ' >>\nstream\n' + stream + '\nendstream\nendobj\n'
			);
		} );

		let pdf = '%PDF-1.4\n';
		const offsets = [ 0 ];
		objects.forEach( ( obj ) => {
			offsets.push( pdf.length );
			pdf += obj;
		} );
		const xrefStart = pdf.length;
		pdf += 'xref\n0 ' + ( objects.length + 1 ) + '\n';
		pdf += '0000000000 65535 f \n';
		for ( let i = 1; i < offsets.length; i++ ) {
			pdf += String( offsets[ i ] ).padStart( 10, '0' ) + ' 00000 n \n';
		}
		pdf += 'trailer\n<< /Size ' + ( objects.length + 1 ) + ' /Root 1 0 R /Info 6 0 R >>\nstartxref\n' + xrefStart + '\n%%EOF\n';

		const bytes = new Uint8Array( pdf.length );
		for ( let i = 0; i < pdf.length; i++ ) {
			bytes[ i ] = pdf.charCodeAt( i ) & 0xff;
		}
		return bytes;
	}

	function updateHandoffMeta( payload ) {
		if ( ! handoffMeta ) {
			return;
		}
		const i18n = data.i18n || {};
		const options = payload.options || {};
		const parts = [];
		if ( options.include_items ) {
			parts.push( formatString( i18n.handoffModeItems || 'Opt-in checklist: %1$d of %2$d opaque items', payload.shown_count || 0, payload.total_matching || 0 ) );
			if ( options.include_public_hosts ) {
				parts.push( i18n.handoffDomainsOn || 'Public external domains on' );
			}
		} else {
			parts.push( i18n.handoffModeSummary || 'Closed summary only (fixed labels and counts)' );
		}
		parts.push( options.include_attribution ? ( i18n.handoffAttrOn || 'Attribution footer on' ) : ( i18n.handoffAttrOff || 'Attribution footer off' ) );
		handoffMeta.textContent = parts.join( ' · ' );
	}

	function currentHandoffParams() {
		const params = {};
		handoffOptions.forEach( ( input ) => {
			params[ input.name ] = ( ! input.disabled && input.checked ) ? '1' : '0';
		} );
		return params;
	}

	function refreshHandoff() {
		if ( ! handoffText ) {
			return Promise.resolve();
		}
		syncHandoffDependencies();
		const reqId = ++handoffRequestId;
		setHandoffStatus( data.i18n.handoffUpdating || 'Updating preview…' );
		return request( 'linkprobe_handoff', currentHandoffParams() )
			.then( ( payload ) => {
				if ( reqId !== handoffRequestId ) {
					return;
				}
				if ( ! payload || ! payload.success || ! payload.data ) {
					throw new Error( 'Handoff failed' );
				}
				currentHandoffPayload = payload.data;
				handoffText.value = String( payload.data.plain_text || '' );
				updateHandoffMeta( payload.data );
				setHandoffStatus( data.i18n.handoffUpdated || 'Preview updated.' );
			} )
			.catch( () => {
				if ( reqId === handoffRequestId ) {
					setHandoffStatus( data.i18n.handoffError || 'Could not update the preview.', true );
				}
			} );
	}

	syncHandoffDependencies();

	if ( handoffToggle && handoffDetails ) {
		handoffToggle.addEventListener( 'click', function () {
			const willOpen = ! handoffDetails.open;
			handoffDetails.open = willOpen;
			handoffToggle.setAttribute( 'aria-expanded', willOpen ? 'true' : 'false' );
			if ( willOpen ) {
				handoffDetails.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
				const firstOption = handoffOptions[ 0 ];
				if ( firstOption ) {
					firstOption.focus();
				}
			}
		} );
		handoffDetails.addEventListener( 'toggle', function () {
			handoffToggle.setAttribute( 'aria-expanded', handoffDetails.open ? 'true' : 'false' );
		} );
	}

	handoffOptions.forEach( ( input ) => {
		input.addEventListener( 'change', function () {
			refreshHandoff();
		} );
	} );

	if ( handoffCopy && handoffText ) {
		handoffCopy.addEventListener( 'click', function () {
			const text = handoffText.value;
			const onCopied = () => setHandoffStatus( data.i18n.handoffCopied || 'Copied handoff summary to clipboard.' );
			const onFailed = () => setHandoffStatus( data.i18n.handoffCopyError || 'Copy failed.', true );
			const fallbackCopy = () => {
				try {
					handoffText.focus();
					handoffText.select();
					if ( typeof handoffText.setSelectionRange === 'function' ) {
						handoffText.setSelectionRange( 0, text.length );
					}
					if ( document.execCommand && document.execCommand( 'copy' ) ) {
						onCopied();
						return;
					}
				} catch ( err ) {
					// Fall through to manual-copy hint.
				}
				onFailed();
			};

			if ( navigator.clipboard && typeof navigator.clipboard.writeText === 'function' ) {
				navigator.clipboard.writeText( text ).then( onCopied ).catch( fallbackCopy );
				return;
			}
			fallbackCopy();
		} );
	}

	if ( handoffDownloadPdf ) {
		handoffDownloadPdf.addEventListener( 'click', function () {
			if ( ! currentHandoffPayload ) {
				setHandoffStatus( data.i18n.handoffPdfError || 'Could not generate the PDF file.', true );
				return;
			}
			try {
				const pdfBytes = buildStandalonePdf( currentHandoffPayload );
				const blob = new Blob( [ pdfBytes ], { type: 'application/pdf' } );
				const url = URL.createObjectURL( blob );
				const link = document.createElement( 'a' );
				link.href = url;
				link.download = 'content-link-health-summary.pdf';
				document.body.appendChild( link );
				link.click();
				link.remove();
				window.setTimeout( () => URL.revokeObjectURL( url ), 1000 );
				setHandoffStatus( data.i18n.handoffPdfDownloaded || 'Downloaded standalone PDF summary.' );
			} catch ( err ) {
				setHandoffStatus( data.i18n.handoffPdfError || 'Could not generate the PDF file.', true );
			}
		} );
	}
}() );
