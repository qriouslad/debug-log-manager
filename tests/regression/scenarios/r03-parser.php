<?php
/**
 * R3: parser differential.
 *
 * Step "parse" (runs A and B): parse the frozen real-log corpus and every
 * fixture with the installed DLM version and store the entries server-side.
 *
 * Step "diff" (after both runs): compare run A with run B per source. Entries
 * are matched on type + plain text; unmatched entries are matched again on a
 * loose key (prefixes, tags and whitespace removed), then classified with the
 * parser rules from intended-differences.json. Anything left fails.
 */

$step = defined( 'DLMR_STEP' ) ? DLMR_STEP : 'parse';

function dlmr_r03_source_file( $label ) {
	return DLMR_ROOT . '/results/%s/r03-' . preg_replace( '/[^a-z0-9.-]+/i', '_', $label ) . '.entries.json';
}

function dlmr_r03_loose( $text ) {
	$text = preg_replace( '/^(\[DLM JS\] |JavaScript Error: )/', '', $text );
	$text = wp_strip_all_tags( $text );
	return preg_replace( '/\s+/', '', $text );
}

if ( 'parse' === $step ) {
	$sources = array();
	if ( is_file( DLMR_ROOT . '/corpus/real.log' ) ) {
		$sources['real'] = DLMR_ROOT . '/corpus/real.log';
	}
	dlmr_mkdir( DLMR_ROOT . '/corpus' );
	foreach ( $GLOBALS['DLMR_FIXTURES'] as $name => $b64 ) {
		$path = DLMR_ROOT . '/corpus/fixture-' . $name;
		file_put_contents( $path, str_replace( '{ABSPATH}', ABSPATH, base64_decode( $b64 ) ) );
		$sources[ 'fixture-' . $name ] = $path;
	}

	$copy    = dlmr_log_dir() . '/dlmr-corpus.log';
	$summary = array();
	dlmr_mkdir( DLMR_ROOT . '/results/' . DLMR_RUN );

	foreach ( $sources as $label => $src ) {
		copy( $src, $copy );
		$t0      = microtime( true );
		$entries = dlmr_parse_entries( $copy );
		$seconds = microtime( true ) - $t0;
		unlink( $copy );

		$rows  = array();
		$types = array();
		foreach ( $entries as $e ) {
			$rows[] = array(
				'type'  => $e['type'],
				'text'  => dlmr_entry_text( $e['details'] ),
				'n'     => count( $e['occurrences'] ),
				'last'  => isset( $e['occurrences'][0] ) ? $e['occurrences'][0] : null,
				'links' => dlmr_entry_links( $e['details'] ),
			);
			$types[ $e['type'] ] = ( isset( $types[ $e['type'] ] ) ? $types[ $e['type'] ] : 0 ) + count( $e['occurrences'] );
		}
		ksort( $types );
		$file = sprintf( dlmr_r03_source_file( $label ), DLMR_RUN );
		file_put_contents( $file, wp_json_encode( $rows, JSON_UNESCAPED_SLASHES ) );
		chmod( $file, 0600 );

		$summary[ $label ] = array(
			'entries'     => count( $rows ),
			'occurrences' => array_sum( array_column( $rows, 'n' ) ),
			'types'       => $types,
			'seconds'     => round( $seconds, 3 ),
		);
		dlmr_expect( "$label parsed", count( $rows ) > 0 );
	}
	dlmr_set( 'sources', $summary );
}

if ( 'diff' === $step ) {
	$rules  = isset( $GLOBALS['DLMR_ALLOWLIST']['parser'] ) ? $GLOBALS['DLMR_ALLOWLIST']['parser'] : array();
	$report = array();

	foreach ( glob( DLMR_ROOT . '/results/A/r03-*.entries.json' ) as $a_file ) {
		$label  = substr( basename( $a_file ), 4, -strlen( '.entries.json' ) );
		$b_file = DLMR_ROOT . '/results/B/' . basename( $a_file );
		if ( ! dlmr_expect( "$label: run B has results", is_file( $b_file ) ) ) {
			continue;
		}
		$side = array(
			'a' => json_decode( file_get_contents( $a_file ), true ),
			'b' => json_decode( file_get_contents( $b_file ), true ),
		);

		// Rewrite intended display differences on both sides first, so the
		// entries still have to pair exactly (type, text, counts, links).
		$norm_rules = isset( $GLOBALS['DLMR_ALLOWLIST']['parser_normalize'] ) ? $GLOBALS['DLMR_ALLOWLIST']['parser_normalize'] : array();
		$normalized = array();
		foreach ( array_keys( $side ) as $s ) {
			foreach ( array_keys( $side[ $s ] ) as $i ) {
				foreach ( $norm_rules as $nr ) {
					if ( isset( $nr['side'] ) && $nr['side'] !== $s ) {
						continue;
					}
					if ( isset( $nr['type'] ) && $nr['type'] !== $side[ $s ][ $i ]['type'] ) {
						continue;
					}
					if ( ! preg_match( '~' . $nr['text_regex'] . '~s', $side[ $s ][ $i ]['text'] ) ) {
						continue;
					}
					if ( isset( $nr['replace'] ) ) {
						$side[ $s ][ $i ]['text'] = preg_replace( '~' . $nr['text_regex'] . '~s', $nr['replace'], $side[ $s ][ $i ]['text'] );
					}
					if ( isset( $nr['set_type'] ) ) {
						$side[ $s ][ $i ]['type'] = $nr['set_type'];
					}
					$normalized[ $nr['id'] ][ $s ] = ( isset( $normalized[ $nr['id'] ][ $s ] ) ? $normalized[ $nr['id'] ][ $s ] : 0 ) + 1;
				}
			}
		}

		// Exact match on type + text, summing occurrences.
		$index = array( 'a' => array(), 'b' => array() );
		foreach ( $side as $s => $rows ) {
			foreach ( $rows as $row ) {
				$key = $row['type'] . "\x1f" . $row['text'];
				if ( ! isset( $index[ $s ][ $key ] ) ) {
					$index[ $s ][ $key ] = $row;
				} else {
					$index[ $s ][ $key ]['n'] += $row['n'];
				}
			}
		}

		$count_diffs   = array();
		$link_diffs    = array();
		$by_count_rule = array();
		foreach ( array_intersect_key( $index['a'], $index['b'] ) as $key => $a_row ) {
			$b_row = $index['b'][ $key ];
			if ( $a_row['n'] !== $b_row['n'] ) {
				$count_ok = null;
				foreach ( $rules as $rule ) {
					if ( ! isset( $rule['count_text_regex'], $rule['max_count_delta'] ) ) {
						continue;
					}
					if ( isset( $rule['sources'] ) && ! preg_match( '~' . $rule['sources'] . '~', $label ) ) {
						continue;
					}
					if ( preg_match( '~' . $rule['count_text_regex'] . '~s', $a_row['text'] ) && abs( $a_row['n'] - $b_row['n'] ) <= $rule['max_count_delta'] ) {
						$count_ok = $rule['id'];
						break;
					}
				}
				if ( $count_ok ) {
					$by_count_rule[ $count_ok ] = ( isset( $by_count_rule[ $count_ok ] ) ? $by_count_rule[ $count_ok ] : 0 ) + 1;
				} else {
					$count_diffs[] = array( 'type' => $a_row['type'], 'text' => mb_substr( $a_row['text'], 0, 200 ), 'a' => $a_row['n'], 'b' => $b_row['n'] );
				}
			}
			$a_links = array_map( function ( $l ) { return rawurldecode( $l['href'] ); }, $a_row['links'] );
			$b_links = array_map( function ( $l ) { return rawurldecode( $l['href'] ); }, $b_row['links'] );
			if ( $a_links !== $b_links ) {
				$link_diffs[] = array( 'text' => mb_substr( $a_row['text'], 0, 120 ), 'a' => $a_links, 'b' => $b_links );
			}
		}
		$only = array(
			'a' => array_diff_key( $index['a'], $index['b'] ),
			'b' => array_diff_key( $index['b'], $index['a'] ),
		);

		// Loose match: same entry, only formatting differs.
		$loose_matched = 0;
		$loose_b       = array();
		foreach ( $only['b'] as $key => $row ) {
			$loose_b[ $row['type'] . "\x1f" . dlmr_r03_loose( $row['text'] ) ][] = $key;
		}
		$loose_examples = array();
		foreach ( $only['a'] as $a_key => $row ) {
			$lk = $row['type'] . "\x1f" . dlmr_r03_loose( $row['text'] );
			if ( ! empty( $loose_b[ $lk ] ) ) {
				$b_key = array_shift( $loose_b[ $lk ] );
				if ( count( $loose_examples ) < 5 ) {
					$loose_examples[] = array( 'a' => mb_substr( $row['text'], 0, 200 ), 'b' => mb_substr( $only['b'][ $b_key ]['text'], 0, 200 ) );
				}
				unset( $only['a'][ $a_key ], $only['b'][ $b_key ] );
				$loose_matched++;
			}
		}

		// Classify the rest with the allowlist.
		$by_rule      = array();
		$unclassified = array();
		foreach ( array( 'a', 'b' ) as $s ) {
			foreach ( $only[ $s ] as $row ) {
				$hit = null;
				foreach ( $rules as $rule ) {
					if ( isset( $rule['max_count_delta'] ) ) {
						continue; // Count rules only allow occurrence differences.
					}
					if ( isset( $rule['side'] ) && $rule['side'] !== $s ) {
						continue;
					}
					if ( isset( $rule['type'] ) && $rule['type'] !== $row['type'] ) {
						continue;
					}
					if ( isset( $rule['text_regex'] ) && ! preg_match( '~' . $rule['text_regex'] . '~s', $row['text'] ) ) {
						continue;
					}
					if ( isset( $rule['sources'] ) && ! preg_match( '~' . $rule['sources'] . '~', $label ) ) {
						continue;
					}
					$hit = $rule['id'];
					break;
				}
				if ( $hit ) {
					$by_rule[ $hit ] = ( isset( $by_rule[ $hit ] ) ? $by_rule[ $hit ] : 0 ) + 1;
				} else {
					$unclassified[] = array( 'only_in' => strtoupper( $s ), 'type' => $row['type'], 'n' => $row['n'], 'text' => mb_substr( $row['text'], 0, 300 ) );
				}
			}
		}

		$report[ $label ] = array(
			'a_entries'         => count( $side['a'] ),
			'b_entries'         => count( $side['b'] ),
			'exact_matches'     => count( array_intersect_key( $index['a'], $index['b'] ) ),
			'loose_matches'     => $loose_matched,
			'loose_examples'    => $loose_examples,
			'normalized'        => $normalized,
			'allowlisted'       => $by_rule,
			'allowed_counts'    => $by_count_rule,
			'unclassified'      => array_slice( $unclassified, 0, 25 ),
			'unclassified_count' => count( $unclassified ),
			'count_diffs'       => array_slice( $count_diffs, 0, 15 ),
			'count_diff_count'  => count( $count_diffs ),
			'link_diffs'        => array_slice( $link_diffs, 0, 10 ),
			'link_diff_count'   => count( $link_diffs ),
		);

		dlmr_expect( "$label: no unexplained entry differences", 0 === count( $unclassified ) );
		dlmr_expect( "$label: occurrence counts match", 0 === count( $count_diffs ) );
		dlmr_expect( "$label: links point to the same targets", 0 === count( $link_diffs ) );
	}

	dlmr_set( 'report', $report );
}

return dlmr_finish( $step );
