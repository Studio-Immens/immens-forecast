<?php
/**
 * Sorgente Google Analytics 4 tramite API ufficiale (Data API v1beta).
 *
 * Credenziali fornite dall'utente nelle impostazioni del plugin:
 *  - file JSON di un service account con accesso "Visualizzatore" alla proprietà GA4
 *  - property ID numerico (es. 521195329)
 *
 * Nessuna credenziale dell'autore del plugin è inclusa nel pacchetto.
 *
 * @package ImmensForecast
 */

namespace ImmensForecast\Traffic;

defined( 'ABSPATH' ) || exit;

/**
 * Client GA4 minimale: service account JWT -> access token -> runReport.
 */
final class Ga4 {

	const TOKEN_TRANSIENT = 'immens_fc_ga4_token';
	const OPTION          = 'immens_forecast_ga4';

	/**
	 * Credenziali salvate.
	 *
	 * @return array{property_id:string,service_account:string}
	 */
	public static function creds() {
		$o = get_option( self::OPTION, array() );

		$service_account = '';
		if ( isset( $o['service_account_cipher'] ) && '' !== (string) $o['service_account_cipher'] ) {
			// Nuovo formato: JSON del service account cifrato a riposo.
			$crypto = new \ImmensForecast\Forecast\Crypto();
			$plain  = $crypto->has_method() ? $crypto->decrypt( (string) $o['service_account_cipher'] ) : '';
			if ( is_string( $plain ) && '' !== $plain ) {
				$service_account = $plain;
			}
		}
		if ( '' === $service_account && isset( $o['service_account'] ) ) {
			// Formato legacy in chiaro, ancora presente su installazioni esistenti.
			$service_account = (string) $o['service_account'];
		}

		return array(
			'property_id'     => isset( $o['property_id'] ) ? preg_replace( '/\D/', '', (string) $o['property_id'] ) : '',
			'service_account' => $service_account,
		);
	}

	/**
	 * Credenziali configurate e valide.
	 */
	public static function is_configured() {
		$c = self::creds();
		if ( '' === $c['property_id'] || '' === $c['service_account'] ) {
			return false;
		}
		$sa = json_decode( $c['service_account'], true );
		return is_array( $sa ) && ! empty( $sa['client_email'] ) && ! empty( $sa['private_key'] );
	}

	/**
	 * Base64url.
	 *
	 * @param string $data Dati.
	 * @return string
	 */
	private static function b64( $data ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64url encoding required by the JWT spec, not obfuscation.
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * Access token dal service account (cache 50 minuti).
	 *
	 * @return string|\WP_Error
	 */
	public static function access_token() {
		$cached = get_transient( self::TOKEN_TRANSIENT );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		$c  = self::creds();
		$sa = json_decode( $c['service_account'], true );
		if ( ! is_array( $sa ) || empty( $sa['client_email'] ) || empty( $sa['private_key'] ) ) {
			return new \WP_Error( 'ga4_creds', __( 'Credenziali del service account non valide.', 'immens-forecast' ) );
		}

		$now      = time();
		$header   = self::b64(
			wp_json_encode(
				array(
					'alg' => 'RS256',
					'typ' => 'JWT',
				)
			)
		);
		$claim    = self::b64(
			wp_json_encode(
				array(
					'iss'   => $sa['client_email'],
					'scope' => 'https://www.googleapis.com/auth/analytics.readonly',
					'aud'   => 'https://oauth2.googleapis.com/token',
					'iat'   => $now,
					'exp'   => $now + 3600,
				)
			)
		);
		$unsigned = $header . '.' . $claim;

		$key = openssl_pkey_get_private( $sa['private_key'] );
		if ( ! $key ) {
			return new \WP_Error( 'ga4_key', __( 'Chiave privata non leggibile.', 'immens-forecast' ) );
		}
		$sig = '';
		if ( ! openssl_sign( $unsigned, $sig, $key, OPENSSL_ALGO_SHA256 ) ) {
			return new \WP_Error( 'ga4_sign', __( 'Firma JWT fallita.', 'immens-forecast' ) );
		}
		$jwt = $unsigned . '.' . self::b64( $sig );

		$res = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 30,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $body['access_token'] ) ) {
			return new \WP_Error( 'ga4_token', __( 'Google non ha restituito un token.', 'immens-forecast' ) . ' ' . substr( wp_remote_retrieve_body( $res ), 0, 200 ) );
		}
		set_transient( self::TOKEN_TRANSIENT, $body['access_token'], 3000 );
		return $body['access_token'];
	}

	/**
	 * Serie giornaliera (sessions o totalUsers).
	 *
	 * @param string $metric sessions|totalUsers.
	 * @param string $from   Y-m-d.
	 * @param string $to     Y-m-d.
	 * @return array|\WP_Error [{date,value}]
	 */
	public static function daily( $metric = 'sessions', $from = '', $to = '' ) {
		$c = self::creds();
		if ( ! self::is_configured() ) {
			return new \WP_Error( 'ga4_not_configured', __( 'GA4 non configurato.', 'immens-forecast' ) );
		}
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}
		if ( ! $from || ! $to ) {
			$to   = gmdate( 'Y-m-d' );
			$from = gmdate( 'Y-m-d', strtotime( $to . ' -365 days' ) );
		}

		$url = 'https://analyticsdata.googleapis.com/v1beta/properties/' . $c['property_id'] . ':runReport';
		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 45,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'dateRanges' => array(
							array(
								'startDate' => $from,
								'endDate'   => $to,
							),
						),
						'metrics'    => array( array( 'name' => $metric ) ),
						'dimensions' => array( array( 'name' => 'date' ) ),
						'limit'      => 100000,
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! isset( $body['rows'] ) ) {
			return new \WP_Error( 'ga4_api', sprintf( 'GA4 HTTP %d: %s', $code, substr( wp_remote_retrieve_body( $res ), 0, 250 ) ) );
		}

		$out = array();
		foreach ( $body['rows'] as $row ) {
			$d = (string) $row['dimensionValues'][0]['value']; // YYYYMMDD
			if ( strlen( $d ) === 8 ) {
				$d = substr( $d, 0, 4 ) . '-' . substr( $d, 4, 2 ) . '-' . substr( $d, 6, 2 );
			}
			$out[] = array(
				'date'  => $d,
				'value' => (float) $row['metricValues'][0]['value'],
			);
		}
		usort(
			$out,
			function ( $a, $b ) {
				return strcmp( $a['date'], $b['date'] );
			}
		);
		return $out;
	}

	/**
	 * Precompila il property ID dalla configurazione di Site Kit, se presente.
	 * Legge solo un identificativo pubblico, non le credenziali.
	 *
	 * @return string
	 */
	public static function property_from_sitekit() {
		$raw = get_option( 'googlesitekit_analytics-4_settings' );
		if ( ! is_array( $raw ) || empty( $raw['propertyID'] ) ) {
			return '';
		}
		return (string) $raw['propertyID'];
	}
}
