<?php

/**
 * Campaign template renderer.
 *
 * @package Revenue
 */

namespace Revenue\Includes\Templates;

use Revenue\Includes\Traits\SingletonTrait;
use Revenue\Includes\Campaigns\Campaign_Module_Map;
use Revenue\Includes\Extensions\Display_Styles\Styles;
use Revenue\Includes\Services\Campaign_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Renders campaign templates through one safe path.
 */
class Campaign_Template_Renderer {

	use SingletonTrait;

	/**
	 * Request-level impression keys to prevent duplicate counting.
	 *
	 * @var array<string,bool>
	 */
	private $impression_recorded = array();

	/**
	 * Render a campaign template.
	 *
	 * @param array  $campaign      Campaign data.
	 * @param string $campaign_type Campaign type.
	 * @param string $placement     Page/placement context.
	 * @param string $view_type     View type.
	 * @param object $template_obj  Template container object.
	 * @return string
	 */
	public function render( array $campaign, string $campaign_type, string $placement, string $view_type = 'inpage', $template_obj = null ): string {
		$prepared = $this->prepare( $campaign, $campaign_type, $placement, $view_type, $template_obj );
		if ( empty( $prepared ) ) {
			return '';
		}
		$flushed          = '';
		$output           = Template_Engine::capture_buffered(
			$prepared['render'],
			static function ( string $chunk ) use ( &$flushed ): void {
				$flushed .= $chunk;
			}
		);
		$output           = $this->inject_before_header_markup( $output, $prepared['state']->before_header_markup );
		$returned         = '';
		$container_output = Template_Engine::capture_buffered(
			function () use ( $output, $prepared, $template_obj, &$returned ): void {
				$returned = $this->dispatch_to_container( $output, $prepared['campaign'], $template_obj, $prepared['view_type'], $prepared['placement'] );
			}
		);
		if ( '' !== $flushed . $container_output ) {
			Template_Engine::display_legacy_renderer(
				static function () use ( $flushed, $container_output ): string {
					return $flushed . $container_output;
				}
			);
		}
		return wp_kses( $returned, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
	}

	/**
	 * Execute a campaign template without echoing its returned HTML buffer.
	 *
	 * The original returning API remains the compatibility path for custom
	 * containers and overlay styles that inspect or split complete HTML.
	 *
	 * @param array         $campaign Campaign data.
	 * @param string        $campaign_type Campaign type.
	 * @param string        $placement Placement.
	 * @param string        $view_type View type.
	 * @param object        $template_obj Container object.
	 * @param callable|null $on_flush Pure observer for explicitly flushed bytes.
	 * @return void
	 */
	public function display( array $campaign, string $campaign_type, string $placement, string $view_type = 'inpage', $template_obj = null, ?callable $on_flush = null ): void {
		$prepared = $this->prepare( $campaign, $campaign_type, $placement, $view_type, $template_obj );
		if ( empty( $prepared ) ) {
			return;
		}
		$replacement = '';
		$flushed     = '';
		Template_Engine::display(
			$prepared['render'],
			static function () use ( &$replacement ): string {
				return $replacement;
			},
			function ( string $buffer ) use ( $prepared, $template_obj, &$replacement, $on_flush, &$flushed ): void {
				// Custom containers may flush output before returning their markup.
				$early = Template_Engine::capture_buffered(
					function () use ( $prepared, $template_obj, $buffer, &$replacement ): void {
						$buffer      = $this->inject_before_header_markup( $buffer, $prepared['state']->before_header_markup );
						$replacement = $buffer;
						if ( ! is_object( $template_obj ) ) {
							return;
						}
						if ( ! method_exists( $template_obj, 'inpage_container' ) || ! method_exists( $template_obj, 'display_inpage_container' ) ) {
							$replacement = $this->dispatch_to_container( $buffer, $prepared['campaign'], $template_obj, $prepared['view_type'], $prepared['placement'] );
							return;
						}
						$container = new \ReflectionMethod( $template_obj, 'inpage_container' );
						if ( Styles::wraps( $prepared['view_type'] ) ) {
							$replacement = Styles::wrap( $prepared['view_type'], $prepared['campaign'], $buffer, $prepared['placement'] );
							return;
						}
						if ( \Revenue\Includes\Campaigns\Abstract_Campaign::class !== $container->getDeclaringClass()->getName() ) {
							$replacement = Template_Engine::capture(
								static function () use ( $prepared, $template_obj, $buffer ): void {
									$template_obj->inpage_container( $prepared['campaign'], array(), $buffer, $prepared['placement'] );
								}
							);
							return;
						}
						$direct  = false;
						$wrapper = Template_Engine::capture(
							static function () use ( $prepared, $template_obj, $buffer, &$direct ): void {
								$direct = $template_obj->display_inpage_container(
									$prepared['campaign'],
									static function (): void {
										echo '<!-- revenue-direct-content -->';
									},
									$buffer,
									$prepared['placement']
								);
							}
						);
						if ( ! $direct ) {
							$replacement = $wrapper;
							return;
						}
						$parts = explode( '<!-- revenue-direct-content -->', $wrapper );
						if ( 2 !== count( $parts ) ) {
							throw new \RuntimeException( 'Invalid direct campaign wrapper.' );
						}
						$replacement = $parts[0] . $buffer . $parts[1];
					}
				);
				$early = wp_kses( $flushed . $early, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
				if ( null !== $on_flush ) {
					$on_flush( $early );
				} else {
					$replacement = $early . $replacement;
				}
				// Run WordPress filters before the pure output-handler transformation.
				$replacement = wp_kses( $replacement, \Revenue\Includes\Utils\Campaign_HTML::allowed_tags() );
			},
			static function ( string $chunk ) use ( &$flushed ): void {
				$flushed .= $chunk;
			}
		);
	}

	/**
	 * Prepare the exact same template execution for returning and direct APIs.
	 *
	 * @param array  $campaign Campaign data.
	 * @param string $campaign_type Campaign type.
	 * @param string $placement Placement.
	 * @param string $view_type View type.
	 * @param object $template_obj Container object.
	 * @return array
	 */
	private function prepare( array $campaign, string $campaign_type, string $placement, string $view_type, $template_obj ): array {
		$placement = $placement ?: 'product_page';

		// Resolve surface page key from position hook upstream
		$target_surface = '';
		if ( ! empty( $placement ) ) {
			if ( in_array( $placement, array( 'product_page', 'shop_page', 'cart_page', 'all_page' ), true ) ) {
				$target_surface = $placement;
			} else {
				$module_map = Campaign_Module_Map::get( $campaign_type );
				$surfaces   = $module_map['surfaces'] ?? array();
				foreach ( $surfaces as $surface_key => $positions ) {
					if ( in_array( $placement, (array) $positions, true ) ) {
						$target_surface = $surface_key;
						break;
					}
				}
			}
		}

		if ( empty( $target_surface ) ) {
			$target_surface = 'product_page'; // Fallback
		}

		$campaign['placement'] = $target_surface;

		$type_slug = Campaign_Module_Map::template_folder( $campaign_type );
		$file_path = Template_Locator::get_campaign_path( $campaign, $view_type, $type_slug );
		$file_path = apply_filters( 'revenue_campaign_view_path', $file_path, $campaign_type, $view_type, $campaign );

		if ( ! is_string( $file_path ) || ! file_exists( $file_path ) ) {
			return array();
		}

		$this_context = $template_obj;
		$view_type    = $view_type ?: 'inpage';
		$placement    = $placement ?: 'product_page';

		$this->track_impression_once( $campaign, $view_type, $placement );

		$view_model = Campaign_Service::instance()->get_campaign_view_data( $campaign, 'template' );
		if ( ! is_array( $view_model ) ) {
			$view_model = array();
		}
		$state       = (object) array( 'before_header_markup' => '' );
		$campaign_id = (int) ( $campaign['id'] ?? 0 );
		$render      =
			function () use ( $campaign, $campaign_id, $campaign_type, $view_type, $placement, $file_path, $view_model, $this_context, $state ) {
				do_action( 'revenue_before_campaign_render', $campaign['id'] ?? 0, $campaign );

				if ( $campaign_id > 0 ) {
					/**
					 * Fires before the campaign header is rendered on the storefront.
					 *
					 * @param int    $campaign_id   Campaign ID.
					 * @param string $campaign_type Campaign type slug.
					 * @param string $view_type     View type: inpage, popup, drawer, etc.
					 * @param array  $campaign      Campaign payload.
					 */
					$state->before_header_markup = Template_Engine::capture(
						function () use ( $campaign_id, $campaign_type, $view_type, $campaign ) {
							do_action( 'revenue_campaign_before_header', $campaign_id, $campaign_type, $view_type, $campaign );
						}
					);
				}

				$include_template = function () use ( $file_path, $campaign, $placement, $view_type, $view_model ) {
					include $file_path;
				};

			if ( is_object( $this_context ) ) {
				$bound_template = $include_template->bindTo( $this_context, get_class( $this_context ) );

				if ( $bound_template instanceof \Closure ) {
					$include_template = $bound_template;
				}
			}
				$include_template();
			};
		return compact( 'campaign', 'placement', 'view_type', 'render', 'state' );
	}

	/**
	 * Insert before-header markup inside the campaign's visual container.
	 *
	 * Templates without a visual container do not receive the markup.
	 *
	 * @param string $output Campaign template markup.
	 * @param string $markup Markup emitted by the before-header action.
	 * @return string
	 */
	private function inject_before_header_markup( string $output, string $markup ): string {
		if ( '' === $markup ) {
			return $output;
		}

		$injected = false;
		$pattern  = '/(<div\b[^>]*\bclass\s*=\s*(["\'])[^"\']*\brev-campaign-container\b[^"\']*\2[^>]*>)(\s*<[a-z][\w:-]*\b[^>]*>)?/i';
		$output   = (string) preg_replace_callback(
			$pattern,
			function ( array $matches ) use ( $markup, &$injected ): string {
				if ( $injected ) {
					return $matches[0];
				}

				$injected         = true;
				$content_tag      = $matches[3] ?? '';
				$should_hide_link = $this->tag_has_display_none( $matches[1] ) || ( '' !== $content_tag && $this->tag_has_display_none( $content_tag ) );
				$edit_markup      = $should_hide_link ? $this->hide_admin_edit_markup( $markup ) : $markup;

				return $matches[1] . $edit_markup . $content_tag;
			},
			$output
		);

		return $output;
	}

	/**
	 * Hide the admin edit link until the frontend campaign content is visible.
	 *
	 * @param string $markup Before-header markup.
	 * @return string
	 */
	private function hide_admin_edit_markup( string $markup ): string {
		$markup = (string) preg_replace(
			'/class=(["\'])([^"\']*\brev-admin-edit\b[^"\']*)\1/i',
			'class=$1$2 rev-admin-edit--hidden$1',
			$markup,
			1
		);

		return (string) preg_replace(
			'/<a\b([^>]*\bdata-revx-role=(["\'])admin-edit\2[^>]*)>/i',
			'<a$1 data-rev-state="admin-edit-hidden">',
			$markup,
			1
		);
	}

	/**
	 * Check whether an opening tag is hidden with inline CSS.
	 *
	 * @param string $opening_tag Opening tag.
	 * @return bool
	 */
	private function tag_has_display_none( string $opening_tag ): bool {
		if ( ! preg_match( '/\sstyle\s*=\s*(["\'])(.*?)\1/is', $opening_tag, $matches ) ) {
			return false;
		}

		$style = html_entity_decode( $matches[2], ENT_QUOTES, get_bloginfo( 'charset' ) );
		return 1 === preg_match( '/(?:^|;)\s*display\s*:\s*none\s*(?:!important)?\s*(?:;|$)/i', $style );
	}

	/**
	 * Track campaign impression once per request render context.
	 *
	 * @param array  $campaign Campaign payload.
	 * @param string $view_type View type.
	 * @param string $placement Placement context.
	 * @return void
	 */
	private function track_impression_once( array $campaign, string $view_type, string $placement ): void {
		$campaign_id = (int) ( $campaign['id'] ?? 0 );
		if ( $campaign_id <= 0 || ! function_exists( 'revenue' ) ) {
			return;
		}

		$key = implode( ':', array( $campaign_id, $view_type, $placement ) );
		if ( isset( $this->impression_recorded[ $key ] ) ) {
			return;
		}

		$this->impression_recorded[ $key ] = true;
		revenue()->update_campaign_impression( $campaign_id );
	}

	/**
	 * Dispatch rendered output to popup/inpage containers.
	 *
	 * @param string      $output       Rendered HTML output.
	 * @param array       $campaign     Campaign data.
	 * @param object|null $template_obj Template container object.
	 * @param string      $view_type    View type.
	 * @param string      $placement    Placement context.
	 * @return string
	 */
	private function dispatch_to_container( string $output, array $campaign, $template_obj, string $view_type, string $placement ): string {
		if ( ! is_object( $template_obj ) ) {
			return $output;
		}

		if ( Styles::wraps( $view_type ) ) {
			return Styles::wrap( $view_type, $campaign, $output, $placement );
		}

		if ( method_exists( $template_obj, 'inpage_container' ) ) {
			return Template_Engine::capture(
				function () use ( $template_obj, $campaign, $output, $placement ) {
					$template_obj->inpage_container( $campaign, array(), $output, $placement );
				}
			);
		}

		return $output;
	}
}
