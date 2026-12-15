(function( $ ) {
	'use strict';

	let autoRefreshIntervalId; // variable to store auto refresh interval ID

	// POST an admin AJAX action with its own nonce. Responses come from
	// wp_send_json_success() / wp_send_json_error().
	function dlmRequest( action, nonceKey, extraData ) {
		return $.ajax({
			url: ajaxurl,
			method: 'POST',
			dataType: 'json',
			data: $.extend( {}, extraData, {
				'action': action,
				'nonce': dlmVars.nonces[nonceKey]
			})
		});
	}

	// Show an error toast. Server messages are escaped server-side, and are
	// escaped again here because jquery.toast renders text as HTML.
	function dlmShowError( response ) {
		var message = dlmVars.toastMessage.requestFailed;
		if ( response && response.data && response.data.message ) {
			message = $('<div/>').text( response.data.message ).html();
		} else if ( response && response.responseJSON && response.responseJSON.data && response.responseJSON.data.message ) {
			message = $('<div/>').text( response.responseJSON.data.message ).html();
		}
		$.toast({
			text: message,
			showHideTransition: 'slide',
			icon: 'error',
			allowToastClose: true,
			hideAfter: 7500,
			position: 'bottom-right'
		});
	}

	$(document).ready( function() {

		// Make page header sticky on scroll. Using https://github.com/AndrewHenderson/jSticky
		
		$('#dlm-header').sticky({
			topSpacing: 0, // Space between element and top of the viewport (in pixels)
			zIndex: 100, // z-index
			stopper: '', // Id, class, or number value
			stickyClass: 'dlm-sticky' // Class applied to element when it's stuck. Class name or false.
		})

		// Get WP_DEBUG logging status toggle/switcher position on page load

		var logStatus = dlmVars.logStatus;
		$('.debug-log-switcher').attr('data-status',logStatus);

		if ( logStatus == 'enabled' ) {
			$('.debug-log-checkbox').prop('checked', true);
			$('#dlm-disable-wp-file-editor-section').fadeOut();
		} else {
			$('.debug-log-checkbox').prop('checked', false);					
			$('#dlm-disable-wp-file-editor-section').fadeIn();
		}

		// Toggle WP_DEBUG logging status on click

		$('.debug-log-switcher').click( function() {

			var autorefreshStatus = $('.debug-autorefresh-switcher')[0].dataset.status;

			dlmRequest( 'toggle_debugging', 'toggleDebugging' ).done( function( response ) {
					if ( ! response || ! response.success ) {
						dlmShowError( response );
						// Put the switch back to the current state.
						$('.debug-log-checkbox').prop('checked', $('.debug-log-switcher').attr('data-status') == 'enabled');
						return;
					}
					const dataObject = response.data;
					$('#debug-log-status').html(dataObject.message); // server-built, escaped markup
					// console.log('WP_DEBUG: ' + dataObject.status)

					if ( dataObject.status == 'enabled' ) {
						$('.debug-log-switcher').attr('data-status','enabled');
						getLatestEntries();
						$('#dlm-disable-wp-file-editor-section').fadeOut();
						if ( dataObject.copy == false ) {
							$.toast({
								// heading: 'Success!',
								text: dlmVars.toastMessage.toggleDebugSuccess,
								showHideTransition: 'slide',
								icon: 'success',
								allowToastClose: true,
								hideAfter: 7500, // true, false or number (miliseconds)
								position: 'bottom-right',
								bgColor: '#52a552',
								textColor: '#ffffff'
							});
						}
						if ( autorefreshStatus == 'enabled' ) {
							autoRefreshIntervalId = setInterval(getLatestEntries, 5000);
						} else {
							clearInterval(autoRefreshIntervalId);
						}
					} else if ( dataObject.status == 'disabled' ) {
						$('.debug-log-switcher').attr('data-status','disabled');
						$('#dlm-disable-wp-file-editor-section').fadeIn();
						clearInterval(autoRefreshIntervalId);
						if ( autorefreshStatus == 'enabled' ) {
							$('.debug-autorefresh-switcher').click();
						}
					} else {}

					if ( dataObject.copy == true ) {
						// When entries are copied from an existing debug.log file
						$.toast({
							// heading: 'Success!',
							text: dlmVars.toastMessage.copySuccess,
							showHideTransition: 'slide',
							icon: 'success',
							allowToastClose: true,
							hideAfter: 7500, // true, false or number (miliseconds)
							position: 'bottom-right',
							bgColor: '#52a552',
							textColor: '#ffffff'
						});
					}

					if ( dataObject.size ) {
						$('#dlm-log-file-size').text(dataObject.size); // fill in debug.log file size
					}
			}).fail( function( jqXHR ) {
				dlmShowError( jqXHR );
				$('.debug-log-checkbox').prop('checked', $('.debug-log-switcher').attr('data-status') == 'enabled');
			});

		});

		// Get auto-refresh feature status on page load

		var autorefreshStatus = dlmVars.autorefreshStatus;

		$('.debug-autorefresh-switcher').attr('data-status',autorefreshStatus);

		if ( autorefreshStatus == 'enabled' ) {
			$('.debug-autorefresh-checkbox').prop('checked', true);
			if ( logStatus == 'enabled' ) {
				autoRefreshIntervalId = setInterval(getLatestEntries, 5000);
			} else {
				clearInterval(autoRefreshIntervalId);
			}
		} else {
			$('.debug-autorefresh-checkbox').prop('checked', false);
			clearInterval(autoRefreshIntervalId);				
		}
		
		// Toggle auto-refresh feature on click

		$('.debug-autorefresh-switcher').click( function() {

			var logStatus = $('.debug-log-switcher')[0].dataset.status;

			dlmRequest( 'toggle_autorefresh', 'toggleAutorefresh' ).done( function( response ) {
					if ( ! response || ! response.success ) {
						dlmShowError( response );
						return;
					}
					const dataObject = response.data;
					$('#debug-autorefresh-status').html(dataObject.message); // server-built, escaped markup
					// console.log('Auto refresh: ' + dataObject.status)
					if ( dataObject.status == 'enabled' ) {
						$('.debug-autorefresh-switcher').attr('data-status','enabled');
						if ( logStatus == 'enabled' ) {
							autoRefreshIntervalId = setInterval(getLatestEntries, 5000); // every 5 seconds
						} else {
							clearInterval(autoRefreshIntervalId);
						}
					} else if ( dataObject.status == 'disabled' ) {
						$('.debug-autorefresh-switcher').attr('data-status','disabled');
						clearInterval(autoRefreshIntervalId);
					}
			}).fail( dlmShowError );

		});

		// Clear log file
		
		$('#dlm-log-clear').click( function() {

			dlmRequest( 'clear_log', 'clearLog' ).done( function( response ) {
					if ( ! response || ! response.success ) {
						dlmShowError( response );
						return;
					}
					var table = $("#debug-log").DataTable();
					table.clear().draw();
					$('#dlm-log-file-size').text(response.data.size);
					$.toast({
						// heading: 'Success!',
						text: dlmVars.toastMessage.logFileCleared,
						showHideTransition: 'slide',
						icon: 'success',
						allowToastClose: true,
						hideAfter: 7500, // true, false or number (miliseconds)
						position: 'bottom-right',
						bgColor: '#52a552',
						textColor: '#ffffff'
					});
			}).fail( dlmShowError );
		});

		// Disable WP core's plugin/theme editor
		
		$('#dlm-disable-wp-file-editor').click( function() {

			dlmRequest( 'disable_wp_file_editor', 'disableWpFileEditor' ).done( function( response ) {
					if ( ! response || ! response.success ) {
						dlmShowError( response );
						return;
					}
					const dataObject = response.data;
					if ( dataObject.status == 'disabled' ) { // plugin/theme editor has been disabled
						// Redraw table with new data: https://stackoverflow.com/a/25929434
						getLatestEntries();
						$.toast({
							// heading: 'Success!',
							text: dlmVars.toastMessage.editoDisabled,
							showHideTransition: 'slide',
							icon: 'success',
							allowToastClose: true,
							hideAfter: 7500, // true, false or number (miliseconds)
							position: 'bottom-right',
							bgColor: '#52a552',
							textColor: '#ffffff'
						});
					}
			}).fail( dlmShowError );
		});

		// Get JS error loggingg status toggle/switcher position on page load

		var jsErrorLoggingStatus = dlmVars.jsErrorLoggingStatus;
		$('.js-error-logging-switcher').attr('data-status',jsErrorLoggingStatus);

		if ( jsErrorLoggingStatus == 'enabled' ) {
			$('.js-error-logging-checkbox').prop('checked', false);
		} else {
			$('.js-error-logging-checkbox').prop('checked', true);					
		}
		
		// Toggle JS error loggingg on click

		$('.js-error-logging-switcher').click( function() {

			dlmRequest( 'toggle_js_error_logging', 'toggleJsErrorLogging' ).done( function( response ) {
					if ( ! response || ! response.success ) {
						dlmShowError( response );
						return;
					}
					const dataObject = response.data;
					if ( dataObject.status == 'enabled' ) {
						$('.js-error-logging-switcher').attr('data-status','enabled');
					} else if ( dataObject.status == 'disabled' ) {
						$('.js-error-logging-switcher').attr('data-status','disabled');
					}
			}).fail( dlmShowError );

		});

		// Get SCRIPT_DEBUG modification status toggle/switcher position on page load

		var modifyScriptDebugStatus = dlmVars.modifyScriptDebugStatus;
		$('.script-debug-mod-switcher').attr('data-status',modifyScriptDebugStatus);

		if ( modifyScriptDebugStatus == 'enabled' ) {
			$('.script-debug-mod-checkbox').prop('checked', false);
		} else {
			$('.script-debug-mod-checkbox').prop('checked', true);					
		}
		
		// Toggle SCRIPT_DEBUG modification status on click

		$('.script-debug-mod-switcher').click( function() {

			dlmRequest( 'toggle_script_debug_modification_status', 'toggleScriptDebugMod' ).done( function( response ) {
					if ( ! response || ! response.success ) {
						dlmShowError( response );
						return;
					}
					const dataObject = response.data;
					if ( dataObject.status == 'enabled' ) {
						$('.script-debug-mod-switcher').attr('data-status','enabled');
					} else if ( dataObject.status == 'disabled' ) {
						$('.script-debug-mod-switcher').attr('data-status','disabled');
					}
			}).fail( dlmShowError );

		});

		// Initialize log entries dataTable with localization enabled
		// https://datatables.net/manual/i18n
		// https://datatables.net/plug-ins/i18n/
		// https://datatables.net/plug-ins/i18n/English.html

		$("#debug-log").DataTable({
			pageLength: 10,
			order: [ 0, "asc" ],
			searching: true,
			language: {
				emptyTable: dlmVars.dataTable.emptyTable,
				info: dlmVars.dataTable.info,
				infoEmpty: dlmVars.dataTable.infoEmpty,
				infoFiltered: dlmVars.dataTable.infoFiltered,
				lengthMenu: dlmVars.dataTable.lengthMenu,
				search: dlmVars.dataTable.search,
				zeroRecords: dlmVars.dataTable.zeroRecords,
				paginate: {
				    first: dlmVars.dataTable.paginate.first,
				    last: dlmVars.dataTable.paginate.last,
				    next: dlmVars.dataTable.paginate.next,
				    previous: dlmVars.dataTable.paginate.previous
				},
			}
		});
		
		// Create Error Type filter drop down
		// https://clintmcmahon.com/add-a-custom-search-filter-to-datatables-header/

		var debugLogTable = $("#debug-log").DataTable();
		$("#debug-log_filter.dataTables_filter").append($("#errorTypeFilter"));

		var errorTypeIndex = 0;

		$("#debug-log th").each(function (i) {
			if ( $($(this)).html() == dlmVars.titleOfColumnToFilter ) {
				errorTypeIndex = i;
				return false;
			}
		});

		// Labels of the error types the user has unchecked.
		var $typeFilter = $("#errorTypeFilter");
		var $typeFilterToggle = $typeFilter.find(".dlm-type-filter-toggle");
		var $typeFilterPanel = $typeFilter.find(".dlm-type-filter-panel");
		var $typeCheckboxes = $typeFilter.find('input[type="checkbox"]');
		var hiddenTypeLabels = {};
		var saveTypeFilterTimer = null;

		function refreshHiddenTypes() {
			hiddenTypeLabels = {};
			$typeCheckboxes.not(":checked").each(function () {
				hiddenTypeLabels[ $(this).attr("data-label") ] = true;
			});

			var total = $typeCheckboxes.length;
			var shown = $typeCheckboxes.filter(":checked").length;
			var text = dlmVars.typeFilter.allTypes;

			if ( 0 === shown ) {
				text = dlmVars.typeFilter.noTypes;
			} else if ( shown < total ) {
				text = dlmVars.typeFilter.someTypes.replace( '%1$s', shown ).replace( '%2$s', total );
			}

			$typeFilterToggle.find(".dlm-type-filter-text").text( text );
			$typeFilterToggle.toggleClass( "dlm-type-filter-active", shown < total );
		}

		function saveTypeFilter() {
			clearTimeout( saveTypeFilterTimer );
			saveTypeFilterTimer = setTimeout( function () {
				var hidden = $typeCheckboxes.not(":checked").map(function () {
					return this.value;
				}).get();
				dlmRequest( 'save_error_type_filter', 'saveErrorTypeFilter', { hidden: hidden } ).done( function( response ) {
					if ( ! response || ! response.success ) {
						dlmShowError( response );
					}
				}).fail( dlmShowError );
			}, 400 );
		}

		function applyTypeFilter() {
			refreshHiddenTypes();
			debugLogTable.draw();
			saveTypeFilter();
		}

		function setTypeFilterPanel( open ) {
			$typeFilterPanel.prop( "hidden", ! open );
			$typeFilterToggle.attr( "aria-expanded", open ? "true" : "false" );
		}

		$.fn.dataTable.ext.search.push(
			function (settings, data, dataIndex) {
				if ( 'debug-log' !== settings.nTable.id ) {
					return true;
				}
				return ! hiddenTypeLabels[ $.trim( data[errorTypeIndex] ) ];
			}
		);

		$typeFilterToggle.on("click", function () {
			setTypeFilterPanel( $typeFilterPanel.prop("hidden") );
		});

		$typeCheckboxes.on("change", applyTypeFilter);

		$typeFilter.on("click", ".dlm-type-filter-all, .dlm-type-filter-none", function () {
			$typeCheckboxes.prop( "checked", $(this).hasClass("dlm-type-filter-all") );
			applyTypeFilter();
		});

		$typeFilter.on("click", ".dlm-type-filter-only", function () {
			var $own = $(this).closest(".dlm-type-filter-item").find('input[type="checkbox"]');
			$typeCheckboxes.prop( "checked", false );
			$own.prop( "checked", true );
			applyTypeFilter();
		});

		// Close the panel on an outside click or Escape.
		$(document).on("click", function (e) {
			if ( ! $typeFilterPanel.prop("hidden") && ! $.contains( $typeFilter[0], e.target ) ) {
				setTypeFilterPanel( false );
			}
		});

		$typeFilter.on("keydown", function (e) {
			if ( 'Escape' === e.key && ! $typeFilterPanel.prop("hidden") ) {
				setTypeFilterPanel( false );
				$typeFilterToggle.trigger("focus");
			}
		});

		refreshHiddenTypes();
		debugLogTable.draw();

		// Disable auto-refresh if pagination button is clicked, otherwise it will cause the refresh to return pagination to page 1
		
		$('#debug-log_paginate').click( function() {

			var autorefreshStatus = $('.debug-autorefresh-switcher')[0].dataset.status;

			if ( autorefreshStatus == 'enabled' ) {
				$('.debug-autorefresh-switcher').click();
				$.toast({
					// heading: 'Success!',
					text: dlmVars.toastMessage.paginationActive,
					showHideTransition: 'slide',
					// icon: 'success',
					allowToastClose: false,
					hideAfter: 5000, // true, false or number (miliseconds)
					position: 'bottom-right',
					// bgColor: '#52a552',
					// textColor: '#ffffff'
				});
			}

		});

		// Auto reload page / refresh table

		function getLatestEntries() {
			dlmRequest( 'get_latest_entries', 'getLatestEntries' ).done( function( response ) {
					if ( ! response || ! response.success ) {
						return;
					}
					const dataObject = response.data;
					// Redraw table with new data: https://stackoverflow.com/a/25929434
					var table = $("#debug-log").DataTable();
					table.clear().rows.add(dataObject.entries); 
					table.columns.adjust().draw();
					$("#debug-log").css("width","100%"); // prevent strange table width shrinkage issue
					$("#debug-log .dlm-entry-no").css("width","16px"); // prevent strange table width shrinkage issue
					$("#debug-log .dlm-entry-type").css("width","96px"); // prevent strange table width shrinkage issue
					$("#debug-log .dlm-entry-datetime").css("width","160px"); // prevent strange table width shrinkage issue
					$("#debug-log .dlm-entry-details").css("width","calc(100% - 16px - 96px - 160px)"); // prevent strange table width shrinkage issue
					if ( dataObject.size ) {
						$('#dlm-log-file-size').text(dataObject.size);
					}
			}).fail( function( jqXHR ) {
				console.log( jqXHR );
			});
		}

	}); // end of (document).ready();

	// if error logging and JS error loggin is enabled
	
	if ( 'enabled' == dlmVars.logStatus && 'enabled' == dlmVars.jsErrorLoggingStatus ) {

		// Log javascript errors in wp-admin via XHR https://developer.mozilla.org/en-US/docs/Web/API/XMLHttpRequest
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
				type: 'wp-admin'
			}

			var xhr = new XMLHttpRequest();
			xhr.open("POST", dlmVars.jsErrorLogging.url + "?action=" + dlmVars.jsErrorLogging.action );
			xhr.setRequestHeader('Content-type', 'application/json');
			xhr.send(JSON.stringify(data));
			return false;

		}

	}

})( jQuery );