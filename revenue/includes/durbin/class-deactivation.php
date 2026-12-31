<?php
/**
 * Optional, explicit feedback before following the WordPress deactivate link.
 *
 * @package Durbin
 */

namespace Revenue\Includes\Durbin;

defined( 'ABSPATH' ) || exit;

/** Optional, explicit feedback before following the WordPress deactivate link. */
final class Deactivation {
	/**
	 * Host settings.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Bind this handler to its host.
	 *
	 * @param array $config Host settings.
	 */
	public function __construct( $config ) {
		$this->config = $config;
	}

	/**
	 * Register admin hooks including authenticated AJAX.
	 */
	public function hooks() {
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_footer', array( $this, 'render' ) );
		add_action( 'wp_ajax_revenue_durbin_deactivate', array( $this, 'respond' ) );
	}

	/**
	 * Check whether this admin screen should display the prompt.
	 */
	private function visible() {
		global $pagenow;
		return 'plugins.php' === $pagenow && current_user_can( 'manage_options' ) && current_user_can( 'deactivate_plugin', $this->config['basename'] ) && null !== State::read();
	}

	/**
	 * Load plain assets only where the prompt can appear.
	 */
	public function assets() {
		if ( $this->visible() ) {
			$url = $this->config['assets_url'];
			wp_enqueue_style( 'revenue-durbin-deactivate', $url . 'deactivation.css', array(), (string) filemtime( __DIR__ . '/assets/deactivation.css' ) );
			wp_enqueue_script( 'revenue-durbin-deactivate', $url . 'deactivation.js', array(), $this->config['version'], true );
		}
	}

	/**
	 * Map stable feedback identifiers to localized labels.
	 */
	private function reasons() {
		return array(
			'not-working'            => __( 'The plugin is not working', 'revenue' ),
			'limited-features'       => __( 'Limited features on the free version', 'revenue' ),
			'better-plugin'          => __( 'I found a better plugin', 'revenue' ),
			'temporary-deactivation' => __( "It's a temporary deactivation", 'revenue' ),
			'stop-working'           => __( 'Suddenly stopped working', 'revenue' ),
			'conflict'               => __( 'Conflicting with a plugin/theme', 'revenue' ),
		);
	}

	/**
	 * Map reasons that take a follow-up answer to their prompts.
	 */
	private function details() {
		$broken = __( 'What happened? Tell us and we will look into it.', 'revenue' );
		return array(
			'not-working'   => $broken,
			'stop-working'  => $broken,
			'better-plugin' => __( 'Which plugin?', 'revenue' ),
			'conflict'      => __( 'Which plugin or theme?', 'revenue' ),
		);
	}

	/**
	 * Print the scoped admin prompt.
	 */
	public function render() {
		if ( ! $this->visible() ) {
			return;
		}
		$details = $this->details();
		?>
		<dialog id="revenue-durbin-deactivate" aria-labelledby="revenue-durbin-deactivate-title"
			data-plugin="<?php echo esc_attr( $this->config['basename'] ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'revenue_durbin_deactivate' ) ); ?>">
			<div class="revenue-durbin-art">
				<img src="<?php echo esc_url( $this->config['assets_url'] . 'farewell-tag.webp' ); ?>" width="512" height="768" alt="" />
			</div>
			<form method="dialog">
				<button type="button" class="button-link" data-close aria-label="<?php esc_attr_e( 'Close', 'revenue' ); ?>">✕</button>
				<h2 id="revenue-durbin-deactivate-title"><?php esc_html_e( 'Sorry to see you go', 'revenue' ); ?> <span aria-hidden="true">😢</span></h2>
				<fieldset>
					<legend><?php esc_html_e( 'What went wrong? Takes 5 seconds, and our team reads every answer.', 'revenue' ); ?></legend>
					<?php foreach ( $this->reasons() as $id => $text ) : ?>
						<label><input type="radio" name="reason" value="<?php echo esc_attr( $id ); ?>" required><?php echo esc_html( $text ); ?></label>
						<?php if ( isset( $details[ $id ] ) ) : ?>
							<input type="text" data-details="<?php echo esc_attr( $id ); ?>" hidden maxlength="500"
								aria-label="<?php echo esc_attr( $details[ $id ] ); ?>" placeholder="<?php echo esc_attr( $details[ $id ] ); ?>">
						<?php endif; ?>
					<?php endforeach; ?>
				</fieldset>
				<p class="revenue-durbin-note">
					<?php esc_html_e( 'Send & Deactivate shares your answer, account email and site info', 'revenue' ); ?>
					<button type="button" class="revenue-durbin-info" aria-label="<?php esc_attr_e( 'What information is shared?', 'revenue' ); ?>" aria-controls="revenue-durbin-deactivate-fields" aria-expanded="false">ⓘ</button>
					<span id="revenue-durbin-deactivate-fields" role="tooltip" hidden><?php esc_html_e( 'Your answer, account email, name, site URL, active theme, installed plugins (active and inactive), server IP address, plugin identifier, prompt and test group, sent to WPXPO (wpxpo.com). WPXPO may send you a follow-up email.', 'revenue' ); ?></span>
					<?php esc_html_e( 'with WPXPO, so we can look into it.', 'revenue' ); ?>
					<a href="<?php echo esc_url( \Revenue\Includes\Utils\External_Urls::wpxpo( '/policy/data-collection/' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'revenue' ); ?></a>
				</p>
				<div class="revenue-durbin-actions">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Send & Deactivate', 'revenue' ); ?></button>
					<button type="button" class="button" data-cancel><?php esc_html_e( 'Cancel', 'revenue' ); ?></button>
					<button type="button" class="button-link" data-skip><?php esc_html_e( 'Skip & Deactivate', 'revenue' ); ?></button>
				</div>
			</form>
			<div class="revenue-durbin-loading" role="status" tabindex="-1" hidden>
				<span class="revenue-durbin-spinner" aria-hidden="true"></span>
				<strong id="revenue-durbin-loading-title">
					<?php
					/* translators: %s: plugin name. */
					printf( esc_html__( 'Deactivating %s…', 'revenue' ), esc_html( $this->config['name'] ) );
					?>
				</strong>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Validate and handle an explicit AJAX action.
	 */
	public function respond() {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'deactivate_plugin', $this->config['basename'] ) || ! check_ajax_referer( 'revenue_durbin_deactivate', 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		$decision = sanitize_text_field( wp_unslash( $_POST['decision'] ?? '' ) );
		$reason   = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );
		if ( 'send' !== $decision || 'send' !== $_POST['decision'] || ! isset( $this->reasons()[ $reason ] ) || $reason !== $_POST['reason'] ) {
			wp_send_json_error( null, 400 );
		}
		$details = isset( $this->details()[ $reason ] )
			? sanitize_text_field( wp_unslash( $_POST['reason_details'] ?? '' ) ) : '';
		$result  = ( new Client( $this->config ) )->feedback( $reason, $details );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result, $result->get_error_data()['status'] );
		}
		wp_send_json_success();
	}
}
