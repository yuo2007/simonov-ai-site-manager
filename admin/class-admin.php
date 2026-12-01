<?php
/**
 * Admin page, menu entry and the two notices (first-run and review request).
 *
 * @package WPMCP
 */

namespace WPMCP;

defined( 'ABSPATH' ) || exit;

/**
 * Class Admin
 */
class Admin {

	/**
	 * Transient key for the one-time plaintext token display.
	 */
	const FLASH_TOKEN = 'wpmcp_flash_token_';

	/**
	 * Option with notice state: dismissed flags and the review snooze date.
	 */
	const NOTICES_OPTION = 'wpmcp_notices';

	/**
	 * Successful tool calls and days of use before asking for a review.
	 * Asking earlier would be asking someone who has not seen it work yet.
	 */
	const REVIEW_MIN_CALLS = 20;
	const REVIEW_MIN_DAYS  = 7;

	/**
	 * Where the "leave a review" button goes.
	 */
	const REVIEW_URL  = 'https://wordpress.org/support/plugin/simonov-ai-site-manager/reviews/#new-post';
	const SUPPORT_URL = 'https://wordpress.org/support/plugin/simonov-ai-site-manager/';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'redirect_old_url' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_init', array( $this, 'handle_notice_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_notices', array( $this, 'notices' ) );
		add_filter( 'plugin_action_links_' . WPMCP_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * URL of the plugin page.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'admin.php?page=' . WPMCP_SLUG );
	}

	/**
	 * Load the page script, on the plugin page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( $hook_suffix ) {
		if ( 'toplevel_page_' . WPMCP_SLUG !== $hook_suffix ) {
			return;
		}
		wp_enqueue_script( 'wpmcp-admin', WPMCP_URL . 'admin/admin.js', array(), WPMCP_VERSION, true );
		wp_localize_script(
			'wpmcp-admin',
			'wpmcpAdmin',
			array(
				'copy'   => __( 'Copy', 'simonov-ai-site-manager' ),
				'copied' => __( 'Copied ✓', 'simonov-ai-site-manager' ),
			)
		);
	}

	/**
	 * Register a top-level menu entry, so the plugin is found right after
	 * activation instead of being tucked away under Settings.
	 */
	public function menu() {
		add_menu_page(
			__( 'AI Site Manager (MCP)', 'simonov-ai-site-manager' ),
			__( 'AI Site Manager', 'simonov-ai-site-manager' ),
			'manage_options',
			WPMCP_SLUG,
			array( $this, 'render' ),
			'dashicons-superhero-alt',
			59
		);
	}

	/**
	 * The page used to live under Settings. Bookmarks, docs and old support
	 * answers point there, so send them to the new address.
	 */
	public function redirect_old_url() {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only redirect.
		if ( 'options-general.php' === $pagenow && isset( $_GET['page'] ) && WPMCP_SLUG === $_GET['page'] ) {
			wp_safe_redirect( self::page_url() );
			exit;
		}
	}

	/**
	 * "Set up" link in the plugin's row on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		array_unshift(
			$links,
			sprintf( '<a href="%s">%s</a>', esc_url( self::page_url() ), esc_html__( 'Set up', 'simonov-ai-site-manager' ) )
		);
		return $links;
	}

	/**
	 * Notice state.
	 *
	 * @return array{onboarding_dismissed:bool,review_done:bool,review_snooze_until:int}
	 */
	private function notice_state() {
		$s = (array) get_option( self::NOTICES_OPTION, array() );
		return array(
			'onboarding_dismissed' => ! empty( $s['onboarding_dismissed'] ),
			'review_done'          => ! empty( $s['review_done'] ),
			'review_snooze_until'  => (int) ( $s['review_snooze_until'] ?? 0 ),
		);
	}

	/**
	 * Is the site connected to anything yet?
	 *
	 * @return bool
	 */
	private function is_connected() {
		return wpmcp()->auth->is_enabled() || ! empty( wpmcp()->oauth->connections() );
	}

	/**
	 * Admin notices: a first-run pointer and, much later, a review request.
	 *
	 * Both show only to administrators, only on the Dashboard, the Plugins
	 * screen and this plugin's page, and both can be dismissed for good.
	 */
	public function notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'toplevel_page_' . WPMCP_SLUG ), true ) ) {
			return;
		}
		$state = $this->notice_state();

		if ( ! $state['onboarding_dismissed'] && ! $this->is_connected() && 'toplevel_page_' . WPMCP_SLUG !== $screen->id ) {
			?>
			<div class="notice notice-info">
				<p>
					<strong><?php esc_html_e( 'AI Site Manager is installed.', 'simonov-ai-site-manager' ); ?></strong>
					<?php esc_html_e( 'Connect Claude, ChatGPT or another AI assistant to this site — it takes about two minutes.', 'simonov-ai-site-manager' ); ?>
				</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Connect an assistant', 'simonov-ai-site-manager' ); ?></a>
					<a class="button-link" style="margin-left:8px;" href="<?php echo esc_url( $this->notice_action_url( 'onboarding_dismiss' ) ); ?>"><?php esc_html_e( 'Dismiss', 'simonov-ai-site-manager' ); ?></a>
				</p>
			</div>
			<?php
			return;
		}

		$stats = wpmcp()->audit->stats();
		$ready = ! $state['review_done']
			&& $stats['ok_calls'] >= self::REVIEW_MIN_CALLS
			&& $stats['first_ok'] && ( time() - $stats['first_ok'] ) >= self::REVIEW_MIN_DAYS * DAY_IN_SECONDS
			&& time() >= $state['review_snooze_until'];
		if ( ! $ready ) {
			return;
		}
		?>
		<div class="notice notice-info">
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of completed AI requests. */
						_n(
							'Your AI assistant has completed %d task on this site with AI Site Manager. If it saves you time, a short review on WordPress.org helps other site owners find it. If something does not work, tell us in the support forum instead — we read every thread.',
							'Your AI assistant has completed %d tasks on this site with AI Site Manager. If it saves you time, a short review on WordPress.org helps other site owners find it. If something does not work, tell us in the support forum instead — we read every thread.',
							(int) $stats['ok_calls'],
							'simonov-ai-site-manager'
						),
						(int) $stats['ok_calls']
					)
				);
				?>
			</p>
			<p>
				<a class="button button-primary" target="_blank" rel="noopener" href="<?php echo esc_url( $this->notice_action_url( 'review_go', self::REVIEW_URL ) ); ?>"><?php esc_html_e( 'Leave a review', 'simonov-ai-site-manager' ); ?></a>
				<a class="button" target="_blank" rel="noopener" href="<?php echo esc_url( $this->notice_action_url( 'review_go', self::SUPPORT_URL ) ); ?>"><?php esc_html_e( 'Report a problem', 'simonov-ai-site-manager' ); ?></a>
				<a class="button-link" style="margin-left:8px;" href="<?php echo esc_url( $this->notice_action_url( 'review_later' ) ); ?>"><?php esc_html_e( 'Maybe later', 'simonov-ai-site-manager' ); ?></a>
				<a class="button-link" style="margin-left:8px;" href="<?php echo esc_url( $this->notice_action_url( 'review_never' ) ); ?>"><?php esc_html_e( 'Do not ask again', 'simonov-ai-site-manager' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Nonced URL for a notice button.
	 *
	 * @param string $action Notice action.
	 * @param string $target Where to go afterwards (external links), or '' to come back.
	 * @return string
	 */
	private function notice_action_url( $action, $target = '' ) {
		$args = array( 'wpmcp_notice' => $action );
		if ( $target ) {
			$args['wpmcp_to'] = rawurlencode( $target );
		}
		return wp_nonce_url( add_query_arg( $args ), 'wpmcp_notice' );
	}

	/**
	 * Handle a notice button.
	 */
	public function handle_notice_actions() {
		if ( empty( $_GET['wpmcp_notice'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'wpmcp_notice' );

		$action = sanitize_key( wp_unslash( $_GET['wpmcp_notice'] ) );
		$s      = (array) get_option( self::NOTICES_OPTION, array() );

		switch ( $action ) {
			case 'onboarding_dismiss':
				$s['onboarding_dismissed'] = true;
				break;
			case 'review_go':
			case 'review_never':
				$s['review_done'] = true;
				break;
			case 'review_later':
				$s['review_snooze_until'] = time() + 30 * DAY_IN_SECONDS;
				break;
		}
		update_option( self::NOTICES_OPTION, $s, false );

		$to = isset( $_GET['wpmcp_to'] ) ? rawurldecode( esc_url_raw( wp_unslash( $_GET['wpmcp_to'] ) ) ) : '';
		if ( in_array( $to, array( self::REVIEW_URL, self::SUPPORT_URL ), true ) ) {
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed allow-list of wordpress.org URLs above.
			wp_redirect( $to );
			exit;
		}
		wp_safe_redirect( remove_query_arg( array( 'wpmcp_notice', 'wpmcp_to', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Handle form submissions.
	 */
	public function handle_actions() {
		if ( empty( $_POST['wpmcp_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'wpmcp_settings' );

		$action = sanitize_text_field( wp_unslash( $_POST['wpmcp_action'] ) );
		$s      = wp_parse_args( (array) get_option( Auth::OPTION, array() ), array( 'disabled_tools' => array() ) );

		if ( 'save' === $action ) {
			$s['enabled']   = ! empty( $_POST['enabled'] );
			$s['read_only'] = ! empty( $_POST['read_only'] );
			$user_id      = isset( $_POST['user_id'] ) ? (int) $_POST['user_id'] : 0;
			if ( $user_id && ! $this->validate_actor( $user_id ) ) {
				return;
			}
			$s['user_id'] = $user_id;
			// The form posts the tools that are CHECKED (= enabled); we store the
			// complement. Unchecked boxes are simply absent from $_POST, so the
			// list must be derived from the full registry, not from the request.
			$checked = isset( $_POST['enabled_tools'] )
				? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['enabled_tools'] ) )
				: array();
			$s['disabled_tools'] = array_values( array_diff( wpmcp()->tools->all_names(), $checked ) );
			update_option( Auth::OPTION, $s );
			add_settings_error( 'wpmcp', 'saved', __( 'Settings saved.', 'simonov-ai-site-manager' ), 'updated' );
		}

		if ( 'clear_log' === $action ) {
			wpmcp()->audit->clear();
			add_settings_error( 'wpmcp', 'cleared', __( 'Audit log cleared.', 'simonov-ai-site-manager' ), 'updated' );
		}

		if ( 'revoke' === $action ) {
			$client_id = isset( $_POST['client_id'] ) ? sanitize_text_field( wp_unslash( $_POST['client_id'] ) ) : '';
			$for_user  = isset( $_POST['revoke_user'] ) ? (int) $_POST['revoke_user'] : 0;
			if ( '' === $client_id ) {
				add_settings_error( 'wpmcp', 'norevoke', __( 'Nothing to revoke.', 'simonov-ai-site-manager' ), 'error' );
			} else {
				$removed = wpmcp()->oauth->revoke( $client_id, $for_user );
				add_settings_error(
					'wpmcp',
					'revoked',
					sprintf(
						/* translators: %d: number of removed tokens. */
						_n( 'Connection revoked — %d token removed. The client must sign in again to reconnect.', 'Connection revoked — %d tokens removed. The client must sign in again to reconnect.', $removed, 'simonov-ai-site-manager' ),
						$removed
					),
					'updated'
				);
			}
		}

		if ( 'revoke_all' === $action ) {
			$removed = wpmcp()->oauth->revoke_all();
			add_settings_error(
				'wpmcp',
				'revoked_all',
				sprintf(
					/* translators: %d: number of removed tokens. */
					_n( 'All connections revoked — %d token removed.', 'All connections revoked — %d tokens removed.', $removed, 'simonov-ai-site-manager' ),
					$removed
				),
				'updated'
			);
		}

		if ( 'rotate' === $action ) {
			$user_id = isset( $_POST['user_id'] ) ? (int) $_POST['user_id'] : 0;
			if ( ! $user_id ) {
				add_settings_error( 'wpmcp', 'nouser', __( 'Select a user before generating a token.', 'simonov-ai-site-manager' ), 'error' );
			} elseif ( $this->validate_actor( $user_id ) ) {
				$token = wpmcp()->auth->rotate_token( $user_id );
				set_transient( self::FLASH_TOKEN . get_current_user_id(), $token, 120 );
				add_settings_error( 'wpmcp', 'rotated', __( 'New token generated. Copy it now — it will not be shown again.', 'simonov-ai-site-manager' ), 'updated' );
			}
		}
		// Notices are rendered from the global store on this same request (no redirect,
		// so add_settings_error() output survives to render()).
	}

	/**
	 * Validate that the submitted actor user is allowed.
	 *
	 * The dropdown restricts the choices visually (role__in), but the posted
	 * user_id is attacker-controllable. On multisite an unchecked value lets a
	 * single-site admin mint a token acting as the network super-admin.
	 *
	 * @param int $user_id Candidate user ID.
	 * @return bool True when acceptable; otherwise emits a notice and returns false.
	 */
	private function validate_actor( $user_id ) {
		$user    = get_user_by( 'id', $user_id );
		$allowed = array( 'administrator', 'editor', 'shop_manager' );

		if ( ! $user || ! array_intersect( $allowed, (array) $user->roles ) ) {
			add_settings_error( 'wpmcp', 'baduser', __( 'Selected user is not a permitted role.', 'simonov-ai-site-manager' ), 'error' );
			return false;
		}
		if ( is_multisite() ) {
			if ( is_super_admin( $user_id ) && ! is_super_admin( get_current_user_id() ) ) {
				add_settings_error( 'wpmcp', 'baduser', __( 'You cannot issue a token acting as a network administrator.', 'simonov-ai-site-manager' ), 'error' );
				return false;
			}
			if ( ! is_user_member_of_blog( $user_id, get_current_blog_id() ) ) {
				add_settings_error( 'wpmcp', 'baduser', __( 'Selected user is not a member of this site.', 'simonov-ai-site-manager' ), 'error' );
				return false;
			}
		}
		return true;
	}

	/**
	 * Allowed inline markup inside translated sentences.
	 *
	 * @return array
	 */
	private static function kses_inline() {
		return array(
			'strong' => array(),
			'em'     => array(),
			'code'   => array(),
			'br'     => array(),
			'a'      => array( 'href' => array() ),
		);
	}

	/**
	 * Echo a translated sentence that carries inline markup.
	 *
	 * @param string $html Already-translated string.
	 */
	private static function e_kses( $html ) {
		echo wp_kses( $html, self::kses_inline() );
	}

	/**
	 * Render the settings page.
	 */
	public function render() {
		$s        = wp_parse_args(
			(array) get_option( Auth::OPTION, array() ),
			array(
				'enabled'        => false,
				'user_id'        => 0,
				'token_hash'     => '',
				'read_only'      => false,
				'disabled_tools' => array(),
			)
		);
		$endpoint = rest_url( WPMCP_NAMESPACE . '/mcp' );
		// Scoped to the current admin so a second manage_options user loading
		// this page cannot consume a token minted for someone else.
		$flash_key = self::FLASH_TOKEN . get_current_user_id();
		$flash     = get_transient( $flash_key );
		delete_transient( $flash_key );
		$tools    = wpmcp()->tools->all_names();
		sort( $tools );
		$copy_label = __( 'Copy', 'simonov-ai-site-manager' );

		settings_errors( 'wpmcp' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AI Site Manager (MCP)', 'simonov-ai-site-manager' ); ?></h1>
			<p><?php esc_html_e( 'Free Model Context Protocol server. Connect Claude, ChatGPT and other MCP clients to manage this site\'s content.', 'simonov-ai-site-manager' ); ?></p>

			<h2><?php esc_html_e( 'Connection', 'simonov-ai-site-manager' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'MCP Endpoint URL', 'simonov-ai-site-manager' ); ?></th>
					<td><code><?php echo esc_html( $endpoint ); ?></code></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Status', 'simonov-ai-site-manager' ); ?></th>
					<td>
						<?php if ( $this->is_connected() ) : ?>
							<span style="color:#008a20;">&#10004; <?php esc_html_e( 'Active — ready to accept connections.', 'simonov-ai-site-manager' ); ?></span>
						<?php else : ?>
							<span style="color:#b32d2e;"><?php esc_html_e( 'Not configured — sign in from Claude (see "Connect a client" below), or select a user and generate a token.', 'simonov-ai-site-manager' ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
			</table>

			<?php
			if ( $flash ) :
				$ready_url = add_query_arg( 'token', rawurlencode( $flash ), $endpoint );
				$config    = wp_json_encode(
					array(
						'mcpServers' => array(
							'wordpress' => array(
								'command' => 'npx',
								'args'    => array( '-y', 'mcp-remote', $endpoint, '--header', 'Authorization: Bearer ' . $flash ),
							),
						),
					),
					JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
				);
				?>
				<div class="notice notice-warning" style="padding-bottom:8px;">
					<p><strong><?php esc_html_e( 'New token generated — copy what you need now. It will not be shown again.', 'simonov-ai-site-manager' ); ?></strong></p>

					<p style="margin-bottom:4px;"><strong><?php esc_html_e( 'Token', 'simonov-ai-site-manager' ); ?></strong></p>
					<p style="display:flex;gap:6px;align-items:center;">
						<input type="text" readonly class="wpmcp-copy-src" style="flex:1;font-family:monospace;" value="<?php echo esc_attr( $flash ); ?>">
						<button type="button" class="button wpmcp-copy"><?php echo esc_html( $copy_label ); ?></button>
					</p>

					<p style="margin-bottom:4px;"><?php self::e_kses( __( '<strong>Ready-to-paste connection URL</strong> — for claude.ai custom connectors and any client that takes a single URL:', 'simonov-ai-site-manager' ) ); ?></p>
					<p style="display:flex;gap:6px;align-items:center;">
						<input type="text" readonly class="wpmcp-copy-src" style="flex:1;font-family:monospace;" value="<?php echo esc_attr( $ready_url ); ?>">
						<button type="button" class="button wpmcp-copy"><?php echo esc_html( $copy_label ); ?></button>
					</p>
					<p class="description" style="margin-top:0;"><?php esc_html_e( 'The token is part of this URL. Treat the whole URL as a password — anyone who has it controls the site as the configured user.', 'simonov-ai-site-manager' ); ?></p>

					<p style="margin-bottom:4px;"><?php self::e_kses( __( '<strong>Claude Desktop / Claude Code config</strong> — paste into your MCP config file:', 'simonov-ai-site-manager' ) ); ?></p>
					<p style="display:flex;gap:6px;align-items:flex-start;">
						<textarea readonly class="wpmcp-copy-src" style="flex:1;font-family:monospace;height:9em;"><?php echo esc_textarea( $config ); ?></textarea>
						<button type="button" class="button wpmcp-copy"><?php echo esc_html( $copy_label ); ?></button>
					</p>
				</div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( 'wpmcp_settings' ); ?>
				<h2><?php esc_html_e( 'Settings', 'simonov-ai-site-manager' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable MCP server', 'simonov-ai-site-manager' ); ?></th>
						<td><label><input type="checkbox" name="enabled" value="1" <?php checked( ! empty( $s['enabled'] ) ); ?>> <?php esc_html_e( 'Accept MCP requests', 'simonov-ai-site-manager' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Read-only mode', 'simonov-ai-site-manager' ); ?></th>
						<td>
							<label><input type="checkbox" name="read_only" value="1" <?php checked( ! empty( $s['read_only'] ) ); ?>> <?php esc_html_e( 'Refuse anything that changes the site', 'simonov-ai-site-manager' ); ?></label>
							<p class="description" style="max-width:640px;">
								<?php esc_html_e( 'Only the listing and reading tools stay available; everything that creates, edits or deletes disappears from the client\'s tool list and is refused if called anyway. Worth switching on whenever a client is connected for research or reporting rather than for editing — the model decides which tool to call, and its context is full of text from this site that anyone could have written.', 'simonov-ai-site-manager' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Act as user', 'simonov-ai-site-manager' ); ?></th>
						<td>
							<?php
							wp_dropdown_users(
								array(
									'name'              => 'user_id',
									'selected'          => $s['user_id'],
									'show_option_none'  => __( '— select —', 'simonov-ai-site-manager' ),
									'option_none_value' => 0,
									'role__in'          => array( 'administrator', 'editor', 'shop_manager' ),
								)
							);
							?>
							<p class="description"><?php esc_html_e( 'All MCP actions run as this user; WordPress capabilities are enforced accordingly. Administrative capabilities (plugins, themes, users, settings, unfiltered HTML) are withheld from every MCP request, so even an administrator account only gets content work. Use the least-privileged role that covers what you need — an editor is enough for content.', 'simonov-ai-site-manager' ); ?></p>
						</td>
					</tr>
				</table>

				<?php
				$disabled_count = count( array_intersect( $tools, (array) $s['disabled_tools'] ) );
				$active_count   = count( $tools ) - $disabled_count;
				?>
				<h2><?php esc_html_e( 'Enabled tools', 'simonov-ai-site-manager' ); ?></h2>
				<p class="description">
					<?php esc_html_e( 'Uncheck a tool to disable it entirely (it will not appear in tools/list).', 'simonov-ai-site-manager' ); ?>
					<?php
					self::e_kses(
						sprintf(
							/* translators: 1: number of active tools, 2: total number of tools. */
							__( '<strong>%1$d</strong> of <strong>%2$d</strong> tools active.', 'simonov-ai-site-manager' ),
							(int) $active_count,
							count( $tools )
						)
					);
					?>
				</p>
				<p>
					<button type="button" class="button" id="wpmcp-check-all"><?php esc_html_e( 'Select all', 'simonov-ai-site-manager' ); ?></button>
					<button type="button" class="button" id="wpmcp-uncheck-all"><?php esc_html_e( 'Deselect all', 'simonov-ai-site-manager' ); ?></button>
					<span class="description"><?php esc_html_e( 'Ticks the boxes below — press "Save settings" to apply.', 'simonov-ai-site-manager' ); ?></span>
				</p>
				<div style="column-count:3;column-gap:2em;max-width:1100px;">
					<?php
					foreach ( $tools as $tool ) :
						$is_on = ! in_array( $tool, (array) $s['disabled_tools'], true );
						?>
						<label style="display:block;">
							<input type="checkbox" class="wpmcp-tool" name="enabled_tools[]" value="<?php echo esc_attr( $tool ); ?>"
								<?php checked( $is_on ); ?>>
							<span style="text-decoration:<?php echo $is_on ? 'none' : 'line-through'; ?>;"><?php echo esc_html( $tool ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
				<p class="description"><?php self::e_kses( __( 'Checked = <strong>enabled</strong>. Unchecked tools do not appear in <code>tools/list</code>.', 'simonov-ai-site-manager' ) ); ?></p>

				<p class="submit">
					<button type="submit" name="wpmcp_action" value="save" class="button button-primary"><?php esc_html_e( 'Save settings', 'simonov-ai-site-manager' ); ?></button>
					<button type="submit" name="wpmcp_action" value="rotate" class="button"><?php esc_html_e( 'Generate / rotate token', 'simonov-ai-site-manager' ); ?></button>
				</p>
			</form>

			<?php $connections = wpmcp()->oauth->connections(); ?>
			<h2><?php esc_html_e( 'Active connections', 'simonov-ai-site-manager' ); ?></h2>
			<?php if ( empty( $connections ) ) : ?>
				<p class="description"><?php esc_html_e( 'No client has signed in with WordPress yet. Connections made that way appear here and can be withdrawn at any time.', 'simonov-ai-site-manager' ); ?></p>
			<?php else : ?>
				<p class="description" style="max-width:880px;">
					<?php esc_html_e( 'Each row is a client that signed in and was approved. Revoking drops its tokens immediately and removes its registration, so it has to sign in again from scratch. Revoke anything you do not recognise — and anything you have stopped using, since a refresh token stays valid for 180 days.', 'simonov-ai-site-manager' ); ?>
				</p>
				<table class="widefat striped" style="max-width:880px;">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Client', 'simonov-ai-site-manager' ); ?></th>
							<th><?php esc_html_e( 'Acts as', 'simonov-ai-site-manager' ); ?></th>
							<th><?php esc_html_e( 'Access expires', 'simonov-ai-site-manager' ); ?></th>
							<th><?php esc_html_e( 'Can renew until', 'simonov-ai-site-manager' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $connections as $c ) : ?>
						<tr>
							<td>
								<strong><?php echo esc_html( $c['client_name'] ); ?></strong>
								<?php if ( $c['destination'] ) : ?>
									<br><span class="description"><?php echo esc_html( $c['destination'] ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( $c['user_login'] ); ?></td>
							<td><?php echo $c['access_until'] ? esc_html( date_i18n( 'Y-m-d', $c['access_until'] ) ) : '&mdash;'; ?></td>
							<td><?php echo $c['refresh_until'] ? esc_html( date_i18n( 'Y-m-d', $c['refresh_until'] ) ) : '&mdash;'; ?></td>
							<td style="text-align:right;">
								<form method="post" style="margin:0;">
									<?php wp_nonce_field( 'wpmcp_settings' ); ?>
									<input type="hidden" name="client_id" value="<?php echo esc_attr( $c['client_id'] ); ?>">
									<input type="hidden" name="revoke_user" value="<?php echo esc_attr( $c['user_id'] ); ?>">
									<button type="submit" name="wpmcp_action" value="revoke" class="button button-small"><?php esc_html_e( 'Revoke', 'simonov-ai-site-manager' ); ?></button>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<form method="post" style="margin-top:10px;">
					<?php wp_nonce_field( 'wpmcp_settings' ); ?>
					<button type="submit" name="wpmcp_action" value="revoke_all" class="button"><?php esc_html_e( 'Revoke all connections', 'simonov-ai-site-manager' ); ?></button>
				</form>
			<?php endif; ?>

			<?php $log = wpmcp()->audit->entries(); ?>
			<h2><?php esc_html_e( 'Recent tool calls', 'simonov-ai-site-manager' ); ?></h2>
			<?php if ( empty( $log ) ) : ?>
				<p class="description"><?php esc_html_e( 'Nothing yet. Every tool a client runs is recorded here, including the ones that were refused.', 'simonov-ai-site-manager' ); ?></p>
			<?php else : ?>
				<p class="description" style="max-width:880px;">
					<?php
					self::e_kses(
						sprintf(
							/* translators: %d: number of log entries shown. */
							__( 'The last %d calls, newest first. Capability checks decide what a connection <em>may</em> do; this is what it actually did. Only identifiers are kept — never post content, option values or passwords.', 'simonov-ai-site-manager' ),
							(int) count( $log )
						)
					);
					?>
				</p>
				<table class="widefat striped" style="max-width:880px;">
					<thead>
						<tr>
							<th><?php esc_html_e( 'When', 'simonov-ai-site-manager' ); ?></th>
							<th><?php esc_html_e( 'Tool', 'simonov-ai-site-manager' ); ?></th>
							<th><?php esc_html_e( 'Result', 'simonov-ai-site-manager' ); ?></th>
							<th><?php esc_html_e( 'Arguments', 'simonov-ai-site-manager' ); ?></th>
							<th><?php esc_html_e( 'Account', 'simonov-ai-site-manager' ); ?></th>
						</tr>
					</thead>
					<tbody>
					<?php
					$colours = array(
						'ok'      => '#008a20',
						'denied'  => '#b32d2e',
						'blocked' => '#b32d2e',
						'error'   => '#bd8600',
						'unknown' => '#b32d2e',
					);
					foreach ( $log as $row ) :
						$user   = get_userdata( (int) ( $row['u'] ?? 0 ) );
						$result = (string) ( $row['r'] ?? '' );
						?>
						<tr>
							<td style="white-space:nowrap;"><?php echo esc_html( date_i18n( 'Y-m-d H:i', (int) ( $row['t'] ?? 0 ) ) ); ?></td>
							<td><code><?php echo esc_html( (string) ( $row['tool'] ?? '' ) ); ?></code></td>
							<td style="color:<?php echo esc_attr( $colours[ $result ] ?? '#3c434a' ); ?>;">
								<?php echo esc_html( $result ); ?>
								<?php if ( ! empty( $row['d'] ) ) : ?>
									<br><span class="description"><?php echo esc_html( (string) $row['d'] ); ?></span>
								<?php endif; ?>
							</td>
							<td><span class="description"><?php echo esc_html( (string) ( $row['a'] ?? '' ) ); ?></span></td>
							<td><?php echo $user ? esc_html( $user->user_login ) : '&mdash;'; ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<form method="post" style="margin-top:10px;">
					<?php wp_nonce_field( 'wpmcp_settings' ); ?>
					<button type="submit" name="wpmcp_action" value="clear_log" class="button"><?php esc_html_e( 'Clear log', 'simonov-ai-site-manager' ); ?></button>
				</form>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Connect a client', 'simonov-ai-site-manager' ); ?></h2>

			<h3 style="margin-bottom:4px;"><?php esc_html_e( 'Option A — claude.ai (recommended): sign in with WordPress', 'simonov-ai-site-manager' ); ?></h3>
			<p style="margin-top:0;">
				<?php self::e_kses( __( 'In Claude, add a custom connector and paste this <strong>full MCP endpoint URL</strong> (not just the domain — the site root is not an MCP server):', 'simonov-ai-site-manager' ) ); ?>
			</p>
			<p style="display:flex;gap:6px;align-items:center;max-width:760px;">
				<input type="text" readonly class="wpmcp-copy-src" style="flex:1;font-family:monospace;" value="<?php echo esc_attr( $endpoint ); ?>">
				<button type="button" class="button wpmcp-copy2" data-copy="<?php echo esc_attr( $endpoint ); ?>"><?php echo esc_html( $copy_label ); ?></button>
			</p>
			<p class="description" style="margin-top:0;">
				<?php esc_html_e( 'Claude reads the URL, opens your WordPress login, you approve access once, and it connects — no token to copy or paste. Access is granted as the WordPress user who signs in.', 'simonov-ai-site-manager' ); ?>
				<?php if ( ! get_option( 'permalink_structure' ) ) : ?>
					<br><strong style="color:#b32d2e;"><?php esc_html_e( 'Your site uses plain permalinks.', 'simonov-ai-site-manager' ); ?></strong>
					<?php
					self::e_kses(
						sprintf(
							/* translators: %s: URL of the Permalinks settings screen. */
							__( 'Set <a href="%s">Settings → Permalinks</a> to any "pretty" option so the sign-in endpoints work.', 'simonov-ai-site-manager' ),
							esc_url( admin_url( 'options-permalink.php' ) )
						)
					);
					?>
				<?php endif; ?>
			</p>

			<h3 style="margin-bottom:4px;"><?php esc_html_e( 'Option B — token (Claude Desktop, Claude Code, scripts)', 'simonov-ai-site-manager' ); ?></h3>
			<p style="margin-top:0;">
				<?php self::e_kses( __( 'Press <strong>Generate / rotate token</strong> above. The connection URL and a ready-made config appear at the top of this page, each with a Copy button.', 'simonov-ai-site-manager' ) ); ?>
			</p>

			<?php
			$ua_probe = sprintf(
				'curl -A "Claude-User/1.0 (+Claude-User@anthropic.com)" -o /dev/null -w "%%{http_code}\n" %s',
				home_url( '/' )
			);
			?>
			<h2><?php esc_html_e( 'The client signs in, then says the server refused it', 'simonov-ai-site-manager' ); ?></h2>
			<p style="max-width:880px;margin-top:0;">
				<?php self::e_kses( __( 'If Claude completes the WordPress login and then reports that the server <em>rejected its request</em>, the cause is almost never this plugin. It is a filter in front of WordPress that blocks AI user agents.', 'simonov-ai-site-manager' ) ); ?>
			</p>
			<p style="max-width:880px;">
				<?php self::e_kses( __( 'The sign-in runs in <strong>your browser</strong>, so it passes. The MCP request that follows is made by the <strong>AI provider\'s own servers</strong>, carrying their own user agent — and that is what gets blocked. Hence the confusing "you signed in, but then it was refused".', 'simonov-ai-site-manager' ) ); ?>
			</p>
			<p style="max-width:880px;">
				<?php self::e_kses( __( 'Every provider uses <strong>separate</strong> agents for crawling and for requests a person actually asked for. Only the second kind has to be allowed:', 'simonov-ai-site-manager' ) ); ?>
			</p>
			<table class="widefat striped" style="max-width:880px;">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Client', 'simonov-ai-site-manager' ); ?></th>
						<th><?php esc_html_e( 'Needed here — allow', 'simonov-ai-site-manager' ); ?></th>
						<th><?php esc_html_e( 'Crawler — may stay blocked', 'simonov-ai-site-manager' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<tr><td>Claude</td><td><code>Claude-User</code></td><td><code>ClaudeBot</code>, <code>Claude-SearchBot</code></td></tr>
					<tr><td>ChatGPT</td><td><code>ChatGPT-User</code></td><td><code>GPTBot</code>, <code>OAI-SearchBot</code></td></tr>
					<tr><td>Perplexity</td><td><code>Perplexity-User</code></td><td><code>PerplexityBot</code></td></tr>
				</tbody>
			</table>
			<p style="max-width:880px;">
				<?php self::e_kses( __( 'Allowing the user-initiated agent does <strong>not</strong> open the site to AI training crawlers. Those arrive under the other names, and you can keep blocking every one of them.', 'simonov-ai-site-manager' ) ); ?>
			</p>

			<p style="max-width:880px;margin-bottom:4px;"><?php self::e_kses( __( 'To check this site from any machine with <code>curl</code>:', 'simonov-ai-site-manager' ) ); ?></p>
			<p style="display:flex;gap:6px;align-items:center;max-width:880px;">
				<input type="text" readonly style="flex:1;font-family:monospace;" value="<?php echo esc_attr( $ua_probe ); ?>">
				<button type="button" class="button wpmcp-copy2" data-copy="<?php echo esc_attr( $ua_probe ); ?>"><?php echo esc_html( $copy_label ); ?></button>
			</p>
			<p class="description" style="max-width:880px;margin-top:0;">
				<?php self::e_kses( __( '<strong>200</strong> means nothing is blocking. A <strong>403</strong>, <strong>405</strong>, <strong>406</strong> or <strong>418</strong> — especially as a plain HTML error page rather than WordPress output — means the request never reached WordPress at all. Compare against the same command without the <code>-A</code> option: if that one succeeds, the user agent is the only difference, and the block is confirmed.', 'simonov-ai-site-manager' ) ); ?>
			</p>

			<p style="max-width:880px;margin-bottom:4px;"><?php esc_html_e( 'Where such a filter normally lives, worth checking in this order:', 'simonov-ai-site-manager' ); ?></p>
			<ul style="max-width:880px;list-style:disc;margin-left:22px;">
				<li><?php self::e_kses( __( '<strong>Your hosting control panel</strong> — an option along the lines of "Block AI bots", "AI crawler protection" or "Anti-scraping". If you cannot find one, ask support: on shared hosting the rule sits in the server\'s own nginx or Apache config, where no plugin and no <code>.htaccess</code> of yours can override it.', 'simonov-ai-site-manager' ) ); ?></li>
				<li><?php self::e_kses( __( '<strong>Cloudflare</strong> or a similar CDN — Security → Bots → "Block AI Scrapers and Crawlers", or a custom WAF rule matching the user agent.', 'simonov-ai-site-manager' ) ); ?></li>
				<li><?php self::e_kses( __( '<strong>A security or AI-blocking plugin</strong> — Wordfence and friends can filter by user agent, and "block AI" plugins add these names by default.', 'simonov-ai-site-manager' ) ); ?></li>
			</ul>
			<p class="description" style="max-width:880px;">
				<?php esc_html_e( 'Ask for the user-initiated agent to be removed from the block list by name. Blocking it is rarely deliberate: these lists are usually copied wholesale from a published crawler list, without noticing that one entry on it is how your own integrations reach the site.', 'simonov-ai-site-manager' ); ?>
			</p>

		</div>
		<?php
	}
}
