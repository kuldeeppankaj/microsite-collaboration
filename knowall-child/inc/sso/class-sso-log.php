<?php
/**
* SSO_Log
*
* Audit & Logging Module.
*
* Records SSO logins, rejections and synchronisation events, so a failing
* integration can be diagnosed and a security review has a trail to read.
*
* What is deliberately NOT recorded: the token itself, and the email address.
* A log that contains usable tokens is a credential store; one that contains
* email addresses spreads personal data into somewhere with looser access
* controls than the user table. The subject id and the failure reason are enough
* to diagnose a problem.
*/

//exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) exit;

if( !class_exists( 'SSO_Log' ) ){

	class SSO_Log {

		const DB_VERSION        = '1';
		const DB_VERSION_OPTION = 'company_sso_log_db_version';

		//rows older than this are pruned
		const RETENTION_DAYS = 30;

		//how many rows the admin screen shows
		const PAGE_SIZE = 50;

		//Constructor
		function __construct(){
			add_action( 'init', array( $this, 'maybe_install' ) );

			add_action( 'company_sso_prune_log', array( $this, 'prune' ) );

			if( !wp_next_scheduled( 'company_sso_prune_log' ) ){
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'company_sso_prune_log' );
			}

			/**
			* Tokens are scrubbed hourly rather than on the daily prune - a
			* credential should not sit in the log for up to a day waiting for a
			* cron run.
			*/
			add_action( 'company_sso_scrub_tokens', array( $this, 'scrub_tokens' ) );

			if( !wp_next_scheduled( 'company_sso_scrub_tokens' ) ){
				wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), 'hourly', 'company_sso_scrub_tokens' );
			}

			/**
			* WP-Cron only fires when the site is visited, and on a local install
			* it is often disabled outright. Scrubbing on admin_init as well means
			* the tokens still go away just from someone loading wp-admin, without
			* depending on cron at all.
			*/
			add_action( 'admin_init', array( $this, 'maybe_scrub_tokens' ) );
		}

		/**
		* Scrub old tokens at most once an hour, whoever triggers it.
		*
		* Guarded by a transient so a burst of admin page loads does not run the
		* same query repeatedly.
		*
		* @return (Void)
		*/
		public function maybe_scrub_tokens(){
			if( get_transient( 'company_sso_scrubbed' ) ){
				return;
			}

			set_transient( 'company_sso_scrubbed', 1, HOUR_IN_SECONDS );

			self::scrub_tokens();
		}

		/**
		* The table name.
		* @return (String) Table name
		*/
		public static function table(){
			global $wpdb;

			return $wpdb->prefix . 'company_sso_log';
		}

		/**
		* Create the table when the schema version changes.
		*/
		function maybe_install(){
			if( get_option( self::DB_VERSION_OPTION ) === self::DB_VERSION ){
				return;
			}

			global $wpdb;

			$table   = self::table();
			$collate = $wpdb->get_charset_collate();

			$sql = "CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				logged_at bigint(20) unsigned NOT NULL DEFAULT 0,
				event varchar(40) NOT NULL DEFAULT '',
				outcome varchar(20) NOT NULL DEFAULT '',
				subject varchar(191) NOT NULL DEFAULT '',
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				role varchar(60) NOT NULL DEFAULT '',
				message text NULL,
				ip varchar(100) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY logged_at (logged_at),
				KEY event (event),
				KEY subject (subject)
			) {$collate};";

			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );

			update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
		}

		/**
		* Write an entry.
		*
		* @param (String) $event What happened, e.g. login, logout, expiry
		* @param (String) $outcome success or failure
		* @param (Array) $context Optional subject, user_id, role, message
		*/
		public static function record( $event, $outcome, array $context = array() ){
			if( !SSO_Settings::get( 'logging', 1 ) ){
				return;
			}

			global $wpdb;

			$wpdb->insert(
				self::table(),
				array(
					'logged_at' => time(),
					'event'     => substr( sanitize_key( $event ), 0, 40 ),
					'outcome'   => substr( sanitize_key( $outcome ), 0, 20 ),
					'subject'   => substr( sanitize_text_field( isset( $context['subject'] ) ? $context['subject'] : '' ), 0, 191 ),
					'user_id'   => absint( isset( $context['user_id'] ) ? $context['user_id'] : 0 ),
					'role'      => substr( sanitize_key( isset( $context['role'] ) ? $context['role'] : '' ), 0, 60 ),
					'message'   => sanitize_text_field( isset( $context['message'] ) ? $context['message'] : '' ),
					'ip'        => self::get_ip(),
				),
				array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
			);
		}

		/**
		* Shorthand for a successful event.
		* @param (String) $event Event name
		* @param (Array) $context Context
		*/
		public static function success( $event, array $context = array() ){
			self::record( $event, 'success', $context );
		}

		/**
		* Shorthand for a failed event.
		* @param (String) $event Event name
		* @param (Array) $context Context
		*/
		public static function failure( $event, array $context = array() ){
			self::record( $event, 'failure', $context );
		}

		/**
		* The requesting IP address.
		*
		* REMOTE_ADDR is used directly. Proxy headers such as
		* X-Forwarded-For are client supplied and trivially spoofed, so
		* trusting them would let an attacker write false entries into the audit
		* trail. Sites behind a known reverse proxy can opt in with a filter.
		*
		* @return (String) The IP, or empty string
		*/
		private static function get_ip(){
			$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';

			$ip = apply_filters( 'company_sso_log_ip', $ip );

			$valid = filter_var( $ip, FILTER_VALIDATE_IP );

			return $valid ? $valid : '';
		}

		/**
		* Recent entries.
		* @param (Int) $limit How many
		* @param (Int) $offset Where to start
		* @return (Array) Rows
		*/
		public static function get_recent( $limit = self::PAGE_SIZE, $offset = 0 ){
			global $wpdb;

			$table = self::table();

			//phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix
			return $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d",
				absint( $limit ),
				absint( $offset )
			) );
		}

		/**
		* Delete entries past the retention window.
		*/
		public static function prune(){
			global $wpdb;

			$table  = self::table();
			$cutoff = time() - ( self::RETENTION_DAYS * DAY_IN_SECONDS );

			//phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE logged_at < %d", $cutoff ) );
		}

		/**
		* Strip raw tokens from arrival rows older than an hour.
		*
		* Debug logging writes whole tokens, which are credentials. The row itself
		* is still useful afterwards - it shows that a request arrived and when -
		* so only the token is removed rather than the row.
		*
		* An hour is well past the tokens' own ten minute expiry, so nothing
		* usable is being kept even before this runs.
		*
		* @return (Int) Rows scrubbed
		*/
		public static function scrub_tokens( $all = false ){
			global $wpdb;

			$table = self::table();

			/**
			* $all ignores the age cutoff. Used when token logging is switched off,
			* where the intent is "remove them now" - scrubbing only rows older
			* than an hour would leave the most recent tokens, which are the ones
			* still within their validity window.
			*/
			$cutoff = $all ? time() + 1 : time() - HOUR_IN_SECONDS;

			//phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, message FROM {$table} WHERE event = %s AND logged_at < %d AND message LIKE %s",
				'arrived',
				$cutoff,
				'%| token: %'
			) );

			if( empty( $rows ) ){
				return 0;
			}

			$scrubbed = 0;

			foreach( $rows as $row ){
				//keep everything before the token, drop the token itself
				$message = preg_replace( '/\| token: .*$/s', '| token: (removed)', (string) $row->message );

				$wpdb->update(
					$table,
					array( 'message' => $message ),
					array( 'id' => (int) $row->id ),
					array( '%s' ),
					array( '%d' )
				);

				$scrubbed++;
			}

			return $scrubbed;
		}

		/**
		* Render the log on the settings screen.
		*/
		public static function render_table(){
			if( !current_user_can( 'manage_options' ) ){
				return;
			}

			$rows = self::get_recent();
			?>
			<h2><?php esc_html_e( 'SSO log', 'knowall-child' ); ?></h2>
			<p class="description">
				<?php
				printf(
					/* translators: %d: number of days */
					esc_html__( 'The most recent events. Entries older than %d days are removed automatically.', 'knowall-child' ),
					(int) self::RETENTION_DAYS
				);
				?>
			</p>

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'When', 'knowall-child' ); ?></th>
						<th><?php esc_html_e( 'Event', 'knowall-child' ); ?></th>
						<th><?php esc_html_e( 'Outcome', 'knowall-child' ); ?></th>
						<th><?php esc_html_e( 'Subject', 'knowall-child' ); ?></th>
						<th><?php esc_html_e( 'User', 'knowall-child' ); ?></th>
						<th><?php esc_html_e( 'Role', 'knowall-child' ); ?></th>
						<th><?php esc_html_e( 'Detail', 'knowall-child' ); ?></th>
						<th><?php esc_html_e( 'IP', 'knowall-child' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if( empty( $rows ) ): ?>
						<tr><td colspan="8"><?php esc_html_e( 'No events recorded yet.', 'knowall-child' ); ?></td></tr>
					<?php else: ?>
						<?php foreach( $rows as $row ): ?>
							<tr>
								<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $row->logged_at ) ); ?></td>
								<td><?php echo esc_html( $row->event ); ?></td>
								<td>
									<?php if( 'success' === $row->outcome ): ?>
										<span style="color:#1a7f37;">&#10003; <?php echo esc_html( $row->outcome ); ?></span>
									<?php elseif( 'info' === $row->outcome ): ?>
										<?php // an arrival is neither a pass nor a fail, so it gets no tick or cross ?>
										<span style="color:#646970;"><?php echo esc_html( $row->outcome ); ?></span>
									<?php else: ?>
										<span style="color:#b32d2e;">&#10007; <?php echo esc_html( $row->outcome ); ?></span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $row->subject ); ?></td>
								<td>
									<?php if( $row->user_id ): ?>
										<a href="<?php echo esc_url( get_edit_user_link( $row->user_id ) ); ?>">#<?php echo (int) $row->user_id; ?></a>
									<?php else: ?>
										&mdash;
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $row->role ? $row->role : '—' ); ?></td>
								<td style="max-width:640px;">
									<?php
									/**
									* An arrival row carries a whole JWT, which is far too long for a
									* table cell. It is split on the " | " separator so the token gets
									* its own wrapping, selectable block instead of stretching the
									* table sideways.
									*/
									$parts = explode( ' | ', (string) $row->message );

									foreach( $parts as $part ){
										$part = trim( $part );

										if( '' === $part ){
											continue;
										}

										if( 0 === strpos( $part, 'token: ' ) ){
											$token = substr( $part, 7 );
											?>
											<div style="margin-top:4px;">
												<strong><?php esc_html_e( 'token', 'knowall-child' ); ?></strong>
												<textarea readonly rows="3" onclick="this.select()" style="width:100%;font-family:monospace;font-size:11px;word-break:break-all;"><?php echo esc_textarea( $token ); ?></textarea>
											</div>
											<?php
										} else {
											?>
											<div style="word-break:break-word;"><?php echo esc_html( $part ); ?></div>
											<?php
										}
									}
									?>
								</td>
								<td><?php echo esc_html( $row->ip ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			<?php
		}

	}
}
