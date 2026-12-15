// R1 + R2 probe. Run on Tools → Debug Log Manager through the browser tool
// (javascript_exec). Returns { checks, data } for x-record (label r01-r02-main-page).
// Only version-neutral shapes are recorded: digits become N, counts become booleans.
(async () => {
	const checks = [];
	const data = {};
	const ok = ( label, pass, detail ) => checks.push( pass ? { label, pass: true } : { label, pass: false, detail: String( detail === undefined ? '' : detail ) } );
	const shape = ( s ) => ( s || '' ).replace( /\s+/g, ' ' ).trim().replace( /[0-9a-f]{32}/g, 'HEX32' ).replace( /\d+/g, 'N' ).replace( /N(?:[,.]N)+/g, 'N' );
	const text = ( sel ) => { const el = document.querySelector( sel ); return el ? el.innerText : null; };
	const $ = window.jQuery;

	const ids = [ 'dlm-header', 'debug-log-status', 'debug-log-checkbox', 'debug-autorefresh-status', 'debug-autorefresh-checkbox', 'debug-log', 'errorTypeFilter', 'dlm-log-clear', 'dlm-log-file-size', 'dlm-log-file-location-section', 'dlm-extra-settings', 'js-error-logging-checkbox', 'script-debug-mod-checkbox', 'process-non-utc-timezones-checkbox', 'dlm-disable-wp-file-editor-section', 'dlm-disable-wp-file-editor' ];
	data.elements = Object.fromEntries( ids.map( ( id ) => [ id, !! document.getElementById( id ) ] ) );
	data.switches = Object.fromEntries( [ 'debug-log-switcher', 'debug-autorefresh-switcher', 'js-error-logging-switcher', 'script-debug-mod-switcher' ].map( ( c ) => {
		const el = document.querySelector( '.' + c );
		return [ c, el ? el.getAttribute( 'data-status' ) : null ];
	} ) );
	data.status_text = shape( text( '#debug-log-status' ) );
	data.autorefresh_text = shape( text( '#debug-autorefresh-status' ) );
	data.file_size_text = shape( text( '#dlm-log-file-size' ) );
	const location = text( '#dlm-log-file-location-section' ) || '';
	data.location_shows_full_server_path = location.includes( '/home/' );
	data.location_text = shape( location.replace( /\S*\/wp-content\//, '…/wp-content/' ) );
	data.wpconfig_status = shape( ( document.querySelector( '.dlm-wpconfig-status' ) || {} ).textContent );
	data.footer_left = shape( text( '#footer-left' ) );
	data.footer_right = shape( text( '#footer-upgrade' ) );
	data.visible_admin_notices = [ ...document.querySelectorAll( '#wpbody-content .notice, #wpbody-content .updated, #wpbody-content .error' ) ].filter( ( n ) => n.offsetParent !== null ).length;
	ok( 'Header rendered', data.elements[ 'dlm-header' ] );
	ok( 'Entries table rendered', data.elements[ 'debug-log' ] );
	ok( 'No admin notices on the DLM page', 0 === data.visible_admin_notices, data.visible_admin_notices );

	// DataTables.
	const t = $( '#debug-log' ).DataTable();
	const total = t.rows().count();
	data.has_rows = total > 0;
	data.page_length = t.page.len();
	data.order = JSON.stringify( t.order() );
	data.info_shape = shape( text( '#debug-log_info' ) );
	data.headers = [ ...document.querySelectorAll( '#debug-log thead th' ) ].map( ( th ) => th.innerText.trim() );
	ok( 'Table has rows', total > 0, total );
	ok( 'Page length is 10', 10 === data.page_length, data.page_length );

	if ( total > 10 ) {
		t.page( 'next' ).draw( 'page' );
		ok( 'Pagination moves to page 2', 1 === t.page.info().page );
		t.page( 'first' ).draw( 'page' );
	}

	const first = t.row( 0, { order: 'applied' } ).data() || [];
	data.first_row_last_occurrence_shape = shape( $( '<div>' ).html( first[ 3 ] || '' ).text() );

	// Search box.
	t.search( 'PHP' ).draw();
	const searched = t.rows( { search: 'applied' } ).count();
	ok( 'Search narrows the table', searched <= total );
	t.search( '' ).draw();
	ok( 'Clearing search restores all rows', t.rows( { search: 'applied' } ).count() === total );

	// Type filter. 2.5.x has a <select> (one type or all); 2.6.0 has a checkbox
	// panel. Both record the same shape: '' (all) plus one entry per type label.
	const filterEl = document.getElementById( 'errorTypeFilter' );
	const select = filterEl && 'SELECT' === filterEl.tagName ? filterEl : null;
	const boxes = filterEl && ! select ? [ ...filterEl.querySelectorAll( 'input[type="checkbox"]' ) ] : [];
	data.type_filter_options = select ? [ ...select.options ].map( ( o ) => o.value ) : ( filterEl ? [ '' ].concat( boxes.map( ( b ) => b.getAttribute( 'data-label' ) ) ) : null );
	data.type_filter_in_search_bar = !! ( filterEl && filterEl.closest( '.dataTables_filter' ) );
	const filterResults = {};
	if ( boxes.length ) {
		const typeOf = ( r ) => $( '<div>' ).html( r[ 1 ] ).text().trim();
		for ( const box of boxes ) {
			const label = box.getAttribute( 'data-label' );
			$( box ).closest( '.dlm-type-filter-item' ).find( '.dlm-type-filter-only' ).trigger( 'click' );
			const rows = t.rows( { search: 'applied' } ).data().toArray();
			const allMatch = rows.every( ( r ) => typeOf( r ) === label );
			filterResults[ label ] = allMatch;
			ok( 'Type filter "' + label + '" shows only that type', allMatch );
		}
		$( filterEl ).find( '.dlm-type-filter-all' ).trigger( 'click' );
		filterResults[ '(all)' ] = t.rows( { search: 'applied' } ).count() === total;
		ok( 'Type filter "All" shows only that type', filterResults[ '(all)' ] );
		// 2.6.0 only: hide two types, the rest stay visible.
		const hide = boxes.filter( ( b ) => [ 'notice', 'deprecated' ].includes( b.value ) );
		$( hide ).prop( 'checked', false ).trigger( 'change' );
		const hiddenLabels = hide.map( ( b ) => b.getAttribute( 'data-label' ) );
		const expected = t.rows().data().toArray().filter( ( r ) => ! hiddenLabels.includes( typeOf( r ) ) ).length;
		ok( 'Type filter hides Notice + Deprecated and keeps the rest', t.rows( { search: 'applied' } ).count() === expected );
		$( filterEl ).find( '.dlm-type-filter-all' ).trigger( 'click' );
		ok( 'Type filter reset restores all rows', t.rows( { search: 'applied' } ).count() === total );
	}
	if ( select ) {
		for ( const value of data.type_filter_options ) {
			$( select ).val( value ).trigger( 'change' );
			const rows = t.rows( { search: 'applied' } ).data().toArray();
			const allMatch = rows.every( ( r ) => '' === value || $( '<div>' ).html( r[ 1 ] ).text().includes( value ) );
			filterResults[ value || '(all)' ] = allMatch;
			ok( 'Type filter "' + ( value || 'All' ) + '" shows only that type', allMatch );
		}
		$( select ).val( '' ).trigger( 'change' );
		ok( 'Type filter reset restores all rows', t.rows( { search: 'applied' } ).count() === total );
	}
	data.type_filter_correct = filterResults;

	// Error-source links.
	const links = [ ...document.querySelectorAll( '#debug-log a.error-source-link' ) ];
	const kinds = {};
	links.forEach( ( a ) => {
		const href = a.getAttribute( 'href' ) || '';
		const kind = href.includes( 'github.com/WordPress/wordpress-develop' ) ? 'core' : href.includes( 'plugin-editor.php' ) ? 'plugin-editor' : href.includes( 'theme-editor.php' ) ? 'theme-editor' : 'external';
		kinds[ kind ] = kinds[ kind ] || { count: 0, new_tab: true, noopener: true, sample: href.replace( window.location.origin, '' ).slice( 0, 160 ) };
		kinds[ kind ].count++;
		kinds[ kind ].new_tab = kinds[ kind ].new_tab && '_blank' === a.target;
		kinds[ kind ].noopener = kinds[ kind ].noopener && /noopener/.test( a.rel );
	} );
	data.source_link_kinds = Object.fromEntries( Object.entries( kinds ).map( ( [ k, v ] ) => [ k, { new_tab: v.new_tab, noopener: v.noopener } ] ) );
	data.source_link_samples = Object.fromEntries( Object.entries( kinds ).map( ( [ k, v ] ) => [ k, v.sample ] ) );

	data.dlmvars_keys = Object.keys( window.dlmVars || {} ).sort();
	data.asset_version = ( ( [ ...document.scripts ].find( ( s ) => /debug-log-manager\/assets\/js\/admin\.js/.test( s.src ) ) || {} ).src || '' ).replace( /^.*\?ver=/, '' );

	return { checks, data };
} )();
