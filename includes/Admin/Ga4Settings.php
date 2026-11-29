<?php
/**
 * Impostazioni GA4: service account + property ID, con test di connessione.
 *
 * @package ImmensForecast
 */

namespace ImmensForecast\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Pagina di configurazione della sorgente Google Analytics 4.
 */
final class Ga4Settings {

	const SLUG = 'immens-forecast-ga4';

	/**
	 * Registra la pagina.
	 */
	public static function register() {
		add_action( 'admin_post_immens_forecast_ga4_save', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Salvataggio.
	 */
	public static function handle() {
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Permessi insufficienti.', 'immens-forecast' ) );
		}
		check_admin_referer( 'immens_forecast_ga4_save' );

		$property = isset( $_POST['property_id'] ) ? preg_replace( '/\D/', '', wp_unslash( (string) $_POST['property_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check_admin_referer() above.
		$json     = isset( $_POST['service_account'] ) ? trim( wp_unslash( (string) $_POST['service_account'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by check_admin_referer() above.

		$clean = array(
			'property_id'            => $property,
			'service_account'        => '',
			'service_account_cipher' => '',
		);
		$error = '';
		if ( '' !== $json ) {
			$decoded = json_decode( $json, true );
			if ( ! is_array( $decoded ) || empty( $decoded['client_email'] ) || empty( $decoded['private_key'] ) ) {
				$error = __( 'Il JSON non è una chiave di service account valida (servono client_email e private_key).', 'immens-forecast' );
			} else {
				// Il JSON contiene una chiave privata RSA: la salviamo cifrata,
				// come già facciamo per il token dell'endpoint. In chiaro finirebbe
				// in ogni dump del DB e in ogni backup.
				$payload = wp_json_encode( $decoded );
				$crypto  = new \ImmensForecast\Forecast\Crypto();
				if ( $crypto->has_method() ) {
					$clean['service_account_cipher'] = $crypto->encrypt( $payload );
				} else {
					$clean['service_account'] = $payload;
				}
			}
		} else {
			$existing                        = get_option( 'immens_forecast_ga4', array() );
			$clean['service_account']        = isset( $existing['service_account'] ) ? (string) $existing['service_account'] : '';
			$clean['service_account_cipher'] = isset( $existing['service_account_cipher'] ) ? (string) $existing['service_account_cipher'] : '';
		}
		if ( isset( $_POST['clear_key'] ) && '' === $json ) {
			$clean['service_account']        = '';
			$clean['service_account_cipher'] = '';
		}

		update_option( 'immens_forecast_ga4', $clean );
		delete_transient( 'immens_fc_ga4_token' );

		$args = array(
			'page'  => self::SLUG,
			'saved' => '' === $error ? '1' : '0',
		);
		if ( $error ) {
			$args['msg'] = rawurlencode( $error );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Render.
	 */
	public static function render() {
		if ( ! class_exists( 'ImmensForecast\\Traffic\\Ga4' ) ) {
			$f = IMMENS_FORECAST_PATH . 'includes/Traffic/Ga4.php';
			if ( file_exists( $f ) ) {
				require_once $f;
			}
		}
		$creds      = class_exists( 'ImmensForecast\\Traffic\\Ga4' ) ? \ImmensForecast\Traffic\Ga4::creds() : array(
			'property_id'     => '',
			'service_account' => '',
		);
		$configured = class_exists( 'ImmensForecast\\Traffic\\Ga4' ) && \ImmensForecast\Traffic\Ga4::is_configured();
		$sk         = class_exists( 'ImmensForecast\\Traffic\\Ga4' ) ? \ImmensForecast\Traffic\Ga4::property_from_sitekit() : '';

		echo '<div class="wrap immens-forecast">';
		echo '<h1>' . esc_html__( 'Google Analytics 4', 'immens-forecast' ) . '</h1>';
		echo '<p class="if-sub">' . esc_html__( 'Collega la tua proprietà GA4. Serve solo se non usi Koko Analytics o WP Statistics: quelle sorgenti funzionano senza configurazione.', 'immens-forecast' ) . '</p>';

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only flash messages after a redirect.
		if ( isset( $_GET['saved'] ) ) {
			if ( '1' === (string) $_GET['saved'] ) {
				echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Impostazioni salvate.', 'immens-forecast' ) . '</p></div>';
			} else {
				echo '<div class="notice notice-error inline"><p>' . esc_html( isset( $_GET['msg'] ) ? rawurldecode( (string) $_GET['msg'] ) : __( 'Salvataggio non riuscito.', 'immens-forecast' ) ) . '</p></div>';
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( $configured ) {
			$test = \ImmensForecast\Traffic\Ga4::daily( 'sessions' );
			if ( is_wp_error( $test ) ) {
				/* translators: %s: error message returned by the Google API. */
				echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( __( 'Configurato ma non funzionante: %s', 'immens-forecast' ), $test->get_error_message() ) ) . '</p></div>';
			} else {
				/* translators: %d: number of days returned by the GA4 report. */
				echo '<div class="notice notice-success inline"><p>' . esc_html( sprintf( __( 'Connesso: %d giorni di dati letti dalla proprietà.', 'immens-forecast' ), count( $test ) ) ) . '</p></div>';
			}
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="immens_forecast_ga4_save">';
		wp_nonce_field( 'immens_forecast_ga4_save' );

		echo '<table class="form-table" role="presentation"><tbody>';

		echo '<tr><th scope="row"><label for="if-property">' . esc_html__( 'Property ID', 'immens-forecast' ) . '</label></th><td>';
		echo '<input type="text" id="if-property" name="property_id" class="regular-text" value="' . esc_attr( $creds['property_id'] ) . '" placeholder="123456789">';
		echo '<p class="description">' . esc_html__( 'Solo le cifre, da GA4 → Amministrazione → Impostazioni proprietà.', 'immens-forecast' ) . '</p>';
		if ( $sk ) {
			/* translators: %s: GA4 property ID detected from Site Kit. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Site Kit indica la proprietà %s: puoi usarla.', 'immens-forecast' ), $sk ) ) . '</p>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row"><label for="if-sa">' . esc_html__( 'Chiave del service account (JSON)', 'immens-forecast' ) . '</label></th><td>';
		echo '<textarea id="if-sa" name="service_account" rows="8" class="large-text code" placeholder=\'{"type":"service_account","client_email":"...","private_key":"-----BEGIN PRIVATE KEY-----..."}\'></textarea>';
		echo '<p class="description">' . esc_html__( 'Incolla il JSON scaricato da Google Cloud. L\'email del service account va aggiunta in GA4 con ruolo Visualizzatore.', 'immens-forecast' ) . '</p>';
		if ( ! empty( $creds['service_account'] ) ) {
			echo '<p class="description">' . esc_html__( 'Una chiave è già salvata. Lascia vuoto per non modificarla.', 'immens-forecast' ) . '</p>';
			echo '<label><input type="checkbox" name="clear_key" value="1"> ' . esc_html__( 'Rimuovi la chiave salvata', 'immens-forecast' ) . '</label>';
		}
		echo '</td></tr>';

		echo '</tbody></table>';
		submit_button( __( 'Salva e verifica', 'immens-forecast' ) );
		echo '</form>';

		echo '<h2>' . esc_html__( 'Come ottenere la chiave', 'immens-forecast' ) . '</h2>';
		echo '<ol style="font-size:13.5px;color:#2f3229;max-width:760px">';
		echo '<li>' . esc_html__( 'Google Cloud Console → crea o scegli un progetto e abilita "Google Analytics Data API".', 'immens-forecast' ) . '</li>';
		echo '<li>' . esc_html__( 'IAM e amministrazione → Service account → crea → chiavi → JSON → scarica.', 'immens-forecast' ) . '</li>';
		echo '<li>' . esc_html__( 'GA4 → Amministrazione → Accesso alla proprietà → aggiungi l\'email del service account come Visualizzatore.', 'immens-forecast' ) . '</li>';
		echo '</ol>';

		echo '</div>';
	}
}
