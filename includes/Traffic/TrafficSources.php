<?php
/**
 * Sorgenti di traffico per Immens Forecast.
 *
 * Obiettivo: leggere le visite dal database del sito, senza servizi esterni e senza
 * configurazione, rilevando i plugin di analytics già installati.
 *
 * Adapter inclusi:
 *  - Koko Analytics      tabella {prefix}koko_analytics_visits   (date, visitors, pageviews)
 *  - WP Statistics       tabella {prefix}statistics_visit        (last_counter, visit)
 *  - GA4                 tramite API ufficiale (credenziali fornite dall'utente)
 *
 * Il formato di uscita è sempre lo stesso: [ ['date' => 'YYYY-MM-DD', 'value' => int], ... ]
 */

if ( ! defined( 'ABSPATH' ) ) {
	// consente il test da CLI senza WordPress
	define( 'ABSPATH', __DIR__ . '/' );
}

class MA_Traffic {

	/**
	 * Rileva quali sorgenti sono disponibili nel sito.
	 *
	 * @param wpdb|null $db
	 * @return array{ koko: bool, wp_statistics: bool, ga4: bool }
	 */
	public static function detect( $db = null ) {
		$out = array(
			'koko'          => false,
			'wp_statistics' => false,
			'ga4'           => false,
		);
		if ( ! $db ) {
			return $out;
		}
		$prefix = $db->prefix;

		// Koko v2 usa koko_analytics_site_stats, la v1 usava koko_analytics_visits.
		foreach ( array( 'koko_analytics_site_stats', 'koko_analytics_visits' ) as $candidate ) {
			if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $prefix . $candidate ) ) ) {
				$cols        = $db->get_col( "SHOW COLUMNS FROM `{$prefix}{$candidate}`" );
				$out['koko'] = in_array( 'date', $cols, true ) && ( in_array( 'visitors', $cols, true ) || in_array( 'pageviews', $cols, true ) );
				break;
			}
		}

		// WP Statistics <=13: statistics_visit (aggregato). >=14: statistics_visitor (una riga per visitatore).
		foreach ( array( 'statistics_visit', 'statistics_visitor' ) as $candidate ) {
			if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $prefix . $candidate ) ) ) {
				$cols                 = $db->get_col( "SHOW COLUMNS FROM `{$prefix}{$candidate}`" );
				$out['wp_statistics'] = in_array( 'last_counter', $cols, true );
				break;
			}
		}

		// GA4: disponibile solo se l'utente ha fornito credenziali proprie.
		if ( ! class_exists( 'ImmensForecast\Traffic\Ga4' ) && file_exists( __DIR__ . '/Ga4.php' ) ) {
			require_once __DIR__ . '/Ga4.php';
		}
		$out['ga4'] = class_exists( 'ImmensForecast\Traffic\Ga4' ) && \ImmensForecast\Traffic\Ga4::is_configured();

		return $out;
	}

	/**
	 * Sceglie la sorgente migliore disponibile (prima quella con dati più completi).
	 */
	public static function best_source( $db = null ) {
		$d = self::detect( $db );
		if ( $d['koko'] ) {
			return 'koko';
		}
		if ( $d['wp_statistics'] ) {
			return 'wp_statistics';
		}
		if ( $d['ga4'] ) {
			return 'ga4';
		}
		return null;
	}

	/**
	 * Serie giornaliera da Koko Analytics.
	 *
	 * @return array<int, array{date: string, value: int}>
	 */
	public static function daily_koko( $db, $from, $to ) {
		$prefix = $db->prefix;
		$table  = $prefix . 'koko_analytics_site_stats';
		if ( ! $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			$table = $prefix . 'koko_analytics_visits';
		}
		$cols   = $db->get_col( "SHOW COLUMNS FROM `{$table}`" );
		$metric = in_array( 'visitors', $cols, true ) ? 'visitors' : 'pageviews';
		$sql    = $db->prepare(
			"SELECT `date` AS d, `{$metric}` AS v FROM `{$table}` WHERE `date` BETWEEN %s AND %s ORDER BY `date` ASC",
			$from,
			$to
		);
		$rows   = $db->get_results( $sql, ARRAY_A );
		return self::normalize_rows( $rows );
	}

	/**
	 * Serie giornaliera da WP Statistics.
	 *
	 * @return array<int, array{date: string, value: int}>
	 */
	public static function daily_wp_statistics( $db, $from, $to ) {
		$prefix = $db->prefix;
		$table  = $prefix . 'statistics_visit';

		if ( $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			// legacy (<=13): colonna con il totale giornaliero
			$cols   = $db->get_col( "SHOW COLUMNS FROM `{$table}`" );
			$metric = in_array( 'visit', $cols, true ) ? 'visit' : ( in_array( 'visits', $cols, true ) ? 'visits' : null );
			if ( ! $metric ) {
				return array();
			}
			$sql = $db->prepare(
				"SELECT `last_counter` AS d, `{$metric}` AS v FROM `{$table}` WHERE `last_counter` BETWEEN %s AND %s ORDER BY `last_counter` ASC",
				$from,
				$to
			);
			return self::normalize_rows( $db->get_results( $sql, ARRAY_A ) );
		}

		// >=14: una riga per visitatore, si conta per giorno
		$visitor = $prefix . 'statistics_visitor';
		if ( ! $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $visitor ) ) ) {
			return array();
		}
		$sql = $db->prepare(
			"SELECT `last_counter` AS d, COUNT(*) AS v FROM `{$visitor}` WHERE `last_counter` BETWEEN %s AND %s GROUP BY `last_counter` ORDER BY `last_counter` ASC",
			$from,
			$to
		);
		return self::normalize_rows( $db->get_results( $sql, ARRAY_A ) );
	}

	/**
	 * Normalizza righe eterogenee in [{date, value}].
	 */
	public static function normalize_rows( $rows ) {
		$out = array();
		foreach ( (array) $rows as $r ) {
			$d = isset( $r['d'] ) ? substr( (string) $r['d'], 0, 10 ) : null;
			if ( ! $d || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ) {
				continue;
			}
			$out[] = array(
				'date'  => $d,
				'value' => (int) $r['v'],
			);
		}
		return $out;
	}

	// ---------------------------------------------------------------------
	// Analisi deterministica: stagionalità, picchi, settimana, anno su anno
	// ---------------------------------------------------------------------

	/**
	 * Aggregato mensile con indice rispetto alla media mensile (100 = media).
	 *
	 * @param array $series [{date,value}]
	 * @return array<int, array{month: int, avg: float, index: float, days: int}>
	 */
	public static function monthly_profile( array $series ) {
		$sum   = array();
		$count = array();
		foreach ( $series as $p ) {
			$m = (int) substr( $p['date'], 5, 2 );
			if ( $m < 1 || $m > 12 ) {
				continue;
			}
			$sum[ $m ]   = ( $sum[ $m ] ?? 0 ) + $p['value'];
			$count[ $m ] = ( $count[ $m ] ?? 0 ) + 1;
		}
		$avg = array();
		foreach ( $sum as $m => $s ) {
			$avg[ $m ] = $count[ $m ] ? $s / $count[ $m ] : 0;
		}
		$mean = $avg ? array_sum( $avg ) / count( $avg ) : 0;
		$out  = array();
		for ( $m = 1; $m <= 12; $m++ ) {
			if ( ! isset( $avg[ $m ] ) ) {
				continue;
			}
			$out[] = array(
				'month' => $m,
				'avg'   => round( $avg[ $m ], 1 ),
				'index' => $mean > 0 ? round( $avg[ $m ] / $mean * 100, 1 ) : 0.0,
				'days'  => $count[ $m ],
			);
		}
		return $out;
	}

	/**
	 * Mesi di picco e mesi minimi, ordinati per indice.
	 */
	public static function peaks( array $profile, $n = 3 ) {
		$sorted = $profile;
		usort(
			$sorted,
			function ( $a, $b ) {
				return $b['index'] <=> $a['index'];
			}
		);
		return array(
			'high' => array_slice( $sorted, 0, $n ),
			'low'  => array_slice( array_reverse( $sorted ), 0, $n ),
		);
	}

	/**
	 * Profilo per giorno della settimana (1 = lunedì).
	 */
	public static function weekday_profile( array $series ) {
		$sum = array_fill( 1, 7, 0 );
		$cnt = array_fill( 1, 7, 0 );
		foreach ( $series as $p ) {
			$ts = strtotime( $p['date'] );
			if ( ! $ts ) {
				continue;
			}
			$d          = (int) gmdate( 'N', $ts );
			$sum[ $d ] += $p['value'];
			++$cnt[ $d ];
		}
		$out = array();
		for ( $d = 1; $d <= 7; $d++ ) {
			$out[ $d ] = $cnt[ $d ] ? round( $sum[ $d ] / $cnt[ $d ], 1 ) : 0.0;
		}
		$max = max( $out );
		if ( $max <= 0 ) {
			$max = 1;
		}
		foreach ( $out as $d => $v ) {
			$out[ $d ] = array(
				'avg'   => $v,
				'index' => round( $v / $max * 100, 1 ),
			);
		}
		return $out;
	}

	/**
	 * Confronto anno su anno sullo stesso intervallo di calendario.
	 */
	public static function year_over_year( array $series, $year, $month_from = 1, $month_to = 12 ) {
		$cur  = 0;
		$prev = 0;
		foreach ( $series as $p ) {
			$y = (int) substr( $p['date'], 0, 4 );
			$m = (int) substr( $p['date'], 5, 2 );
			if ( $m < $month_from || $m > $month_to ) {
				continue;
			}
			if ( $y === (int) $year ) {
				$cur += $p['value'];
			} elseif ( $y === (int) $year - 1 ) {
				$prev += $p['value'];
			}
		}
		return array(
			'year'       => (int) $year,
			'current'    => $cur,
			'previous'   => $prev,
			'change_pct' => $prev > 0 ? round( ( $cur - $prev ) / $prev * 100, 1 ) : null,
		);
	}
}
