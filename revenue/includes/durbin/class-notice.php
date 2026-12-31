<?php
/**
 * Optional WowRevenue milestone banner.
 *
 * @package Durbin
 */

namespace Revenue\Includes\Durbin;

defined( 'ABSPATH' ) || exit;

/** Optional WowRevenue milestone banner. */
final class Notice {
	/**
	 * Host settings.
	 *
	 * @var array
	 */
	private $config;

	/**
	 * Keep rendering in sync with the assets selected for this page.
	 *
	 * @var string|false|null
	 */
	private $enqueued_prompt;

	/**
	 * Heading, text and image of the milestone selected with the banner.
	 *
	 * @var array
	 */
	private $milestone = array();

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
		// WowRevenue clears admin_notices and moves its own banner into the app.
		if ( $this->own_screen() ) {
			add_action( 'revenue_before_dashboard', array( $this, 'render' ) );
		} elseif ( self::shared_screen() ) {
			add_action( 'admin_notices', array( $this, 'render' ) );
		}
		add_action( 'wp_ajax_revenue_durbin_notice', array( $this, 'respond' ) );
	}

	/**
	 * Select the consent prompt for this screen.
	 *
	 * @return string|false 'notice', 'onboarding' or false when no prompt is eligible.
	 */
	private function prompt() {
		$own = $this->own_screen();
		if ( is_network_admin() || ! current_user_can( 'manage_options' ) || ( ! $own && ! self::shared_screen() ) ) {
			return false;
		}
		$slug  = $this->config['slug'];
		$state = State::read();
		if ( null === $state ) {
			return false;
		}
		$hosts           = State::hosts( $own ? $slug : '' );
		$this->milestone = $hosts[ $slug ]['milestone'] ?? array();
		$plugin          = $state['plugins'][ $slug ] ?? array();
		if ( ! $this->milestone || $hosts[ $slug ]['deferred'] ) {
			return $own && null === State::status_for( $plugin, 'onboarding' ) ? 'onboarding' : false;
		}
		$this->milestone['retry'] = State::recovery_key( $plugin );
		if ( $own ) {
			return null !== State::variant( $slug ) ? 'notice' : false;
		}

		// Shared screens show only the first eligible WPXPO host that can save a variant.
		$eligible = array();
		foreach ( $hosts as $key => $host ) {
			if ( $host['deferred'] ) {
				continue;
			}
			// Modern hosts check their own consent and retry rules before returning a milestone.
			if ( empty( $host['milestone'] ) && null !== State::status_for( $state['plugins'][ $key ] ?? array(), 'notice' ) ) {
				continue;
			}
			$eligible[ $key ] = array( $host['priority'], $key );
		}
		asort( $eligible );
		foreach ( array_keys( $eligible ) as $key ) {
			$ready = $hosts[ $key ]['variant_ready'] ?? null;
			if ( isset( $state['plugins'][ $key ]['variant'] ) || ( is_callable( $ready ) ? $ready() : null !== State::variant( $key ) ) ) {
				return $key === $slug ? 'notice' : false;
			}
		}
		return false;
	}

	/**
	 * Read the admin page slug, excluding plugin subpages from shared screens.
	 */
	private static function admin_page() {
		return sanitize_text_field( wp_unslash( $_GET['page'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin screen selection.
	}

	/** Limit shared placement to the site Dashboard and Installed Plugins. */
	public static function shared_screen(): bool {
		global $pagenow;
		return in_array( $pagenow, array( 'index.php', 'plugins.php' ), true ) && '' === self::admin_page() && ! is_network_admin();
	}

	/** Check whether this is the host's own dashboard screen. */
	private function own_screen() {
		global $pagenow;
		return 'admin.php' === $pagenow && self::admin_page() === $this->config['dashboard_page'];
	}

	/**
	 * Keep consent in sync during onboarding, even while its banner is deferred.
	 */
	public function assets() {
		$this->enqueued_prompt = $this->prompt();
		if ( ! $this->enqueued_prompt ) {
			return;
		}
		$url = $this->config['assets_url'];
		wp_enqueue_script( 'revenue-durbin-notice', $url . 'notice.js', array(), $this->config['version'], true );
		if ( 'notice' === $this->enqueued_prompt ) {
			wp_enqueue_style( 'revenue-durbin-notice', $url . 'notice.css', array(), $this->config['version'] );
		}
	}

	/**
	 * Print the scoped admin prompt.
	 */
	public function render() {
		if ( 'notice' !== ( $this->enqueued_prompt ?? $this->prompt() ) ) {
			return;
		}
		// The dashboard app moves the notice below its header, so it starts hidden there.
		$own  = $this->own_screen();
		$name = $this->config['name'];
		$copy = $this->milestone;
		// Count only for the banner being shown.
		$title = isset( $copy['headline'] ) ? $copy['headline']() : '';
		?>
		<div class="notice notice-info revenue-durbin-notice<?php echo $own ? ' inline' : ''; ?>" role="region" aria-labelledby="revenue-durbin-title" data-wpxpo-durbin="<?php echo esc_attr( $this->config['slug'] ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'revenue_durbin_notice' ) ); ?>" data-retry="<?php echo esc_attr( $copy['retry'] ); ?>"<?php echo $own ? ' data-revenue-slot hidden' : ''; ?>>
			<div class="revenue-durbin-main">
				<?php if ( $copy['image'] ) : ?>
					<div class="revenue-durbin-art"><img src="<?php echo esc_url( $copy['image'] ); ?>" width="112" height="104" alt="" /></div>
				<?php endif; ?>
				<div class="revenue-durbin-ask">
					<div class="revenue-durbin-copy">
						<?php if ( ! empty( $this->config['icon_url'] ) ) : ?>
							<img class="revenue-durbin-icon" src="<?php echo esc_url( $this->config['icon_url'] ); ?>" width="40" height="40" alt="" />
						<?php endif; ?>
						<h2 id="revenue-durbin-title"><?php echo wp_kses( $title ? $title : $copy['title'], array( 'span' => array() ) ); ?></h2>
						<p><?php echo esc_html( $copy['text'] ); ?></p>
						<?php if ( $copy['retry'] ) : ?>
							<p><strong><?php esc_html_e( 'We couldn’t confirm your earlier request. Check the email address before trying again. WPXPO may receive the same information twice.', 'revenue' ); ?></strong></p>
						<?php endif; ?>
					</div>
					<form class="revenue-durbin-form" method="post" novalidate>
						<div class="revenue-durbin-row">
							<label class="revenue-durbin-field">
								<span><?php esc_html_e( 'Send to', 'revenue' ); ?></span>
								<input type="email" name="email" autocomplete="email" aria-describedby="revenue-durbin-error" value="<?php echo esc_attr( wp_get_current_user()->user_email ); ?>" />
							</label>
							<button type="submit" class="revenue-durbin-allow" data-sending="<?php esc_attr_e( 'Sending…', 'revenue' ); ?>" data-retry="<?php esc_attr_e( 'Try again', 'revenue' ); ?>"><?php esc_html_e( 'Keep me updated', 'revenue' ); ?></button>
						</div>
						<p id="revenue-durbin-error" class="revenue-durbin-error" role="alert" hidden data-invalid="<?php esc_attr_e( 'Enter a full email address, like name@yourstore.com.', 'revenue' ); ?>" data-failed="<?php esc_attr_e( 'That didn’t go through. Your email is still here, so just try again.', 'revenue' ); ?>"></p>
						<p class="revenue-durbin-shares">
							<?php
							echo wp_kses(
								strtr(
									/* translators: Keep the <toggle> and <policy> tags. The first opens the list of shared details, the second links to the privacy policy. */
									__( 'Also shares your name and site details with WPXPO, never customer or order data. <toggle>See what’s shared</toggle> or read the <policy>privacy policy</policy>.', 'revenue' ),
									array(
										'<toggle>'  => '<button type="button" class="revenue-durbin-toggle" aria-expanded="false" aria-controls="revenue-durbin-fields" data-hide="' . esc_attr__( 'Hide what’s shared', 'revenue' ) . '">',
										'</toggle>' => '</button>',
										'<policy>'  => '<a href="' . esc_url( \Revenue\Includes\Utils\External_Urls::wpxpo( '/policy/data-collection/' ) ) . '" target="_blank" rel="noopener noreferrer">',
										'</policy>' => '</a>',
									)
								),
								array(
									'button' => array_fill_keys( array( 'type', 'class', 'aria-expanded', 'aria-controls', 'data-hide' ), true ),
									'a'      => array_fill_keys( array( 'href', 'target', 'rel' ), true ),
								)
							);
							?>
						</p>
					</form>
				</div>
				<div class="revenue-durbin-done" hidden>
					<h2 tabindex="-1"><?php esc_html_e( 'You’re on the list', 'revenue' ); ?></h2>
					<p>
						<?php
						/* translators: 1: plugin name, 2: email address. */
						printf( esc_html__( 'Important %1$s updates will go to %2$s.', 'revenue' ), esc_html( $name ), '<strong></strong>' );
						?>
					</p>
				</div>
				<button type="button" class="revenue-durbin-close" data-decision="decline" aria-label="<?php esc_attr_e( 'Dismiss without sharing', 'revenue' ); ?>" data-done="<?php esc_attr_e( 'Close', 'revenue' ); ?>">
					<svg width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><path d="M3 3l10 10M13 3L3 13" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" /></svg>
				</button>
			</div>
			<div id="revenue-durbin-fields" class="revenue-durbin-fields" hidden>
				<dl>
					<div>
						<dt><?php esc_html_e( 'About you', 'revenue' ); ?></dt>
						<dd><?php esc_html_e( 'The email address above and your name', 'revenue' ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'About your site', 'revenue' ); ?></dt>
						<dd><?php esc_html_e( 'Site URL, server IP address and active theme', 'revenue' ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Your plugins', 'revenue' ); ?></dt>
						<dd><?php esc_html_e( 'Names of installed plugins, active and inactive', 'revenue' ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'About this request', 'revenue' ); ?></dt>
						<dd>
							<?php
							/* translators: %s: plugin name. */
							printf( esc_html__( 'That it came from %s, with the prompt and test group you saw', 'revenue' ), esc_html( $name ) );
							?>
						</dd>
					</div>
				</dl>
				<p><?php esc_html_e( 'Sent once to wpxpo.com when you press Keep me updated. We use site details to decide what to build next.', 'revenue' ); ?></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Validate and handle an explicit AJAX action.
	 */
	public function respond() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'revenue_durbin_notice', 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		$decision = sanitize_text_field( wp_unslash( $_POST['decision'] ?? '' ) );
		if ( ! isset( $_POST['decision'] ) || $decision !== $_POST['decision'] || ! in_array( $decision, array( 'allow', 'decline' ), true ) ) {
			wp_send_json_error( null, 400 );
		}
		$email = null;
		if ( 'allow' === $decision ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Client::consent() validates the exact address with is_email() before saving.
			$email = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? trim( wp_unslash( $_POST['email'] ) ) : '';
		}
		$retry  = sanitize_text_field( wp_unslash( $_POST['retry'] ?? '' ) );
		$result = ( new Client( $this->config ) )->consent( $decision, 'notice', $email, $retry );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result, $result->get_error_data()['status'] );
		}
		wp_send_json_success( $result );
	}
}
