<?php
/**
 * Explicit, one-shot WPXPO requests.
 *
 * @package Durbin
 */

namespace Revenue\Includes\Durbin;

defined( 'ABSPATH' ) || exit;

/** Explicit, one-shot WPXPO requests. */
final class Client {
	/**
	 * Host identifier.
	 *
	 * @var string
	 */
	private $slug;

	/**
	 * Bind this handler to its host.
	 *
	 * @param array $config Host settings.
	 */
	public function __construct( $config ) {
		$this->slug = $config['slug'];
	}

	/**
	 * Process an explicit decision after the handler checks its nonce.
	 *
	 * @param string      $decision Allow or decline.
	 * @param string      $source Interface that prompted the choice.
	 * @param string|null $email Address confirmed in the banner. Setup uses the account address.
	 * @param string      $retry Interrupted attempt shown on the submitting form.
	 * @return array|\WP_Error Confirmed decision or a local failure.
	 */
	public function consent( $decision, $source, $email = null, $retry = '' ) {
		if ( ! current_user_can( 'manage_options' ) ||
			! in_array( $decision, array( 'allow', 'decline' ), true ) ||
			! in_array( $source, array( 'notice', 'onboarding' ), true ) ) {
			return new \WP_Error( 'durbin_invalid', __( 'Invalid consent request.', 'revenue' ), array( 'status' => 403 ) );
		}
		if ( 'allow' === $decision && 'notice' === $source && ( ! is_string( $email ) || ! is_email( $email ) ) ) {
			return new \WP_Error( 'durbin_email', __( 'Enter a full email address, like name@yourstore.com.', 'revenue' ), array( 'status' => 400 ) );
		}

		// Commit the prompt choice before transport. Only the winning writer sends,
		// even when a second request bootstrapped before this one finished.
		$status     = 'allow' === $decision ? 'allowed' : 'declined';
		$attempt_id = 'allow' === $decision ? bin2hex( random_bytes( 16 ) ) : null;
		$changed    = State::decide( $this->slug, $status, $source, $attempt_id, $retry );
		if ( is_wp_error( $changed ) ) {
			return $changed;
		}
		$summary = State::summary( $this->slug, $source );
		if ( ( 'allow' === $decision && ! $changed ) || null === $summary || $summary['status'] !== $status ) {
			return new \WP_Error( 'durbin_conflict', __( 'A different choice was already saved. Please reload.', 'revenue' ), array( 'status' => 409 ) );
		}
		if ( true === $changed && 'allow' === $decision ) {
			$collected = $this->send(
				'notice' === $source ? 'active' : 'wizard',
				array(
					'source'  => $source,
					'variant' => $summary['variant'],
				),
				array(),
				$email
			);
			$saved     = State::finish_delivery( $this->slug, $source, $collected, $attempt_id );
			if ( is_wp_error( $saved ) ) {
				// Retry only the local receipt. Never repeat the HTTP submission.
				$saved = State::finish_delivery( $this->slug, $source, $collected, $attempt_id );
			}
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			if ( ! $saved ) {
				// The original reservation disappeared. Do not notify other tabs.
				return State::unavailable();
			}
			// A failed banner report leaves the choice open, so the admin can try again.
			return State::summary( $this->slug, $source ) ?? State::unavailable();
		}
		return $summary;
	}

	/**
	 * Submit feedback independently of onboarding and notice choices.
	 *
	 * @param string $reason Validated reason identifier.
	 * @param string $details Optional plain-text feedback.
	 */
	public function feedback( $reason, $details ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$context = State::prepare_feedback( $this->slug );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		$collected = $this->send(
			'deactive',
			array(
				'source'  => 'deactivation',
				'variant' => $context['variant'],
			),
			array(
				'id'      => $reason,
				'details' => $details,
			)
		);
		if ( ! $collected || null === $context['feedback_id'] ) {
			return false;
		}
		return State::decide( $this->slug, 'allowed', 'deactivation', $context['feedback_id'] );
	}

	/**
	 * Make one blocking attempt without retrying delivery.
	 *
	 * @param string      $action Durbin action type.
	 * @param array       $data Event-specific details.
	 * @param array       $feedback Optional deactivation answer for Inside's feedback field.
	 * @param string|null $email Confirmed address, or null for the account address.
	 * @return bool Whether the service acknowledged collection.
	 */
	private function send( $action, $data, $feedback = array(), $email = null ) {
		$user = wp_get_current_user();
		$body = array(
			'email'       => $email ?? $user->user_email,
			'name'        => $user->first_name ? trim( $user->first_name . ' ' . $user->last_name ) : $user->display_name,
			'site_url'    => home_url(),
			'plugin'      => $this->slug,
			'theme'       => get_stylesheet(),
			'plugins'     => $this->plugins(),
			'action_type' => $action,
			'data'        => $data,
		);
		// Inside stores feedback separately from the onboarding experiment metadata.
		if ( $feedback ) {
			$body['feedback'] = $feedback;
		}
		$response = wp_remote_post(
			\Revenue\Includes\Utils\External_Urls::DURBIN,
			array(
				'timeout'     => 10,
				'blocking'    => true,
				'redirection' => 0,
				'user-agent'  => 'wpxpo/' . md5( home_url() ),
				'body'        => $body,
			)
		);
		$code     = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return false;
		}
		$receipt = json_decode( wp_remote_retrieve_body( $response ), true );
		return 204 === $code || true === ( $receipt['success'] ?? null );
	}

	/**
	 * Group installed plugins by activation status, excluding the host.
	 */
	private function plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = array(
			'active'   => array(),
			'inactive' => array(),
		);
		foreach ( get_plugins() as $file => $plugin ) {
			$slug = dirname( $file );
			if ( '.' === $slug ) {
				$slug = basename( $file, '.php' );
			}
			if ( $slug !== $this->slug ) {
				$group               = is_plugin_active( $file ) ? 'active' : 'inactive';
				$plugins[ $group ][] = array(
					'title' => $plugin['Name'],
					'slug'  => $slug,
				);
			}
		}
		return $plugins;
	}
}
