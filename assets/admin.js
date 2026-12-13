/**
 * The LaminarFlow page: the check-up in batches with its progress, the fixes without a reload, LaminarFlow's part loaded
 * after the page, its state followed while it works. Every form also works without this script.
 */
( function () {
	'use strict';

	var config = window.laminarflowAdmin || {};

	/**
	 * Posts a form, or its fields read before they were disabled, to admin-ajax.php, with some fields replaced; resolves
	 * with the JSON answer and its HTTP status.
	 */
	function send( form, replace ) {
		var data = form instanceof window.FormData ? form : new window.FormData( form );
		Object.keys( replace || {} ).forEach( function ( key ) {
			data.set( key, replace[ key ] );
		} );

		return window
			.fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) {
				return response
					.json()
					.catch( function () {
						return {};
					} )
					.then( function ( json ) {
						json.httpOk = response.ok;
						return json;
					} );
			} );
	}

	function format( text, first, second ) {
		return String( text ).replace( '%1$s', first ).replace( '%2$s', second );
	}

	function setDisabled( form, disabled ) {
		form.querySelectorAll( 'button, input[type="text"]' ).forEach( function ( field ) {
			field.disabled = disabled;
		} );
	}

	// ------------------------------------------------------------------------------------------- the check-up

	/**
	 * Reloads the page once a check-up is done.
	 */
	function reloadPage() {
		window.location.reload();
	}

	/**
	 * Runs the check-up batch after batch from a form of the first node, showing its progress there; reloads the page
	 * once it is done.
	 */
	function runCheckup( form, start ) {
		var node = form.closest( '.laminarflow-node' );
		var box = node.querySelector( '[data-laminarflow-run]' );
		if ( ! box ) {
			box = document.createElement( 'div' );
			box.className = 'laminarflow-progress';
			box.setAttribute( 'data-laminarflow-run', '' );
			box.innerHTML = '<progress max="1" value="0"></progress><p class="laminarflow-node-note" role="status" data-laminarflow-progress></p>';
			node.querySelectorAll( '.laminarflow-checkup-score, .laminarflow-score, .laminarflow-node-value, .laminarflow-node-note:not(.laminarflow-muted)' ).forEach( function ( old ) {
				old.remove();
			} );
			node.insertBefore( box, form );
		}
		var bar = box.querySelector( 'progress' );
		var note = box.querySelector( '[data-laminarflow-progress]' );
		form.hidden = true;

		function step( first ) {
			send( form, { action: 'laminarflow_step', start: first ? '1' : '' } )
				.then( function ( json ) {
					if ( ! json.success || ! json.data ) {
						throw new Error( 'step' );
					}
					var progress = json.data;
					// The check could not be stored: it stops here, and says so.
					if ( progress.failed ) {
						note.textContent = config.unsaved;
						return;
					}
					bar.max = Math.max( progress.total, 1 );
					bar.value = progress.checked;
					note.textContent = progress.checked >= progress.total && ! progress.done
						? config.finishing
						: format( config.checking, progress.checked.toLocaleString(), progress.total.toLocaleString() );
					if ( progress.done ) {
						reloadPage();
						return;
					}
					step( false );
				} )
				.catch( function () {
					note.textContent = config.failed;
				} );
		}

		step( start );
	}

	// ------------------------------------------------------------------------------------------- the fixes

	function updateFinding( form, json ) {
		var finding = form.closest( '[data-laminarflow-type]' );
		if ( ! finding || ! finding.matches( '.laminarflow-finding' ) ) {
			return;
		}
		var title = finding.querySelector( '[data-laminarflow-title]' );
		if ( json.count > 0 ) {
			if ( json.title ) {
				title.textContent = json.title;
			}
			return;
		}
		finding.classList.remove( 'laminarflow-tone-red', 'laminarflow-tone-amber', 'laminarflow-tone-grey' );
		finding.classList.add( 'laminarflow-tone-green' );
		var dot = finding.querySelector( 'summary .laminarflow-dot' );
		dot.classList.remove( 'laminarflow-dot-red', 'laminarflow-dot-amber', 'laminarflow-dot-grey' );
		dot.classList.add( 'laminarflow-dot-green' );
		var level = finding.querySelector( '[data-laminarflow-level]' );
		if ( level ) {
			level.remove();
		}
		if ( ! finding.querySelector( '.laminarflow-done-tag' ) ) {
			var tag = document.createElement( 'span' );
			tag.className = 'laminarflow-done-tag';
			tag.textContent = config.done;
			title.after( tag );
		}
	}

	function fix( form ) {
		var result = form.querySelector( '[data-laminarflow-result]' );
		// Read before the fields are disabled: a disabled field is left out of the form's data.
		var data = new window.FormData( form );
		setDisabled( form, true );
		result.className = 'laminarflow-result';
		result.textContent = config.saving;

		send( data )
			.then( function ( json ) {
				result.textContent = json.message || config.error;
				result.classList.add( json.ok ? 'is-ok' : 'is-error' );
				if ( ! json.ok && false === json.listed ) {
					form.querySelectorAll( 'button, input[type="text"]' ).forEach( function ( field ) {
						field.hidden = true;
					} );
					updateFinding( form, json );
					return;
				}
				if ( ! json.ok ) {
					setDisabled( form, false );
					return;
				}
				form.querySelectorAll( 'button' ).forEach( function ( button ) {
					button.hidden = true;
				} );
				var item = form.closest( '.laminarflow-item' );
				if ( item ) {
					item.classList.add( 'is-done' );
				}
				updateFinding( form, json );
			} )
			.catch( function () {
				result.textContent = config.error;
				result.classList.add( 'is-error' );
				setDisabled( form, false );
			} );
	}

	// ------------------------------------------------------------------------------------------- the streamlines

	var SVG = 'http://www.w3.org/2000/svg';
	var STREAMS = [ '#3b4cf5', '#1d8cf0', '#08b5c8', '#14c79a' ];

	function dot( layer, x, y ) {
		var circle = document.createElementNS( SVG, 'circle' );
		circle.setAttribute( 'cx', x.toFixed( 1 ) );
		circle.setAttribute( 'cy', y.toFixed( 1 ) );
		circle.setAttribute( 'r', '3.5' );
		layer.appendChild( circle );
	}

	/**
	 * Draws LaminarFlow's four streamlines in a canvas: from the middle of its first node's right edge to the middle of
	 * the left edge of each node beside it. Nothing where the nodes stand one under the other.
	 */
	function drawLines( canvas ) {
		var layer = canvas.querySelector( '[data-laminarflow-lines]' );
		var nodes = Array.prototype.slice.call( canvas.querySelectorAll( '.laminarflow-node' ) );
		if ( ! layer ) {
			return;
		}
		while ( layer.firstChild ) {
			layer.removeChild( layer.firstChild );
		}
		if ( nodes.length < 2 ) {
			return;
		}
		// The layer covers the canvas inside its border: its origin and size, in pixels.
		var box = canvas.getBoundingClientRect();
		var left = box.left + canvas.clientLeft;
		var top = box.top + canvas.clientTop;
		var from = nodes[ 0 ].getBoundingClientRect();
		var sx = from.right - left;
		var sy = from.top - top + from.height / 2;
		var ends = [];
		layer.setAttribute( 'viewBox', '0 0 ' + canvas.clientWidth + ' ' + canvas.clientHeight );
		nodes.slice( 1 ).forEach( function ( node ) {
			var to = node.getBoundingClientRect();
			var tx = to.left - left;
			var ty = to.top - top + to.height / 2;
			if ( tx < sx + 24 ) {
				return;
			}
			var bend = ( tx - sx ) * 0.55;
			STREAMS.forEach( function ( colour, index ) {
				var spread = ( index - 1.5 ) * 2.4;
				var path = document.createElementNS( SVG, 'path' );
				path.setAttribute(
					'd',
					'M' + sx.toFixed( 1 ) + ' ' + ( sy + spread * 0.4 ).toFixed( 1 ) +
						' C' + ( sx + bend ).toFixed( 1 ) + ' ' + ( sy + spread ).toFixed( 1 ) +
						' ' + ( tx - bend ).toFixed( 1 ) + ' ' + ( ty + spread ).toFixed( 1 ) +
						' ' + tx.toFixed( 1 ) + ' ' + ( ty + spread * 0.4 ).toFixed( 1 )
				);
				path.setAttribute( 'stroke', colour );
				layer.appendChild( path );
			} );
			ends.push( [ tx, ty ] );
		} );
		if ( ends.length ) {
			dot( layer, sx, sy );
			ends.forEach( function ( end ) {
				dot( layer, end[ 0 ], end[ 1 ] );
			} );
		}
	}

	/**
	 * Draws the streamlines of every canvas within a part of the page, and again whenever its size changes.
	 */
	function watchCanvases( root ) {
		root.querySelectorAll( '.laminarflow-canvas' ).forEach( watchCanvas );
	}

	function watchCanvas( canvas ) {
		if ( ! canvas.querySelector( '[data-laminarflow-lines]' ) ) {
			return;
		}
		var pending = false;
		var redraw = function () {
			if ( pending ) {
				return;
			}
			pending = true;
			window.requestAnimationFrame( function () {
				pending = false;
				drawLines( canvas );
			} );
		};
		redraw();
		if ( window.ResizeObserver ) {
			var watch = new window.ResizeObserver( redraw );
			watch.observe( canvas );
			canvas.querySelectorAll( '.laminarflow-node' ).forEach( function ( node ) {
				watch.observe( node );
			} );
		} else {
			window.addEventListener( 'resize', redraw );
		}
	}

	document.querySelectorAll( '.laminarflow' ).forEach( watchCanvases );

	// ------------------------------------------------------------------------------------------- the forms

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form.closest || ! form.closest( '.laminarflow' ) ) {
			return;
		}
		if ( form.matches( '[data-laminarflow-fix]' ) ) {
			event.preventDefault();
			fix( form );
			return;
		}
		if ( form.matches( '[data-laminarflow-checkup]' ) ) {
			event.preventDefault();
			runCheckup( form, ! form.querySelector( 'input[name="continue"]' ) );
			return;
		}
		// A form that waits for LaminarFlow says so under its button.
		var busy = form.getAttribute( 'data-laminarflow-busy' );
		var submit = form.querySelector( '.laminarflow-submit' );
		if ( busy && submit && ! form.querySelector( '.laminarflow-busy' ) ) {
			var note = document.createElement( 'p' );
			note.className = 'laminarflow-busy';
			note.setAttribute( 'role', 'status' );
			note.textContent = busy;
			submit.parentNode.insertBefore( note, submit.nextSibling );
		}
		// A form that opens LaminarFlow in a new tab opens one for a double click.
		if ( '_blank' === form.getAttribute( 'target' ) ) {
			var sent = parseInt( form.getAttribute( 'data-laminarflow-sent' ) || '0', 10 );
			if ( Date.now() - sent < 4000 ) {
				event.preventDefault();
				return;
			}
			form.setAttribute( 'data-laminarflow-sent', String( Date.now() ) );
		}
		// A form that reloads the page: one click only.
		if ( '_blank' !== form.getAttribute( 'target' ) ) {
			window.setTimeout( function () {
				form.querySelectorAll( 'button' ).forEach( function ( button ) {
					button.disabled = true;
				} );
			}, 0 );
		}
	} );

	/**
	 * Reloads the page, never while something is being typed on it (then it waits and looks again).
	 */
	function reloadWhenIdle( wait ) {
		var typing = Array.prototype.some.call( document.querySelectorAll( '.laminarflow input[type="text"], .laminarflow input[type="email"], .laminarflow textarea' ), function ( field ) {
			return ( '' !== field.value && field.defaultValue !== field.value ) || document.activeElement === field;
		} );
		var open = document.querySelector( '.laminarflow details.laminarflow-disconnect[open]' );
		if ( typing || open ) {
			window.setTimeout( function () {
				reloadWhenIdle( wait );
			}, wait );
			return;
		}
		window.location.reload();
	}

	// ------------------------------------------------------------------------------------------- LaminarFlow at work

	var every = Math.max( 3, parseInt( config.every, 10 ) || 5 ) * 1000;

	/**
	 * Asks the plugin, through admin-ajax.php, for LaminarFlow's state; resolves with the response.
	 */
	function ask( fields ) {
		var data = new window.FormData();
		data.set( 'action', 'laminarflow_state' );
		data.set( '_ajax_nonce', config.state || '' );
		Object.keys( fields || {} ).forEach( function ( key ) {
			data.set( key, fields[ key ] );
		} );

		return window
			.fetch( config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: data } )
			.then( function ( response ) {
				if ( ! response.ok ) {
					throw new Error( 'state' );
				}
				return response;
			} );
	}

	/**
	 * Follows LaminarFlow: while it works, its state is asked every few seconds, for half an hour at most, and the page
	 * shown again once it changed; otherwise only when the tab comes back.
	 */
	function followLaminarFlow( follow ) {
		var stamp = follow.getAttribute( 'data-laminarflow-follow' );
		var working = '1' === follow.getAttribute( 'data-laminarflow-working' );
		var asked = Date.now();
		var rounds = 0;
		var timer = null;
		var next = function () {
			if ( working && ++rounds < 360 ) {
				timer = window.setTimeout( check, every );
			}
		};
		var check = function () {
			timer = null;
			asked = Date.now();
			ask()
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( json ) {
					if ( json.connected && ! json.ok && 'forgotten' !== json.stamp ) {
						next();
						return;
					}
					if ( json.stamp !== stamp ) {
						reloadWhenIdle( every );
						return;
					}
					working = json.working;
					next();
				} )
				.catch( next );
		};
		next();
		document.addEventListener( 'visibilitychange', function () {
			if ( 'visible' === document.visibilityState && Date.now() - asked >= 2000 ) {
				if ( null !== timer ) {
					window.clearTimeout( timer );
					timer = null;
				}
				rounds = 0;
				check();
			}
		} );
	}

	function startFollowing() {
		var follow = document.querySelector( '.laminarflow [data-laminarflow-follow]' );
		if ( follow ) {
			followLaminarFlow( follow );
		}
	}

	// LaminarFlow's part, loaded once the page shows. An empty answer: there is no connection, the page says so.
	var part = document.querySelector( '.laminarflow [data-laminarflow-part]' );
	if ( part ) {
		ask( { part: '1' } )
			.then( function ( response ) {
				return response.text();
			} )
			.then( function ( html ) {
				if ( '' === html.trim() ) {
					window.location.reload();
					return;
				}
				var holder = document.createElement( 'div' );
				holder.innerHTML = html;
				var loaded = holder.querySelector( '.laminarflow-part' );
				if ( ! loaded ) {
					throw new Error( 'part' );
				}
				part.replaceWith( loaded );
				watchCanvases( loaded );
				startFollowing();
			} )
			.catch( function () {
				var note = part.querySelector( '[data-laminarflow-part-note]' );
				if ( note ) {
					note.textContent = config.unread;
				}
			} );
	} else {
		startFollowing();
	}

	// A check-up under way when the page opens: it continues by itself.
	var running = document.querySelector( '.laminarflow [data-laminarflow-run]' );
	if ( running ) {
		var form = running.closest( '.laminarflow-node' ).querySelector( '[data-laminarflow-checkup]' );
		if ( form ) {
			runCheckup( form, false );
		}
	}
} )();
