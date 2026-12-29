/**
 * Agent Access Admin JavaScript
 */

/* eslint-disable no-alert -- the admin screens report errors and confirm destructive actions with native dialogs. */

/** The JSON envelope of wp_send_json_success() / wp_send_json_error(). */
interface AjaxResponse {
	success?: boolean;
	data?: unknown;
}

/** Scope flags sent as `key=value` when set. */
type ScopeFlagKey =
	| 'scope_shared_patterns'
	| 'scope_list_users'
	| 'scope_assign_authors'
	| 'scope_read_only'
	| 'scope_seo_only'
	| 'scope_full'
	| 'scope_all_custom'
	| 'scope_custom_routes';

type ScopeData = Partial< Record< ScopeFlagKey, string > > & {
	/** `[ field name, '1' | '0' ]` pairs for the WooCommerce read toggles. */
	woo_reads: Array< [ string, string ] >;
	scope_types: string[];
};

/** The open help popover. */
interface ActiveHelp {
	wrapper: Element;
	button: HTMLElement;
	panel: HTMLElement;
	pinned: boolean;
}

type TextControl = HTMLInputElement | HTMLTextAreaElement;

const SCOPE_FLAG_KEYS: ScopeFlagKey[] = [
	'scope_shared_patterns',
	'scope_list_users',
	'scope_assign_authors',
	'scope_read_only',
	'scope_seo_only',
	'scope_full',
	'scope_all_custom',
	'scope_custom_routes',
];

const CONNECTION_PROMPT =
	'Privately save these WordPress Application Password credentials for the specified site. Use HTTPS HTTP Basic Auth. First GET current_user_url and connection_info_url; report identity, scopes and blockers without exposing secrets. Make no writes until I request them. If your client cannot make authenticated HTTP requests, explain which connector or tool is missing:\n';

document.addEventListener( 'DOMContentLoaded', function () {
	initCreateButton();
	initCopyButtons();
	initRevokeButton();
	initAdminCreateButtons();
	initAdminRevokeButtons();
	initAdminUpdateButtons();
	initScopeReadOnlyToggles();
	initHelpTooltips();
} );

function uiText( key: string, fallback: string ): string {
	return agentAccess.ui_text?.[ key ] || fallback;
}
function uiCount( template: string, values: number[] ): string {
	let next = 0;
	return template.replace( /%(?:(\d+)\$)?d/g, function ( _match: string, position?: string ) {
		return String( values[ position ? Number( position ) - 1 : next++ ] );
	} );
}
function setLiveText( node: Element | null, text: string ) {
	if ( node && node.textContent !== text ) {
		node.textContent = text;
	}
}

/** `Element.closest()` for an event target that may not be an element. */
function closestTo( target: EventTarget | null, selector: string ): Element | null {
	return target instanceof Element ? target.closest( selector ) : null;
}
function asNode( target: EventTarget | null ): Node | null {
	return target instanceof Node ? target : null;
}

/** The message of a failed AJAX response, or a generic one. */
function errorText( response: AjaxResponse ): string {
	return String( response.data || 'An error occurred.' );
}

/** Small contextual popovers: hover/focus to read, click/touch to pin, Escape to dismiss. */
function initHelpTooltips() {
	let active: ActiveHelp | null = null;
	let closeTimer: ReturnType< typeof setTimeout > | null = null;
	function cancelClose() {
		if ( closeTimer ) {
			clearTimeout( closeTimer );
			closeTimer = null;
		}
	}
	function scheduleClose() {
		cancelClose();
		closeTimer = setTimeout( function () {
			if (
				active &&
				! active.pinned &&
				! active.wrapper.matches( ':hover' ) &&
				! active.wrapper.contains( active.wrapper.ownerDocument.activeElement )
			) {
				close();
			}
		}, 250 );
	}
	function close() {
		cancelClose();
		if ( ! active ) {
			return;
		}
		active.panel.hidden = true;
		active.button.setAttribute( 'aria-expanded', 'false' );
		active = null;
	}
	function position() {
		if ( ! active ) {
			return;
		}
		const rect = active.button.getBoundingClientRect();
		const box = active.panel.getBoundingClientRect();
		const left = Math.max( 16, Math.min( rect.left, window.innerWidth - box.width - 16 ) );
		let top = rect.bottom + 8;
		if ( top + box.height > window.innerHeight - 16 ) {
			top = rect.top - box.height - 8;
		}
		active.panel.style.left = left + 'px';
		active.panel.style.top = Math.max( 16, top ) + 'px';
	}
	function open( wrapper: Element | null, pinned: boolean ) {
		if ( ! wrapper ) {
			return;
		}
		cancelClose();
		if ( active && active.wrapper === wrapper ) {
			active.pinned = active.pinned || pinned;
			return;
		}
		close();
		const button = wrapper.querySelector< HTMLElement >( '.agent-access-help-toggle' );
		const panel = wrapper.querySelector< HTMLElement >( '.agent-access-help-content' );
		if ( ! button || ! panel ) {
			return;
		}
		active = { wrapper, button, panel, pinned };
		panel.hidden = false;
		button.setAttribute( 'aria-expanded', 'true' );
		position();
	}
	document.addEventListener( 'click', function ( event ) {
		const button = closestTo( event.target, '.agent-access-help-toggle' );
		if ( button ) {
			const wrapper = button.closest( '.agent-access-help' );
			if ( active && active.wrapper === wrapper && active.pinned ) {
				close();
			} else {
				open( wrapper, true );
			}
		} else if ( active && ! active.wrapper.contains( asNode( event.target ) ) ) {
			close();
		}
	} );
	document.addEventListener( 'pointerover', function ( event ) {
		const wrapper = closestTo( event.target, '.agent-access-help' );
		if (
			wrapper &&
			! wrapper.contains( asNode( event.relatedTarget ) ) &&
			event.pointerType !== 'touch' &&
			window.matchMedia( '(hover: hover)' ).matches
		) {
			open( wrapper, false );
		}
	} );
	document.addEventListener( 'pointerout', function ( event ) {
		if (
			active &&
			active.wrapper.contains( asNode( event.target ) ) &&
			! active.wrapper.contains( asNode( event.relatedTarget ) ) &&
			! active.pinned &&
			! active.wrapper.contains( active.wrapper.ownerDocument.activeElement )
		) {
			scheduleClose();
		}
	} );
	document.addEventListener( 'focusin', function ( event ) {
		const button = closestTo( event.target, '.agent-access-help-toggle' );
		if ( button ) {
			open( button.closest( '.agent-access-help' ), false );
		}
	} );
	document.addEventListener( 'focusout', function () {
		Promise.resolve().then( function () {
			if ( active && ! active.wrapper.contains( active.wrapper.ownerDocument.activeElement ) ) {
				active.pinned = false;
				scheduleClose();
			}
		} );
	} );
	document.addEventListener( 'keydown', function ( event ) {
		if ( event.key === 'Escape' && active ) {
			close();
			event.preventDefault();
		}
	} );
	window.addEventListener( 'resize', position );
	window.addEventListener( 'scroll', position, true );
}

/** Keep specific grants intact while read-only, full or all-custom is selected. */
function initScopeReadOnlyToggles() {
	function sync( checklist: Element ) {
		const readOnly = checklist.querySelector< HTMLInputElement >( '.agent-access-scope-read-only' );
		const full = checklist.querySelector< HTMLInputElement >( '.agent-access-scope-full' );
		const allCustom = checklist.querySelector< HTMLInputElement >( '.agent-access-scope-all-custom' );
		const allCustomOn = !! ( allCustom && allCustom.checked );
		const readMode = !! ( readOnly && readOnly.checked );
		const seo = checklist.querySelector< HTMLInputElement >( '.agent-access-scope-seo-only' );
		const seoMode = !! ( seo && seo.checked );
		if ( seo ) {
			seo.disabled = readMode;
		}
		const authors = checklist.querySelector< HTMLInputElement >( '.agent-access-scope-authors' );
		if ( authors ) {
			authors.disabled = readMode || seoMode;
		}
		const fullMode = ! seoMode && !! ( full && full.checked );
		const inactive = readMode || seoMode || fullMode;
		if ( full ) {
			full.disabled = readMode || seoMode;
		}
		if ( allCustom ) {
			allCustom.disabled = inactive;
		}
		checklist.querySelectorAll< TextControl >( '.agent-access-scope-type, .agent-access-scope-custom-routes' ).forEach( function ( control ) {
			const custom = !! control.closest( '.agent-access-custom-options' );
			control.disabled = inactive || ( custom && allCustomOn );
		} );
		const list = checklist.querySelector( '.agent-access-integration-list' );
		const selected = list ? list.querySelectorAll( '.agent-access-scope-type:checked' ).length : 0;
		const total = list ? list.querySelectorAll( '.agent-access-scope-type' ).length : 0;
		if ( list ) {
			list.classList.toggle( 'is-inactive', inactive || allCustomOn );
		}
		const count = checklist.querySelector( '.agent-access-integration-count' );
		let countText: string;
		if ( readMode || seoMode ) {
			countText = uiText( 'integrations_disabled', 'Integration writes disabled.' );
		} else if ( fullMode ) {
			countText = uiText( 'integrations_full', 'All detected integrations allowed by full access.' );
		} else if ( allCustomOn ) {
			countText = uiText( 'integrations_all', 'All detected integrations allowed.' );
		} else {
			countText = uiCount( uiText( 'integrations_selected', '%1$d of %2$d selected' ), [ selected, total ] );
		}
		setLiveText( count, countText );
		const summary = checklist.querySelector( '.agent-access-scope-summary' );
		const routes = checklist.querySelector< TextControl >( '.agent-access-scope-custom-routes' );
		const hasSelection =
			!! checklist.querySelector( '.agent-access-scope-type:checked:not(:disabled)' ) || allCustomOn || !! ( routes && routes.value.trim() );
		let summaryText: string;
		if ( readMode ) {
			summaryText = uiText( 'read_only', 'Read only — writes disabled.' );
		} else if ( seoMode ) {
			summaryText = uiText( 'seo_only', 'Yoast SEO only — all authors; no content edits or publishing.' );
		} else if ( fullMode ) {
			summaryText = uiText( 'full', 'Full write access — within this user’s permissions.' );
		} else if ( hasSelection ) {
			summaryText = uiText( 'selected', 'Selected access — writes limited to the selections below.' );
		} else {
			summaryText = uiText( 'empty', 'No selections — writes disabled.' );
		}
		setLiveText( summary, summaryText );
	}
	document.querySelectorAll( '.agent-access-scope-checklist' ).forEach( sync );
	[ 'change', 'input' ].forEach( function ( name ) {
		document.addEventListener( name, function ( event ) {
			const checklist = closestTo( event.target, '.agent-access-scope-checklist' );
			if ( checklist ) {
				sync( checklist );
			}
		} );
	} );
}

/** Collect only effective controls; disabled fieldsets must not submit grants. */
function collectScopeFromChecklist( container: Element | null | undefined ): ScopeData {
	const data: ScopeData = {
		scope_list_users: '',
		woo_reads: [],
		scope_assign_authors: '',
		scope_read_only: '',
		scope_seo_only: '',
		scope_full: '',
		scope_all_custom: '',
		scope_types: [],
		scope_custom_routes: '',
	};
	if ( ! container ) {
		return data;
	}
	const listUsers = container.querySelector< HTMLInputElement >( '.agent-access-scope-list-users' );
	if ( listUsers ) {
		data.scope_list_users = listUsers.checked ? '1' : '0';
	}
	const shared = container.querySelector< HTMLInputElement >( '.agent-access-shared-patterns' );
	if ( shared ) {
		data.scope_shared_patterns = shared.checked ? '1' : '0';
	}
	container.querySelectorAll< HTMLInputElement >( '.agent-access-woo-read' ).forEach( function ( cb ) {
		data.woo_reads.push( [ cb.name, cb.checked ? '1' : '0' ] );
	} );
	if ( container.querySelector( '.agent-access-scope-read-only:checked' ) ) {
		data.scope_read_only = '1';
		return data;
	}
	if ( container.querySelector( '.agent-access-scope-seo-only:checked' ) ) {
		data.scope_seo_only = '1';
		return data;
	}
	if ( container.querySelector( '.agent-access-scope-authors:checked:not(:disabled)' ) ) {
		data.scope_assign_authors = '1';
	}
	if ( container.querySelector( '.agent-access-scope-full:checked' ) ) {
		data.scope_full = '1';
		return data;
	}
	const allCustom = container.querySelector( '.agent-access-scope-all-custom:checked' );
	data.scope_all_custom = allCustom ? '1' : '';
	container.querySelectorAll< HTMLInputElement >( '.agent-access-scope-type:checked:not(:disabled)' ).forEach( function ( cb ) {
		data.scope_types.push( cb.value );
	} );
	const custom = container.querySelector< TextControl >( '.agent-access-scope-custom-routes:not(:disabled)' );
	data.scope_custom_routes = custom ? custom.value : '';
	return data;
}

function encodeScopeParams( data: ScopeData ): string {
	const parts: string[] = [];
	data.woo_reads.forEach( function ( field ) {
		parts.push( encodeURIComponent( field[ 0 ] ) + '=' + field[ 1 ] );
	} );
	SCOPE_FLAG_KEYS.forEach( function ( key ) {
		const value = data[ key ];
		if ( value ) {
			parts.push( key + '=' + encodeURIComponent( value ) );
		}
	} );
	data.scope_types.forEach( function ( type ) {
		parts.push( 'scope_types%5B%5D=' + encodeURIComponent( type ) );
	} );
	return parts.join( '&' );
}

/** Optional field is omitted for older forms and unauthorized actors. */
function encodeSiteManagement( container: Element | null | undefined ): string {
	const control = container ? container.querySelector< HTMLInputElement >( '.agent-access-site-management' ) : null;
	const css = container ? container.querySelector< HTMLInputElement >( '.agent-access-custom-css' ) : null;
	return (
		( control ? '&site_management=' + ( control.checked ? '1' : '0' ) : '' ) + ( css ? '&agent_custom_css=' + ( css.checked ? '1' : '0' ) : '' )
	);
}

/** Parse an AJAX response body, or return null when it is not JSON. */
function parseResponse( xhr: XMLHttpRequest ): AjaxResponse | null {
	try {
		return JSON.parse( xhr.responseText );
	} catch ( e ) {
		return null;
	}
}

/**
 * Create connection via AJAX.
 */
function initCreateButton() {
	const btn = document.getElementById( 'agent-access-create-btn' );
	if ( ! ( btn instanceof HTMLButtonElement ) ) {
		return;
	}

	btn.addEventListener( 'click', function () {
		btn.disabled = true;
		btn.textContent = agentAccess.creating_text;

		const xhr = new XMLHttpRequest();
		xhr.open( 'POST', agentAccess.ajax_url, true );
		xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );

		xhr.onload = function () {
			const response = parseResponse( xhr );
			if ( ! response ) {
				alert( 'Unexpected error. Please reload the page.' );
				btn.disabled = false;
				btn.textContent = 'Connect Agent';
				return;
			}

			if ( response.success ) {
				renderCreatedState( response.data );
			} else {
				alert( errorText( response ) );
				btn.disabled = false;
				btn.textContent = 'Connect Agent';
			}
		};

		xhr.onerror = function () {
			alert( 'Network error. Please try again.' );
			btn.disabled = false;
			btn.textContent = 'Connect Agent';
		};

		const card = document.getElementById( 'agent-access-card' );
		const checklist = card ? card.querySelector( '.agent-access-scope-checklist' ) : null;
		const scopeData = collectScopeFromChecklist( checklist );
		const rlEl = document.getElementById( 'agent-access-rate-limit' );
		const rl = rlEl instanceof HTMLSelectElement ? rlEl.value : 'standard';
		const cpEl = document.getElementById( 'agent-access-content-policy' );
		const cp = cpEl instanceof HTMLSelectElement ? cpEl.value : 'standard';
		xhr.send(
			'action=agent_access_create' +
				'&nonce=' +
				encodeURIComponent( agentAccess.create_nonce ) +
				'&' +
				encodeScopeParams( scopeData ) +
				'&rate_limit=' +
				encodeURIComponent( rl ) +
				'&content_policy=' +
				encodeURIComponent( cp )
		);
	} );
}

/**
 * Replace the card with the created state (password + JSON).
 */
function renderCreatedState( info: unknown ) {
	const card = document.getElementById( 'agent-access-card' );
	if ( ! card ) {
		return;
	}

	const prompt = CONNECTION_PROMPT + JSON.stringify( info, null, 4 );

	card.innerHTML =
		'<p><span class="agent-access-success-icon" aria-hidden="true">&#10003;</span> <strong>Connection Created!</strong></p>' +
		'<div class="agent-access-warning-box">' +
		'<strong>Important:</strong> This password will only be shown once. Copy the message below and send it to your AI agent.' +
		'</div>' +
		'<div class="agent-access-json-block">' +
		'<pre class="agent-access-json" id="agent-access-json">' +
		escapeHtml( prompt ) +
		'</pre>' +
		'<button type="button" class="button agent-access-copy-btn" data-target="agent-access-json">' +
		agentAccess.copy_text +
		'</button>' +
		'</div>' +
		'<p class="agent-access-next-step">Paste this into your Agent Access chat (Telegram, WhatsApp, etc.) and your agent will handle the rest.</p>';

	// Re-bind copy button.
	initCopyButtons();
}

/**
 * Escape HTML entities.
 */
function escapeHtml( str: string ): string {
	const div = document.createElement( 'div' );
	div.appendChild( document.createTextNode( str ) );
	return div.innerHTML;
}

/**
 * Copy-to-clipboard buttons.
 */
function initCopyButtons() {
	document.querySelectorAll< HTMLElement >( '.agent-access-copy-btn' ).forEach( function ( btn ) {
		// Remove old listeners by cloning.
		const newBtn = btn.cloneNode( true ) as HTMLElement;
		btn.parentNode?.replaceChild( newBtn, btn );

		newBtn.addEventListener( 'click', function () {
			const targetId = newBtn.getAttribute( 'data-target' );
			const target = targetId ? document.getElementById( targetId ) : null;

			if ( ! target ) {
				return;
			}

			const text = target.textContent ?? '';

			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( text ).then( function () {
					showCopied( newBtn );
				} );
			} else {
				const textarea = document.createElement( 'textarea' );
				textarea.value = text;
				textarea.style.position = 'fixed';
				textarea.style.opacity = '0';
				document.body.appendChild( textarea );
				textarea.select();
				document.execCommand( 'copy' );
				document.body.removeChild( textarea );
				showCopied( newBtn );
			}
		} );
	} );
}

/**
 * Show "Copied!" feedback on a button.
 */
function showCopied( btn: HTMLElement ) {
	const original = btn.textContent;
	btn.textContent = agentAccess.copied_text;
	btn.classList.add( 'agent-access-copy-btn--copied' );

	setTimeout( function () {
		btn.textContent = original;
		btn.classList.remove( 'agent-access-copy-btn--copied' );
	}, 2000 );
}

/**
 * Admin: generate Agent Access credentials on behalf of another user.
 */
function initAdminCreateButtons() {
	document.querySelectorAll< HTMLButtonElement >( '.agent-access-admin-create-btn' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			const userId = btn.getAttribute( 'data-user-id' ) ?? '';
			const displayName = btn.getAttribute( 'data-display-name' ) || 'this user';

			btn.disabled = true;
			btn.textContent = agentAccess.creating_text;

			const xhr = new XMLHttpRequest();
			xhr.open( 'POST', agentAccess.ajax_url, true );
			xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );

			xhr.onload = function () {
				const response = parseResponse( xhr );
				if ( ! response ) {
					alert( 'Unexpected error. Please reload the page.' );
					btn.disabled = false;
					btn.textContent = 'Connect agent for ' + displayName;
					return;
				}

				if ( response.success ) {
					renderAdminCreatedState( userId, displayName, response.data );
				} else {
					alert( errorText( response ) );
					btn.disabled = false;
					btn.textContent = 'Connect agent for ' + displayName;
				}
			};

			xhr.onerror = function () {
				alert( 'Network error. Please try again.' );
				btn.disabled = false;
				btn.textContent = 'Connect agent for ' + displayName;
			};

			const adminCard = document.getElementById( 'agent-access-admin-card' );
			const checklist = adminCard ? adminCard.querySelector( '.agent-access-scope-checklist' ) : null;
			const scopeData = collectScopeFromChecklist( checklist );
			const rlEl = document.querySelector< HTMLSelectElement >( '#agent-access-admin-card select[name="rate_limit"]' );
			const rl = rlEl ? rlEl.value : 'standard';
			const cpEl = document.querySelector< HTMLSelectElement >( '#agent-access-admin-card select[name="content_policy"]' );
			const cp = cpEl ? cpEl.value : 'standard';
			xhr.send(
				'action=agent_access_admin_create' +
					'&nonce=' +
					encodeURIComponent( agentAccess.admin_create_nonce ) +
					'&user_id=' +
					encodeURIComponent( userId ) +
					'&' +
					encodeScopeParams( scopeData ) +
					encodeSiteManagement( adminCard ) +
					'&rate_limit=' +
					encodeURIComponent( rl ) +
					'&content_policy=' +
					encodeURIComponent( cp )
			);
		} );
	} );
}

/**
 * Replace the admin card with the created-state credential display.
 */
function renderAdminCreatedState( userId: string, displayName: string, info: unknown ) {
	const card = document.getElementById( 'agent-access-admin-card' );
	if ( ! card ) {
		return;
	}

	const prompt = CONNECTION_PROMPT + JSON.stringify( info, null, 4 );
	const uniqueId = 'agent-access-admin-json-' + userId;

	card.innerHTML =
		'<p><span class="agent-access-success-icon" aria-hidden="true">&#10003;</span> <strong>Agent Access credentials generated for ' +
		escapeHtml( displayName ) +
		'!</strong></p>' +
		'<div class="agent-access-warning-box">' +
		'<strong>Important:</strong> This password will only be shown once. Copy and share these credentials with ' +
		escapeHtml( displayName ) +
		' or their agent.' +
		'</div>' +
		'<div class="agent-access-json-block">' +
		'<pre class="agent-access-json" id="' +
		uniqueId +
		'">' +
		escapeHtml( prompt ) +
		'</pre>' +
		'<button type="button" class="button agent-access-copy-btn" data-target="' +
		uniqueId +
		'">' +
		agentAccess.copy_text +
		'</button>' +
		'</div>';

	initCopyButtons();
}

/**
 * Admin: save scope/policy/rate-limit for an already-connected agent.
 */
function initAdminUpdateButtons() {
	document.querySelectorAll< HTMLButtonElement >( '.agent-access-admin-update-btn' ).forEach( function ( btn ) {
		const userId = btn.getAttribute( 'data-user-id' ) ?? '';
		const section = btn.closest( '.agent-access-settings-section' ) || btn.closest( 'td' )?.closest( 'table' )?.closest( 'div' );
		const statusEl = document.querySelector< HTMLElement >( '.agent-access-admin-update-status[data-user-id="' + userId + '"]' );
		let revision = 0;
		if ( statusEl ) {
			statusEl.setAttribute( 'role', 'status' );
			statusEl.setAttribute( 'aria-live', 'polite' );
			statusEl.setAttribute( 'aria-atomic', 'true' );
		}
		function status( text: string, state: string ) {
			if ( ! statusEl ) {
				return;
			}
			setLiveText( statusEl, text );
			statusEl.dataset.state = state;
		}
		function changed( event: Event ) {
			if ( ! ( event.target instanceof Element ) || ! event.target.matches( 'input, select, textarea' ) ) {
				return;
			}
			revision++;
			status( uiText( 'unsaved', 'Unsaved changes' ), 'dirty' );
		}
		if ( section ) {
			section.addEventListener( 'input', changed );
			section.addEventListener( 'change', changed );
		}
		btn.addEventListener( 'click', function () {
			const checklist = section ? section.querySelector( '.agent-access-admin-update-scope' ) : null;
			const scopeData = collectScopeFromChecklist( checklist );
			const rlEl = section ? section.querySelector< HTMLSelectElement >( '.agent-access-admin-update-rate-limit' ) : null;
			const cpEl = section ? section.querySelector< HTMLSelectElement >( '.agent-access-admin-update-content-policy' ) : null;
			const savedRevision = revision;
			btn.disabled = true;
			btn.textContent = uiText( 'saving', 'Saving…' );
			status( uiText( 'saving', 'Saving…' ), 'saving' );
			function ready() {
				btn.disabled = false;
				btn.textContent = uiText( 'save_settings', 'Save settings' );
			}
			const xhr = new XMLHttpRequest();
			xhr.open( 'POST', agentAccess.ajax_url, true );
			xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
			xhr.onload = function () {
				ready();
				const response = parseResponse( xhr );
				if ( ! response ) {
					status( uiText( 'unexpected_response', 'Unexpected response. Settings were not confirmed saved.' ), 'error' );
					return;
				}
				if ( response.success ) {
					status(
						revision === savedRevision ? uiText( 'saved', 'Settings saved.' ) : uiText( 'unsaved_remaining', 'Unsaved changes remain.' ),
						revision === savedRevision ? 'saved' : 'dirty'
					);
				} else {
					status( typeof response.data === 'string' ? response.data : uiText( 'error_saving', 'Error saving settings.' ), 'error' );
				}
			};
			xhr.onerror = function () {
				ready();
				status( uiText( 'network_error', 'Network error. Please try again.' ), 'error' );
			};
			xhr.send(
				'action=agent_access_admin_update' +
					'&nonce=' +
					encodeURIComponent( agentAccess.admin_update_nonce ) +
					'&user_id=' +
					encodeURIComponent( userId ) +
					'&' +
					encodeScopeParams( scopeData ) +
					encodeSiteManagement( section ) +
					'&rate_limit=' +
					encodeURIComponent( rlEl ? rlEl.value : 'standard' ) +
					'&content_policy=' +
					encodeURIComponent( cpEl ? cpEl.value : 'standard' )
			);
		} );
	} );
}

/**
 * POST an action whose success reloads the page; on failure, alert and reset the button label.
 *
 * @param btn       The button that started the request.
 * @param body      The urlencoded request body.
 * @param resetText The button label to restore on failure.
 */
function postAndReload( btn: HTMLButtonElement, body: string, resetText: string ) {
	const xhr = new XMLHttpRequest();
	xhr.open( 'POST', agentAccess.ajax_url, true );
	xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );

	xhr.onload = function () {
		const response = parseResponse( xhr );
		if ( ! response ) {
			alert( 'Unexpected error. Please reload the page.' );
			btn.disabled = false;
			btn.textContent = resetText;
			return;
		}

		if ( response.success ) {
			window.location.reload();
		} else {
			alert( errorText( response ) );
			btn.disabled = false;
			btn.textContent = resetText;
		}
	};

	xhr.onerror = function () {
		alert( 'Network error. Please try again.' );
		btn.disabled = false;
		btn.textContent = resetText;
	};

	xhr.send( body );
}

/**
 * Admin: revoke another user's agent connection.
 */
function initAdminRevokeButtons() {
	document.querySelectorAll< HTMLButtonElement >( '.agent-access-admin-revoke-btn' ).forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			if ( ! confirm( agentAccess.confirm_admin_msg ) ) {
				return;
			}

			const userId = btn.getAttribute( 'data-user-id' ) ?? '';
			btn.disabled = true;
			btn.textContent = agentAccess.revoking_text;

			postAndReload(
				btn,
				'action=agent_access_admin_revoke' +
					'&nonce=' +
					encodeURIComponent( agentAccess.admin_revoke_nonce ) +
					'&user_id=' +
					encodeURIComponent( userId ),
				'Revoke Connection'
			);
		} );
	} );
}

/**
 * Revoke button with confirmation and AJAX.
 */
function initRevokeButton() {
	const btn = document.getElementById( 'agent-access-revoke-btn' );
	if ( ! ( btn instanceof HTMLButtonElement ) ) {
		return;
	}

	btn.addEventListener( 'click', function () {
		if ( ! confirm( agentAccess.confirm_msg ) ) {
			return;
		}

		btn.disabled = true;
		btn.textContent = agentAccess.revoking_text;

		postAndReload( btn, 'action=agent_access_revoke&nonce=' + encodeURIComponent( agentAccess.revoke_nonce ), 'Revoke Connection' );
	} );
}

// ── Approval queue: approve / reject buttons ───────────────────────
document.querySelectorAll< HTMLButtonElement >( '.agent-access-approve-btn, .agent-access-reject-btn' ).forEach( function ( btn ) {
	btn.addEventListener( 'click', function () {
		const isApprove = btn.classList.contains( 'agent-access-approve-btn' );
		const action = isApprove ? 'agent_access_approve' : 'agent_access_reject';
		const userId = btn.getAttribute( 'data-user-id' ) ?? '';
		const uuid = btn.getAttribute( 'data-uuid' ) ?? '';
		const nonce = btn.getAttribute( 'data-nonce' ) ?? '';

		btn.disabled = true;
		btn.textContent = isApprove ? 'Approving…' : 'Rejecting…';

		postAndReload(
			btn,
			'action=' +
				action +
				'&user_id=' +
				encodeURIComponent( userId ) +
				'&uuid=' +
				encodeURIComponent( uuid ) +
				'&nonce=' +
				encodeURIComponent( nonce ),
			isApprove ? 'Approve' : 'Reject'
		);
	} );
} );

/** Whether a restore response carries the restored post's edit link. */
function hasEditUrl( data: unknown ): data is { edit_url: string } {
	return typeof data === 'object' && data !== null && 'edit_url' in data && typeof data.edit_url === 'string' && data.edit_url !== '';
}

// ── Rollback: restore buttons ─────────────────────────────
document.querySelectorAll< HTMLButtonElement >( '.agent-access-restore-btn' ).forEach( function ( btn ) {
	btn.addEventListener( 'click', function () {
		const snapshotId = btn.getAttribute( 'data-snapshot-id' ) ?? '';
		const nonce = btn.getAttribute( 'data-nonce' ) ?? '';
		const postTitle = btn.getAttribute( 'data-post-title' );

		if ( ! confirm( 'Restore "' + postTitle + '" to its state before the agent edit? This cannot be undone.' ) ) {
			return;
		}

		btn.disabled = true;
		btn.textContent = 'Restoring…';

		const xhr = new XMLHttpRequest();
		xhr.open( 'POST', agentAccess.ajax_url );
		xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );

		xhr.onload = function () {
			const response = parseResponse( xhr );
			if ( ! response ) {
				alert( 'Unexpected error. Please reload the page.' );
				btn.disabled = false;
				btn.textContent = '\u21a9 Restore';
				return;
			}
			if ( response.success ) {
				btn.textContent = '\u2713 Restored';
				btn.style.color = '#4CAF50';
				if ( hasEditUrl( response.data ) ) {
					const link = document.createElement( 'a' );
					link.href = response.data.edit_url;
					link.textContent = ' View post';
					link.target = '_blank';
					btn.parentNode?.appendChild( link );
				}
			} else {
				alert( errorText( response ) );
				btn.disabled = false;
				btn.textContent = '\u21a9 Restore';
			}
		};

		xhr.onerror = function () {
			alert( 'Network error. Please try again.' );
			btn.disabled = false;
			btn.textContent = '\u21a9 Restore';
		};

		xhr.send( 'action=agent_access_restore' + '&snapshot_id=' + encodeURIComponent( snapshotId ) + '&nonce=' + encodeURIComponent( nonce ) );
	} );
} );

export {};
