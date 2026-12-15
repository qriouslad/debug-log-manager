(function( $ ) {
	'use strict';

	// Log javascript errors in the front end via XHR https://developer.mozilla.org/en-US/docs/Web/API/XMLHttpRequest
	// Code source: https://plugins.svn.wordpress.org/javascript-error-reporting-client/tags/1.0.3/public/js/jerc.js
	
	var dlmReportedErrors = {};
	var dlmReportCount = 0;
	var dlmMaxReports = parseInt( dlmVars.jsErrorLogging.maxReports, 10 ) || 10;

	window.onerror = function(msg, url, lineNo, columnNo, error) {

		// Report each distinct error once, and at most dlmMaxReports per page load.
		var reportKey = String(msg) + '|' + String(url) + '|' + String(lineNo);
		if ( dlmReportCount >= dlmMaxReports || dlmReportedErrors[reportKey] ) {
			return false;
		}
		dlmReportedErrors[reportKey] = true;
		dlmReportCount++;

		var data = {
			nonce: dlmVars.jsErrorLogging.nonce,
			message: String(msg),
			script: url ? String(url) : '',
			lineNo: lineNo || 0,
			columnNo: columnNo || 0,
			pageUrl: window.location.pathname + window.location.search,
			type: 'front end'
		}

		var xhr = new XMLHttpRequest();
		xhr.open("POST", dlmVars.jsErrorLogging.url + "?action=" + dlmVars.jsErrorLogging.action );
		xhr.setRequestHeader('Content-type', 'application/json');
		xhr.send(JSON.stringify(data));
		return false;

	}

})( jQuery );