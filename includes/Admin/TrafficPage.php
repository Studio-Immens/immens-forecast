<?php
/**
 * Pagina "Andamento": visite, ordini, ricavi e pezzi in un'unica vista,
 * con stagionalità, verifica del modello e previsione.
 *
 * @package ImmensForecast
 */

namespace ImmensForecast\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Vista unificata dei dati e delle previsioni.
 */
final class TrafficPage {

	const SLUG = 'immens-forecast';

	/**
	 * Metriche disponibili.
	 *
	 * @return array
	 */
	public static function metrics() {
		$out = array();
		global $wpdb;
		if ( class_exists( 'MA_Traffic' ) || file_exists( IMMENS_FORECAST_PATH . 'includes/Traffic/TrafficSources.php' ) ) {
			if ( ! class_exists( 'MA_Traffic' ) ) {
				require_once IMMENS_FORECAST_PATH . 'includes/Traffic/TrafficSources.php';
			}
			$det = \MA_Traffic::detect( $wpdb );
			if ( $det['koko'] || $det['wp_statistics'] || $det['ga4'] ) {
				$out['visits'] = array(
					'label' => __( 'Visite', 'immens-forecast' ),
					'unit'  => '',
				);
			}
		}
		$registry = \ImmensForecast\Sources\SourceRegistry::build();
		$woo      = $registry->get( 'woo' );
		if ( $woo && $woo->is_available() ) {
			$out['revenue'] = array(
				'label' => __( 'Ricavi', 'immens-forecast' ),
				'unit'  => '€',
			);
			$out['orders']  = array(
				'label' => __( 'Ordini', 'immens-forecast' ),
				'unit'  => '',
			);
			$out['items']   = array(
				'label' => __( 'Pezzi', 'immens-forecast' ),
				'unit'  => '',
			);
		}
		return $out;
	}

	/**
	 * Istanza del plugin già caricata: evita doppi require.
	 *
	 * @return void
	 */
	private static function bootstrap() {
		if ( ! class_exists( 'MA_Traffic' ) ) {
			$f = IMMENS_FORECAST_PATH . 'includes/Traffic/TrafficSources.php';
			if ( file_exists( $f ) ) {
				require_once $f;
			}
		}
	}

	/**
	 * Serie normalizzata per la metrica scelta.
	 *
	 * @param string $metric  visits|revenue|orders|items.
	 * @param int    $days    Giorni di storico.
	 * @return array{source:string,series:array,granularity:string}
	 */
	public static function series_for( $metric, $days = 365 ) {
		self::bootstrap();
		global $wpdb;
		$to   = current_time( 'Y-m-d' );
		$from = gmdate( 'Y-m-d', strtotime( $to . ' -' . max( 7, (int) $days ) . ' days' ) );

		if ( 'visits' === $metric ) {
			$source = \MA_Traffic::best_source( $wpdb );
			$series = array();
			$err    = '';
			if ( 'koko' === $source ) {
				$series = \MA_Traffic::daily_koko( $wpdb, $from, $to );
			} elseif ( 'wp_statistics' === $source ) {
				$series = \MA_Traffic::daily_wp_statistics( $wpdb, $from, $to );
			} elseif ( 'ga4' === $source ) {
				if ( ! class_exists( 'ImmensForecast\\Traffic\\Ga4' ) ) {
					$g = IMMENS_FORECAST_PATH . 'includes/Traffic/Ga4.php';
					if ( file_exists( $g ) ) {
						require_once $g;
					}
				}
				if ( class_exists( 'ImmensForecast\\Traffic\\Ga4' ) ) {
					$ga = \ImmensForecast\Traffic\Ga4::daily( 'sessions', $from, $to );
					if ( is_wp_error( $ga ) ) {
						$err = $ga->get_error_message();
					} else {
						$series = $ga;
					}
				}
			}
			return array(
				'source'      => (string) $source,
				'series'      => $series,
				'granularity' => 'day',
				'error'       => $err,
			);
		}

		$registry = \ImmensForecast\Sources\SourceRegistry::build();
		$woo      = $registry->get( 'woo' );
		if ( ! $woo || ! $woo->is_available() ) {
			return array(
				'source'      => '',
				'series'      => array(),
				'granularity' => 'week',
			);
		}
		// Si parte dal giornaliero: la granularità la scegliamo in base alla densità.
		$res = $woo->get_series(
			array(
				'metric'        => $metric,
				'granularity'   => 'day',
				'history_start' => $from,
				'horizon'       => 12,
			)
		);
		if ( is_wp_error( $res ) || empty( $res['dates'] ) ) {
			return array(
				'source'      => 'woo',
				'series'      => array(),
				'granularity' => 'day',
			);
		}

		$daily = array();
		foreach ( $res['dates'] as $i => $d ) {
			$v       = isset( $res['values'][ $i ] ) ? $res['values'][ $i ] : null;
			$daily[] = array(
				'date'  => (string) $d,
				'value' => null === $v ? 0.0 : (float) $v,
			);
		}

		// Con vendite rade, settimane quasi tutte a zero: si aggrega al mese.
		$weeks = self::bucket( $daily, 'week' );
		$nz    = count(
			array_filter(
				array_column( $weeks, 'value' ),
				function ( $v ) {
					return (float) $v > 0;
				}
			)
		);
		if ( $nz >= 15 || count( $daily ) < 120 ) {
			return array(
				'source'      => 'woo',
				'series'      => $weeks,
				'granularity' => 'week',
			);
		}
		return array(
			'source'      => 'woo',
			'series'      => self::bucket( $daily, 'month' ),
			'granularity' => 'month',
		);
	}

	/**
	 * Aggrega una serie giornaliera in settimane (lunedì) o mesi.
	 *
	 * @param array  $daily Serie giornaliera.
	 * @param string $by    week|month.
	 * @return array
	 */
	private static function bucket( array $daily, $by = 'week' ) {
		$out = array();
		foreach ( $daily as $p ) {
			$ts = strtotime( $p['date'] );
			if ( ! $ts ) {
				continue;
			}
			if ( 'month' === $by ) {
				$key = gmdate( 'Y-m-01', $ts );
			} else {
				$dow = (int) gmdate( 'N', $ts );
				$key = gmdate( 'Y-m-d', strtotime( $p['date'] . ' -' . ( $dow - 1 ) . ' days' ) );
			}
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = 0.0;
			}
			$out[ $key ] += (float) $p['value'];
		}
		ksort( $out );
		$series = array();
		foreach ( $out as $d => $v ) {
			$series[] = array(
				'date'  => $d,
				'value' => (float) $v,
			);
		}
		return $series;
	}

	/**
	 * Chiama il modello: previsione futura + verifica sul passato.
	 *
	 * @param array  $series Serie normalizzata.
	 * @param int    $horizon Passi futuri.
	 * @param string $model   Alias del modello.
	 * @return array|null
	 */
	public static function forecast( array $series, $horizon = 12, $model = '28m' ) {
		$values = array();
		foreach ( $series as $p ) {
			$values[] = (float) $p['value'];
		}
		if ( count( $values ) < 20 ) {
			return null;
		}

		$cache_key = 'immens_fcv_' . md5( wp_json_encode( array( end( $series )['date'], $horizon, count( $values ), $model, array_sum( $values ) ) ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$dir = IMMENS_FORECAST_PATH . 'includes/Forecast/Providers/';
		require_once $dir . 'ProviderInterface.php';
		require_once $dir . 'EndpointProvider.php';
		$class = 'ImmensForecast\\Forecast\\Providers\\EndpointProvider';
		if ( ! class_exists( $class ) ) {
			return null;
		}
		$provider = new $class();
		if ( ! $provider->is_available() ) {
			return null;
		}

		$res = $provider->forecast(
			array(
				array(
					'id'     => 's',
					'values' => $values,
				),
			),
			(int) $horizon,
			array( 'model' => $model )
		);
		if ( is_wp_error( $res ) || empty( $res['series'][0] ) ) {
			return null;
		}
		$s   = $res['series'][0];
		$q   = isset( $s['quantiles'] ) ? $s['quantiles'] : array();
		$out = array(
			'median' => isset( $s['median'] ) ? $s['median'] : ( isset( $q['0.5'] ) ? $q['0.5'] : array() ),
			'low'    => isset( $q['0.1'] ) ? $q['0.1'] : array(),
			'high'   => isset( $q['0.9'] ) ? $q['0.9'] : array(),
		);

		$back = max( 4, min( 12, (int) floor( count( $values ) / 3 ) ) );
		if ( count( $values ) >= $back + 10 ) {
			$cut  = array_slice( $values, 0, -$back );
			$bres = $provider->forecast(
				array(
					array(
						'id'     => 's',
						'values' => $cut,
					),
				),
				$back,
				array( 'model' => $model )
			);
			if ( ! is_wp_error( $bres ) && ! empty( $bres['series'][0]['median'] ) ) {
				$out['back'] = array_map( 'floatval', $bres['series'][0]['median'] );
			}
		}

		set_transient( $cache_key, $out, HOUR_IN_SECONDS );
		return $out;
	}

	/**
	 * Grafico: storico continuo, verifica sovrapposta, previsione + banda.
	 *
	 * @param array      $history Serie normalizzata.
	 * @param array|null $fc      Previsione.
	 * @param string     $unit    Suffisso valori.
	 * @return string
	 */
	public static function chart( array $history, $fc = null, $unit = '', array $scenario = array() ) {
		if ( ! $history ) {
			return '';
		}
		$width  = 760;
		$height = 240;
		$hist   = array();
		foreach ( $history as $p ) {
			$hist[] = (float) $p['value'];
		}
		$med     = ( $fc && ! empty( $fc['median'] ) ) ? array_map( 'floatval', $fc['median'] ) : array();
		$med_raw = $med; // copia pre-unshift per i tooltip
		$low     = ( $fc && ! empty( $fc['low'] ) ) ? array_map( 'floatval', $fc['low'] ) : array();
		$high    = ( $fc && ! empty( $fc['high'] ) ) ? array_map( 'floatval', $fc['high'] ) : array();
		$back    = ( $fc && ! empty( $fc['back'] ) ) ? array_map( 'floatval', $fc['back'] ) : array();

		// date future: dall'ultima data nota, un passo per punto
		$med_dates = array();
		$last_date = ! empty( $history ) ? (string) end( $history )['date'] : '';
		$is_month  = strlen( $last_date ) === 10 && '01' === substr( $last_date, 8, 2 );
		$cursor    = $last_date;
		for ( $i = 0, $c = count( $med ); $i < $c; $i++ ) {
			$cursor      = gmdate( 'Y-m-d', strtotime( $cursor . ( $is_month ? ' +1 month' : ' +1 week' ) ) );
			$med_dates[] = $cursor;
		}

		$all = array_merge( $hist, $med, $low, $high );
		$max = max( $all ) * 1.08;
		$min = 0;
		$n   = count( $hist ) + ( $med ? count( $med ) - 1 : 0 );
		if ( $n < 2 ) {
			return '';
		}
		$step  = $width / ( $n - 1 );
		$range = ( $max - $min ) ? ( $max - $min ) : 1;
		$y     = function ( $v ) use ( $min, $max, $height, $range ) {
			return $height - 26 - ( ( $v - $min ) / $range ) * ( $height - 46 );
		};
		$x     = function ( $i ) use ( $step ) {
			return $i * $step;
		};
		$strip = function ( $arr, $offset ) use ( $x, $y ) {
			$pts = array();
			foreach ( $arr as $i => $v ) {
				$pts[] = round( $x( $offset + $i ), 1 ) . ',' . round( $y( $v ), 1 );
			}
			return implode( ' ', $pts );
		};

		$svg = '<svg viewBox="0 0 ' . $width . ' ' . $height . '" class="if-chart" preserveAspectRatio="none">';

		// etichette delle date (inizio, metà, fine)
		$labels_x = array(
			0                  => $history[0]['date'] ?? '',
			(int) ( $n / 2 )   => $history[ (int) ( count( $hist ) / 2 ) ]['date'] ?? '',
			count( $hist ) - 1 => $history[ count( $hist ) - 1 ]['date'] ?? '',
		);

		// griglia orizzontale
		for ( $g = 0; $g <= 3; $g++ ) {
			$gy   = $y( $max * $g / 3 );
			$svg .= sprintf( '<line x1="0" y1="%.1f" x2="%d" y2="%.1f" stroke="#eeece4" stroke-width="1"/>', $gy, $width, $gy );
			$svg .= sprintf( '<text x="2" y="%.1f" font-size="9" fill="#9a9e93">%s</text>', $gy - 3, esc_html( self::num( $max * $g / 3 ) . $unit ) );
		}

		// banda di incertezza (solo futuro)
		if ( $low && $high && count( $low ) === count( $high ) ) {
			$top = array();
			foreach ( $high as $i => $v ) {
				$top[] = round( $x( count( $hist ) - 1 + $i ), 1 ) . ',' . round( $y( (float) $v ), 1 );
			}
			$bottom = array();
			foreach ( array_reverse( $low, true ) as $i => $v ) {
				$bottom[] = round( $x( count( $hist ) - 1 + $i ), 1 ) . ',' . round( $y( (float) $v ), 1 );
			}
			$svg .= '<polygon points="' . implode( ' ', array_merge( $top, $bottom ) ) . '" fill="rgba(57,167,81,.16)"/>';
		}

		// storico
		$svg .= '<polyline fill="none" stroke="#12130f" stroke-width="2" stroke-linejoin="round" points="' . $strip( $hist, 0 ) . '"/>';

		// verifica sovrapposta
		if ( $back && count( $back ) <= count( $hist ) ) {
			$svg .= '<polyline fill="none" stroke="#39a751" stroke-width="1.6" stroke-dasharray="3 3" opacity=".85" points="' . $strip( $back, count( $hist ) - count( $back ) ) . '"/>';
		}

		// previsione
		if ( $med ) {
			$med_plot = $med;
			array_unshift( $med_plot, (float) end( $hist ) );
			$svg .= '<polyline fill="none" stroke="#39a751" stroke-width="2" stroke-dasharray="6 4" points="' . $strip( $med_plot, count( $hist ) - 1 ) . '"/>';
		}

		// scenario simulato
		if ( $scenario ) {
			$sc = array();
			foreach ( $scenario as $p ) {
				$sc[] = (float) ( is_array( $p ) ? $p['value'] : $p );
			}
			array_unshift( $sc, (float) end( $hist ) );
			$svg .= '<polyline fill="none" stroke="#a8730a" stroke-width="1.8" points="' . $strip( $sc, count( $hist ) - 1 ) . '"/>';
		}

		// separatore presente/futuro
		$sx   = round( $x( count( $hist ) - 1 ), 1 );
		$svg .= sprintf( '<line x1="%.1f" y1="6" x2="%.1f" y2="%d" stroke="#d8d5ca" stroke-dasharray="2 3"/>', $sx, $sx, $height - 20 );
		$svg .= sprintf( '<text x="%.1f" y="%d" font-size="9" fill="#9a9e93" text-anchor="middle">oggi</text>', $sx, $height - 6 );

		$svg .= '</svg>';

		// Livello interattivo: una colonna invisibile per punto, con tooltip nativo.
		$hit   = '<div class="if-hit">';
		$dates = array();
		foreach ( $history as $p ) {
			$dates[] = $p['date'];
		}
		$total = $n;
		$pcw   = 100 / max( $total, 1 );
		foreach ( $hist as $i => $v ) {
			$hit .= sprintf(
				'<span class="if-hot" style="left:%.3f%%;width:%.3f%%" title="%s: %s%s"></span>',
				$i * $pcw,
				$pcw,
				esc_attr( $dates[ $i ] ?? '' ),
				esc_attr( self::num( $v ) ),
				esc_attr( $unit )
			);
		}
		// punti futuri: dalla fine dello storico in poi
		foreach ( $med as $j => $v ) {
			$idx  = count( $hist ) - 1 + $j;
			$hit .= sprintf(
				'<span class="if-hot if-hot-future" style="left:%.3f%%;width:%.3f%%" title="%s (previsione): %s%s"></span>',
				$idx * $pcw,
				$pcw,
				esc_attr( $med_dates[ $j ] ?? '' ),
				esc_attr( self::num( $v ) ),
				esc_attr( $unit )
			);
		}
		$hit .= '</div>';

		$legend = '<p class="if-legend">'
			. '<span><i style="background:#12130f"></i>storico</span>'
			. ( $back ? '<span><i style="background:#39a751;opacity:.85"></i>verifica del modello</span>' : '' )
			. '<span><i style="background:#39a751"></i>previsione</span>'
			. ( $low ? '<span><i class="box" style="background:rgba(57,167,81,.16)"></i>intervallo 10-90%</span>' : '' )
			. '</p>';

		return $svg . $hit . $legend;
	}

	/**
	 * Simulatore: applica una crescita (o una variazione stagionale) alla serie
	 * e restituisce i punti risultanti. Calcolo locale, nessuna chiamata al modello.
	 *
	 * @param array $series  Serie normalizzata.
	 * @param float $growth  Crescita percentuale per periodo (es. 2 = +2%).
	 * @param float $shift   Variazione percentuale fissa applicata a tutti i punti.
	 * @return array
	 */
	public static function simulate( array $series, $growth = 0.0, $shift = 0.0 ) {
		$out  = array();
		$g    = 1 + ( (float) $growth / 100 );
		$s    = 1 + ( (float) $shift / 100 );
		$step = 0;
		foreach ( $series as $p ) {
			$factor = pow( $g, $step ) * $s;
			$out[]  = array(
				'date'  => $p['date'],
				'value' => round( (float) $p['value'] * $factor, 2 ),
			);
			++$step;
		}
		return $out;
	}

	/**
	 * Grafico con scenario affiancato: storico + previsione reale + scenario.
	 *
	 * @param array      $history Serie normalizzata.
	 * @param array|null $fc      Previsione del modello.
	 * @param array      $scenario Scenario simulato (stessa lunghezza della previsione).
	 * @param string     $unit    Unità.
	 * @return string
	 */
	public static function chart_with_scenario( array $history, $fc, array $scenario, $unit = '' ) {
		$base = self::chart( $history, $fc, $unit );
		if ( ! $scenario || ! $fc || empty( $fc['median'] ) ) {
			return $base;
		}
		return $base . '<p class="if-legend" style="margin-top:2px"><span><i style="background:#a8730a"></i>scenario simulato</span></p>';
	}

	/**
	 * Formattazione numeri.
	 *
	 * @param float $v Valore.
	 * @return string
	 */
	public static function num( $v ) {
		$v = (float) $v;
		if ( abs( $v ) >= 1000 ) {
			return number_format_i18n( $v, 0 );
		}
		return number_format_i18n( $v, ( (float) (int) $v === (float) $v ) ? 0 : 1 );
	}

	/**
	 * Render.
	 */
	public static function render() {
		self::bootstrap();
		$metrics = self::metrics();
		if ( ! $metrics ) {
			echo '<div class="wrap immens-forecast"><h1>' . esc_html__( 'Andamento', 'immens-forecast' ) . '</h1>';
			echo '<div class="if-empty">' . esc_html__( 'Nessuna sorgente dati disponibile. Installa Koko Analytics, WP Statistics o WooCommerce.', 'immens-forecast' ) . '</div></div>';
			return;
		}

		$metric = isset( $_GET['metric'] ) ? sanitize_key( $_GET['metric'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		if ( ! isset( $metrics[ $metric ] ) ) {
			$metric = array_key_first( $metrics );
		}
		$days = isset( $_GET['days'] ) ? (int) $_GET['days'] : 365; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
		$days = in_array( $days, array( 30, 90, 365 ), true ) ? $days : 365;

		$res     = self::series_for( $metric, $days );
		$series  = $res['series'];
		$unit    = $metrics[ $metric ]['unit'];
		$weekly  = 'week' === $res['granularity'];
		$monthly = 'month' === $res['granularity'];
		$per     = $monthly ? __( 'periodo', 'immens-forecast' ) : ( $weekly ? __( 'settimana', 'immens-forecast' ) : __( 'giorno', 'immens-forecast' ) );
		$per_pl  = $monthly ? __( 'periodi', 'immens-forecast' ) : ( $weekly ? __( 'settimane', 'immens-forecast' ) : __( 'giorni', 'immens-forecast' ) );

		$base = admin_url( 'admin.php?page=' . self::SLUG );

		echo '<div class="wrap immens-forecast">';
		echo '<h1>' . esc_html__( 'Andamento', 'immens-forecast' ) . '</h1>';
		echo '<p class="if-sub">' . esc_html__( 'Scegli il dato e il periodo. Il grafico mostra lo storico, la verifica del modello sul passato e la previsione.', 'immens-forecast' ) . '</p>';

		// selettore metrica
		echo '<div class="if-filters">';
		foreach ( $metrics as $id => $m ) {
			$on = ( $id === $metric );
			printf(
				'<a class="if-chip%s" href="%s">%s</a>',
				$on ? ' is-on' : '',
				esc_url(
					add_query_arg(
						array(
							'metric' => $id,
							'days'   => $days,
						),
						$base
					)
				),
				esc_html( $m['label'] )
			);
		}
		echo '<span style="width:12px"></span>';
		foreach ( array(
			30  => __( '30 giorni', 'immens-forecast' ),
			90  => __( '90 giorni', 'immens-forecast' ),
			365 => __( '12 mesi', 'immens-forecast' ),
		) as $d => $label ) {
			$on = ( $days === $d );
			printf(
				'<a class="if-chip%s" href="%s">%s</a>',
				$on ? ' is-accent' : '',
				esc_url(
					add_query_arg(
						array(
							'metric' => $metric,
							'days'   => $d,
						),
						$base
					)
				),
				esc_html( $label )
			);
		}
		echo '</div>';

		if ( ! $series ) {
			echo '<div class="if-empty">' . esc_html__( 'Nessun dato per questo periodo.', 'immens-forecast' ) . '</div></div>';
			return;
		}

		$non_zero = count(
			array_filter(
				array_column( $series, 'value' ),
				function ( $v ) {
					return (float) $v > 0;
				}
			)
		);
		$total    = array_sum( array_column( $series, 'value' ) );
		$avg      = $total / max( count( $series ), 1 );
		$profile  = \MA_Traffic::monthly_profile( $series );
		$peaks    = \MA_Traffic::peaks( $profile, 2 );
		$week     = \MA_Traffic::weekday_profile( $series );
		$months   = array(
			1 => 'gen',
			'feb',
			'mar',
			'apr',
			'mag',
			'giu',
			'lug',
			'ago',
			'set',
			'ott',
			'nov',
			'dic',
		);
		$names    = array(
			1 => 'lunedì',
			'martedì',
			'mercoledì',
			'giovedì',
			'venerdì',
			'sabato',
			'domenica',
		);

		// KPI
		echo '<div class="if-grid" style="margin-bottom:14px">';
		$kp = array(
			/* translators: %1$s: number of periods, %2$s: unit label. */
			array( __( 'Totale periodo', 'immens-forecast' ), self::num( $total ) . ' ' . $unit, sprintf( _n( '%1$s %2$s', '%1$s %2$s (total)', count( $series ), 'immens-forecast' ), number_format_i18n( count( $series ) ), $per ) ),
			/* translators: %s: unit label such as "ordini". */
			array( __( 'Media', 'immens-forecast' ), self::num( $avg ) . ' ' . $unit, sprintf( __( 'per %s', 'immens-forecast' ), $per ) ),
			array( __( 'Mese più forte', 'immens-forecast' ), $peaks['high'] ? $months[ $peaks['high'][0]['month'] ] : '—', $peaks['high'] ? $peaks['high'][0]['index'] . '% ' . __( 'sopra la media', 'immens-forecast' ) : '' ),
			array( __( 'Giorno più forte', 'immens-forecast' ), $names[ array_search( max( array_column( $week, 'avg' ) ), array_column( $week, 'avg' ), true ) ] ?? '—', '' ),
		);
		foreach ( $kp as $k ) {
			echo '<div class="if-card"><div class="if-label">' . esc_html( $k[0] ) . '</div><div class="if-value">' . esc_html( $k[1] ) . '</div><div class="if-note">' . esc_html( $k[2] ) . '</div></div>';
		}
		echo '</div>';

		// avviso dati radi
		if ( $non_zero < 8 && 'visits' !== $metric ) {
			echo '<div class="notice notice-warning inline" style="border-radius:12px"><p>';
			printf(
				/* translators: %1$d: periods with sales, %2$d: total periods. */
				esc_html__( 'Dati radi: solo %1$d periodi con vendite su %2$d. La previsione è mostrata ma va letta con cautela.', 'immens-forecast' ),
				(int) $non_zero,
				(int) count( $series )
			);
			echo '</p></div>';
		}

		// grafico
		echo '<div class="if-panel">';
		$fc = self::forecast( $series, 12 );

		// simulatore
		$growth = isset( $_GET['growth'] ) ? max( -50, min( 50, (float) $_GET['growth'] ) ) : 0.0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only simulator input.
		$shift  = isset( $_GET['shift'] ) ? max( -50, min( 100, (float) $_GET['shift'] ) ) : 0.0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only simulator input.
		$scen   = array();
		if ( $fc && ! empty( $fc['median'] ) && ( 0.0 !== $growth || 0.0 !== $shift ) ) {
			$last_hist = (float) end( $series )['value'];
			$steps     = count( $fc['median'] );
			for ( $i = 0; $i < $steps; $i++ ) {
				$factor = pow( 1 + $growth / 100, $i + 1 ) * ( 1 + $shift / 100 );
				$scen[] = array( 'value' => round( (float) $fc['median'][ $i ] * $factor, 2 ) );
			}
		}
		echo wp_kses_post( self::chart( $series, $fc, $unit, $scen ) );
		if ( $fc && ! empty( $fc['back'] ) ) {
			$actual = array_slice( array_column( $series, 'value' ), -count( $fc['back'] ) );
			$err    = 0.0;
			$cnt    = 0;
			foreach ( $fc['back'] as $i => $pv ) {
				if ( isset( $actual[ $i ] ) && $actual[ $i ] > 0 ) {
					$err += abs( $pv - $actual[ $i ] ) / $actual[ $i ];
					++$cnt;
				}
			}
			if ( $cnt ) {
				echo '<p class="if-note" style="margin-top:8px">' . sprintf(
					/* translators: %1$d: number of periods, %2$s: average deviation percentage. */
					esc_html__( 'Verifica del modello sui %1$d periodi più recenti: scostamento medio %2$s%%.', 'immens-forecast' ),
					(int) $cnt,
					esc_html( number_format_i18n( $err / $cnt * 100, 1 ) )
				) . '</p>';
			}
		} else {
			echo '<p class="if-note" style="margin-top:8px">' . esc_html__( 'Previsione non disponibile: servono almeno 20 periodi di storico.', 'immens-forecast' ) . '</p>';
		}

		// controlli simulatore
		if ( $fc ) {
			echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="margin-top:14px;padding-top:14px;border-top:1px solid #e6e3da;display:flex;gap:14px;flex-wrap:wrap;align-items:flex-end">';
			echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
			echo '<input type="hidden" name="metric" value="' . esc_attr( $metric ) . '">';
			echo '<input type="hidden" name="days" value="' . esc_attr( (string) $days ) . '">';
			echo '<div><label class="if-label" style="display:block;margin-bottom:4px">' . esc_html__( 'Crescita per periodo', 'immens-forecast' ) . '</label>';
			echo '<input type="number" name="growth" value="' . esc_attr( (string) $growth ) . '" min="-50" max="50" step="1" style="width:90px"> <span class="if-note">%</span></div>';
			echo '<div><label class="if-label" style="display:block;margin-bottom:4px">' . esc_html__( 'Variazione una tantum', 'immens-forecast' ) . '</label>';
			echo '<input type="number" name="shift" value="' . esc_attr( (string) $shift ) . '" min="-50" max="100" step="1" style="width:90px"> <span class="if-note">%</span></div>';
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Simula', 'immens-forecast' ) . '</button>';
			echo '<a class="if-chip" href="' . esc_url(
				add_query_arg(
					array(
						'page'   => self::SLUG,
						'metric' => $metric,
						'days'   => $days,
					),
					admin_url( 'admin.php' )
				)
			) . '">' . esc_html__( 'Azzera', 'immens-forecast' ) . '</a>';
			echo '</form>';
			if ( $scen ) {
				$last_fc = (float) end( $fc['median'] );
				$last_sc = (float) end( $scen )['value'];
				$delta   = $last_fc > 0 ? round( ( $last_sc - $last_fc ) / $last_fc * 100, 1 ) : null;
				echo '<p class="if-note" style="margin-top:10px">';
				printf(
					/* translators: %1$s: last forecast value, %2$s: unit, %3$s: last actual value, %4$s: delta percentage. */
					esc_html__( 'Scenario: ultimo valore previsto %1$s%2$s invece di %3$s%2$s (%4$s). È una simulazione, non una previsione.', 'immens-forecast' ),
					esc_html( self::num( $last_sc ) ),
					esc_html( $unit ),
					esc_html( self::num( $last_fc ) ),
					null === $delta ? '&mdash;' : esc_html( ( $delta > 0 ? '+' : '' ) . $delta . '%' )
				);
				echo '</p>';
			}
		}
		echo '</div>';

		// stagionalità
		echo '<h2>' . esc_html__( 'Quando', 'immens-forecast' ) . '</h2>';
		echo '<div class="if-grid">';
		$high = array();
		foreach ( $peaks['high'] as $p ) {
			$high[] = $months[ $p['month'] ] . ' (' . $p['index'] . '%)';
		}
		$low = array();
		foreach ( $peaks['low'] as $p ) {
			$low[] = $months[ $p['month'] ] . ' (' . $p['index'] . '%)';
		}
		echo '<div class="if-card"><div class="if-label">' . esc_html__( 'Mesi più forti', 'immens-forecast' ) . '</div><div class="if-value" style="font-size:17px">' . esc_html( implode( ' · ', $high ) ) . '</div></div>';
		echo '<div class="if-card"><div class="if-label">' . esc_html__( 'Mesi più deboli', 'immens-forecast' ) . '</div><div class="if-value" style="font-size:17px">' . esc_html( implode( ' · ', $low ) ) . '</div></div>';
		echo '<div class="if-card"><div class="if-label">' . esc_html__( 'Sorgente', 'immens-forecast' ) . '</div><div class="if-value" style="font-size:17px">' . esc_html( 'woo' === $res['source'] ? 'WooCommerce' : ( 'koko' === $res['source'] ? 'Koko Analytics' : ( 'wp_statistics' === $res['source'] ? 'WP Statistics' : 'GA4' ) ) ) . '</div><div class="if-note">' . esc_html( $weekly ? __( 'aggregazione settimanale', 'immens-forecast' ) : __( 'aggregazione giornaliera', 'immens-forecast' ) ) . '</div></div>';
		echo '</div>';

		echo '</div>';
	}
}
