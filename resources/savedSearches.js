( function () {
	var controls = document.querySelectorAll( '.wikisearch-saved-searches' );
	if ( !controls.length || mw.user.isAnon() ) {
		return;
	}
	var api = new mw.Api();
	var latest;
	var timer;
	var lastRecorded;
	function save( query, pinned ) {
		return api.postWithToken( 'csrf', Object.assign( {
			action: 'wikisearchsavequery',
			formatversion: 2,
			saved: pinned ? 1 : 0
		}, query ) );
	}
	Array.prototype.forEach.call( controls, function ( control ) {
		var button = control.querySelector( 'button' );
		button.addEventListener( 'click', function () {
			if ( !latest ) {
				return;
			}
			button.disabled = true;
			save( latest, true ).then( function () {
				mw.notify( mw.msg( 'wikisearch-saved-queries-confirm' ), { type: 'success' } );
			}, function () {
				mw.notify( mw.msg( 'wikisearch-saved-queries-error' ), { type: 'error' } );
			} ).always( function () {
				button.disabled = !latest;
			} );
		} );
	} );
	mw.hook( 'wikisearchfrontent-pre-api-call' ).add( function ( params ) {
		if ( params.meta !== 'WikiSearch' ) {
			return;
		}
		var url = new URLSearchParams( location.search );
		var filter = params.filter || '[]';
		var term = ( params.term || '' ).trim();
		latest = term || filter !== '[]' ? {
			pageid: params.pageid,
			term: term,
			filter: filter,
			displayterm: url.get( 'term' ) || term,
			urlfilters: url.get( 'filters' ) || ''
		} : null;
		Array.prototype.forEach.call( controls, function ( control ) {
			control.querySelector( 'button' ).disabled = !latest;
		} );
		clearTimeout( timer );
		if ( latest && !Number( params.from ) ) {
			var query = latest;
			var key = JSON.stringify( query );
			timer = setTimeout( function () {
				if ( key !== lastRecorded ) {
					save( query, false ).then( function () {
						lastRecorded = key;
					} );
				}
			}, 600 );
		}
	} );
}() );
