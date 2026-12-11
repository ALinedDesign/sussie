/**
 * Sussie screen: the "Copy for an AI assistant" buttons.
 * Without this file the text shows in a box to copy by hand.
 */
( function () {
	var wrap = document.querySelector( '.sussie-wrap' );
	if ( ! wrap ) {
		return;
	}
	wrap.classList.add( 'sussie-js' );

	// The tickbox swaps the copy text between hidden-name and full email addresses.
	wrap.addEventListener( 'change', function ( event ) {
		var toggle = event.target.closest( '.sussie-ai-full-toggle' );
		if ( ! toggle ) {
			return;
		}
		var box   = toggle.closest( '.sussie-ai' );
		var shown = box ? box.querySelector( '.sussie-ai-text' ) : null;
		var full  = box ? box.querySelector( '.sussie-ai-full' ) : null;
		if ( ! shown || ! full ) {
			return;
		}
		if ( undefined === shown.dataset.hidden ) {
			shown.dataset.hidden = shown.value;
		}
		shown.value = toggle.checked ? full.value : shown.dataset.hidden;
	} );

	wrap.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.sussie-ai-copy' );
		if ( ! button ) {
			return;
		}
		var box  = button.closest( '.sussie-ai' );
		var text = box ? box.querySelector( '.sussie-ai-text' ) : null;
		if ( ! text ) {
			return;
		}
		if ( ! button.dataset.label ) {
			button.dataset.label = button.textContent;
		}

		var copied = function () {
			button.textContent = 'Copied';
			window.setTimeout( function () {
				button.textContent = button.dataset.label;
			}, 2000 );
		};
		var byHand = function () {
			box.classList.add( 'sussie-ai-show' );
			text.focus();
			text.select();
		};

		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text.value ).then( copied, byHand );
		} else {
			byHand();
		}
	} );
}() );

/**
 * Switch panel: dim the rows under a parent that is switched off, and say why.
 * It only changes how the rows look. It never touches a checkbox's checked state,
 * so a child's own value survives its parent being off.
 */
( function () {
	var panel = document.querySelector( '.sussie-switch-panel' );
	if ( ! panel ) {
		return;
	}
	var boxes = panel.querySelectorAll( '.sussie-switch-input' );
	var byKey = {};
	Array.prototype.forEach.call( boxes, function ( box ) {
		byKey[ box.getAttribute( 'data-sussie-key' ) ] = box;
	} );

	function labelOf( box ) {
		var label = panel.querySelector( 'label[for="' + box.id + '"]' );
		return label ? label.textContent : '';
	}

	// The highest ancestor that is unticked, so the note names the real cause.
	function causeOf( box ) {
		var cause  = null;
		var parent = byKey[ box.getAttribute( 'data-sussie-parent' ) ];
		while ( parent ) {
			if ( ! parent.checked ) {
				cause = parent;
			}
			parent = byKey[ parent.getAttribute( 'data-sussie-parent' ) ];
		}
		return cause;
	}

	function refresh() {
		Array.prototype.forEach.call( boxes, function ( box ) {
			var row = box.closest( '.sussie-switch-row' );
			if ( ! row || row.classList.contains( 'sussie-switch-head' ) ) {
				return;
			}
			var cause  = causeOf( box );
			var noteId = box.id + '-note';
			var note   = document.getElementById( noteId );
			var ids    = ( box.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( function ( id ) {
				return id && id !== noteId;
			} );
			row.classList.toggle( 'sussie-switch-dim', !! cause );
			if ( cause ) {
				if ( ! note ) {
					note = document.createElement( 'span' );
					note.className = 'sussie-switch-note';
					note.id = noteId;
					row.querySelector( '.sussie-switch-text' ).appendChild( note );
				}
				note.textContent = cause.getAttribute( 'data-sussie-key' ) === 'sussie' ? 'Off while ' + labelOf( cause ) + ' is off.' : 'Off while \u201c' + labelOf( cause ) + '\u201d is off.';
				ids.push( noteId );
			} else if ( note ) {
				note.parentNode.removeChild( note );
			}
			box.setAttribute( 'aria-describedby', ids.join( ' ' ) );
		} );
	}

	panel.addEventListener( 'change', function ( event ) {
		if ( event.target.classList && event.target.classList.contains( 'sussie-switch-input' ) ) {
			refresh();
		}
	} );
}() );
