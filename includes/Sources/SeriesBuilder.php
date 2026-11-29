<?php
/**
 * Builds the normalized source payload shared by all sources.
 *
 * @package ImmensForecast
 */

namespace ImmensForecast\Sources;

defined( 'ABSPATH' ) || exit;

/**
 * Dates, values and `dow` covariates for history + horizon.
 */
final class SeriesBuilder {

	/**
	 * Build the payload.
	 *
	 * @param array  $points      Point list ( d, v ).
	 * @param string $granularity day|week.
	 * @param int    $horizon     Future steps.
	 * @param string $id          Series id.
	 * @return array
	 */
	public static function build( array $points, string $granularity, int $horizon, string $id = 'series' ): array {
		$granularity = ( 'week' === $granularity ) ? 'week' : 'day';
		$horizon     = max( 0, $horizon );

		$dates  = array();
		$values = array();
		foreach ( $points as $point ) {
			$dates[]  = (string) $point['d'];
			$values[] = ( isset( $point['v'] ) && is_numeric( $point['v'] ) ) ? (float) $point['v'] : null;
		}

		$future = empty( $dates ) ? array() : self::future_dates( (string) end( $dates ), $granularity, $horizon );

		$dow = array();
		foreach ( array_merge( $dates, $future ) as $date ) {
			// strtotime( 'Y-m-d' ) interpreta la mezzanotte nel fuso del sito:
			// convertita con gmdate() slitta al giorno precedente in ogni fuso a
			// est di UTC, sfasando il giorno della settimana (dow) di uno.
			try {
				$utc   = new \DateTimeImmutable( (string) $date, new \DateTimeZone( 'UTC' ) );
				$dow[] = (int) $utc->format( 'w' );
			} catch ( \Exception $e ) {
				$dow[] = 0;
			}
		}

		return array(
			'id'               => $id,
			'metric'           => $id,
			'granularity'      => $granularity,
			'dates'            => $dates,
			'values'           => $values,
			'future_dates'     => $future,
			'past_covariates'  => array( 'dow' => array_slice( $dow, 0, count( $dates ) ) ),
			'known_covariates' => array( 'dow' => $dow ),
		);
	}

	/**
	 * Future dates after a last known date.
	 *
	 * @param string $last_date   Last history date.
	 * @param string $granularity day|week.
	 * @param int    $horizon     Steps.
	 * @return string[]
	 */
	public static function future_dates( string $last_date, string $granularity, int $horizon ): array {
		$step_days = ( 'week' === $granularity ) ? 7 : 1;
		$out       = array();

		// strtotime( $cursor . ' +1 day' ) non avanza su tutte le build di PHP
		// (il singolare "day" non viene sempre interpretato) e produceva date
		// ripetute. DateTime::modify è deterministico.
		try {
			$cursor = new \DateTimeImmutable( $last_date, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return $out;
		}

		for ( $i = 0; $i < $horizon; $i++ ) {
			$cursor = $cursor->modify( '+' . $step_days . ' days' );
			$out[]  = $cursor->format( 'Y-m-d' );
		}
		return $out;
	}
}
