<?php
/**
 * The email bridge: route wp_mail through bext's managed email send.
 *
 * Hooks `pre_wp_mail` (WP 5.7+): on a successful bext send we short-circuit
 * (return true); otherwise we return $short (null) so WordPress's native
 * wp_mail runs as a fallback. Every path fails OPEN — if bext can't take the
 * work, nothing is lost.
 *
 * On a *transient* bext failure (transport error, timeout, 5xx, 429) the message
 * is also handed to the Retry module, which re-attempts it shortly after (via the
 * bext queue when reachable, else a wp-cron single event) up to a max-attempts
 * cap — while STILL falling open to native wp_mail right now, so the user is
 * never left waiting on a retry. Non-transient failures (4xx, no SMTP config)
 * only fall open; retrying them would just fail again.
 *
 * Adapted from bext-wp's SDK bridge (send_mail / parse_headers /
 * build_attachments).
 *
 * @package Inklura\Mail
 */

namespace Inklura\Mail;

defined( 'ABSPATH' ) || exit;

class Mailer {

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register(): void {
		// From name / email overrides are independent of routing — they apply to
		// native wp_mail too, so register them whenever configured.
		add_filter( 'wp_mail_from', array( $this, 'filter_from' ), 99 );
		add_filter( 'wp_mail_from_name', array( $this, 'filter_from_name' ), 99 );

		if ( ! $this->plugin->routing_enabled() ) {
			return;
		}
		// pre_wp_mail (WP 5.7+): return non-null to short-circuit wp_mail.
		add_filter( 'pre_wp_mail', array( $this, 'send_mail' ), 10, 2 );
	}

	/**
	 * Override the From email address (wp_mail_from filter).
	 *
	 * @param string $from Current From email.
	 * @return string
	 */
	public function filter_from( $from ) {
		$override = trim( (string) $this->plugin->resolved( 'from_email', '' ) );
		if ( '' !== $override && is_email( $override ) ) {
			return $override;
		}
		return $from;
	}

	/**
	 * Override the From name (wp_mail_from_name filter).
	 *
	 * @param string $name Current From name.
	 * @return string
	 */
	public function filter_from_name( $name ) {
		$override = trim( (string) $this->plugin->resolved( 'from_name', '' ) );
		if ( '' !== $override ) {
			return $override;
		}
		return $name;
	}

	// ---------------------------------------------------------------------
	// Content-type detection
	// ---------------------------------------------------------------------

	/**
	 * Resolve the effective content type for a message, honoring (in order):
	 * an explicit Content-Type header, then the `wp_mail_content_type` filter
	 * (what add-ons like the block editor use), then a text/plain default.
	 *
	 * Returns the lowercased MIME type only (no charset), e.g. 'text/html'.
	 *
	 * @param array<string,string> $headers Parsed (lowercase-keyed) headers.
	 * @return string
	 */
	public function content_type( array $headers ): string {
		$ct = '';
		if ( ! empty( $headers['content-type'] ) ) {
			$ct = (string) $headers['content-type'];
		} else {
			// Same hook wp_mail() itself consults; lets plugins force HTML globally.
			$ct = (string) apply_filters( 'wp_mail_content_type', 'text/plain' );
		}
		// Strip any ";charset=..." / boundary suffix and normalise.
		if ( false !== strpos( $ct, ';' ) ) {
			$ct = substr( $ct, 0, strpos( $ct, ';' ) );
		}
		$ct = strtolower( trim( $ct ) );
		return '' === $ct ? 'text/plain' : $ct;
	}

	/** Is the given content type an HTML body? */
	public function is_html_type( string $content_type ): bool {
		return false !== strpos( $content_type, 'text/html' );
	}

	/**
	 * Derive a readable plain-text alternative from an HTML body. Public + pure so
	 * it can be unit-tested. Strips scripts/styles, converts a few block-level
	 * tags to newlines, removes the rest, and decodes entities.
	 *
	 * @param string $html
	 * @return string
	 */
	public function html_to_text( string $html ): string {
		if ( '' === trim( $html ) ) {
			return '';
		}
		// Drop content of <script>/<style> wholesale.
		$text = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $html );
		$text = null === $text ? $html : $text;

		// Turn <br> and block-closers into newlines so structure survives.
		$text = preg_replace( '#<br\s*/?>#i', "\n", $text );
		$text = preg_replace( '#</(p|div|h[1-6]|li|tr|table|blockquote)\s*>#i', "\n", $text );
		$text = preg_replace( '#<li[^>]*>#i', '- ', $text );

		// Strip all remaining tags.
		$text = wp_strip_all_tags( $text );

		// Decode entities to their characters.
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );

		// Collapse excessive whitespace: trailing spaces per line, >2 blank lines.
		$text = preg_replace( '/[ \t]+\n/', "\n", $text );
		$text = preg_replace( "/\n{3,}/", "\n\n", $text );

		return trim( $text );
	}

	/**
	 * Build the email/send payload from wp_mail $atts. Exposed (public) so it can
	 * be unit-tested directly. Returns null when there are no recipients.
	 *
	 * When the body is HTML we ALSO derive and attach a plain-text alternative
	 * (multipart), so clients that can't render HTML still get readable content.
	 *
	 * @param array $atts to, subject, message, headers, attachments.
	 * @return array<string,mixed>|null
	 */
	public function build_payload( array $atts ) {
		$to = isset( $atts['to'] ) ? $atts['to'] : array();
		if ( is_string( $to ) ) {
			$to = array_map( 'trim', explode( ',', $to ) );
		}
		$to = array_values( array_filter( (array) $to ) );
		if ( empty( $to ) ) {
			return null;
		}

		$headers      = $this->parse_headers( isset( $atts['headers'] ) ? $atts['headers'] : array() );
		$message      = (string) ( isset( $atts['message'] ) ? $atts['message'] : '' );
		$content_type = $this->content_type( $headers );
		$is_html      = $this->is_html_type( $content_type );

		$payload = array(
			'to'      => $to,
			'subject' => (string) ( isset( $atts['subject'] ) ? $atts['subject'] : '' ),
		);
		if ( $is_html ) {
			$payload['html'] = $message;
			// Multipart: derive a plain-text alternative so non-HTML clients get a
			// readable body. Allow opting out / overriding via filter.
			$text = $this->html_to_text( $message );

			/**
			 * Filter the derived plain-text alternative for an HTML email.
			 *
			 * @param string $text    The auto-derived plain text.
			 * @param string $message The original HTML body.
			 */
			$text = (string) apply_filters( 'inklura/inklura-mail/text_alternative', $text, $message );
			if ( '' !== trim( $text ) ) {
				$payload['text'] = $text;
			}
		} else {
			$payload['text'] = $message;
		}

		// Reply-To: header wins; otherwise apply the configured default Reply-To.
		if ( ! empty( $headers['reply-to'] ) ) {
			$payload['reply_to'] = $headers['reply-to'];
		} else {
			$reply_to = trim( (string) $this->plugin->resolved( 'reply_to', '' ) );
			if ( '' !== $reply_to ) {
				$payload['reply_to'] = $reply_to;
			}
		}

		// From: header on the message wins; otherwise apply the configured override.
		if ( ! empty( $headers['from'] ) ) {
			$payload['from'] = $headers['from'];
		} else {
			$from = $this->configured_from();
			if ( '' !== $from ) {
				$payload['from'] = $from;
			}
		}

		if ( ! empty( $headers['cc'] ) ) {
			$payload['cc'] = array_values( array_filter( array_map( 'trim', explode( ',', $headers['cc'] ) ) ) );
		}
		if ( ! empty( $headers['bcc'] ) ) {
			$payload['bcc'] = array_values( array_filter( array_map( 'trim', explode( ',', $headers['bcc'] ) ) ) );
		}

		return $payload;
	}

	/**
	 * pre_wp_mail handler. Returns true on a successful bext send, or $short
	 * (null) to let WordPress's own wp_mail run as a fallback.
	 *
	 * @param null|bool $short Short-circuit value (null by default).
	 * @param array     $atts  to, subject, message, headers, attachments.
	 * @return null|bool
	 */
	public function send_mail( $short, $atts ) {
		$atts = is_array( $atts ) ? $atts : array();
		try {
			$payload = $this->build_payload( $atts );
			if ( null === $payload ) {
				return $short;
			}

			// Bound attachment size: base64 inflates by ~33% and is held in memory.
			// If the total is large, fall back to native wp_mail (which streams from
			// disk) rather than risk an uncatchable OOM on this request.
			$atts_in   = isset( $atts['attachments'] ) ? $atts['attachments'] : array();
			$max_bytes = (int) apply_filters( 'inklura/inklura-mail/max_attachment_bytes', 15 * 1024 * 1024 );
			if ( $this->attachments_total_bytes( $atts_in ) > $max_bytes ) {
				/** Fires when bext send is skipped and WP falls back. */
				do_action( 'inklura/inklura-mail/fallback', 'attachments-too-large', $atts );
				$this->log( $payload, 'wp', Log::STATUS_FALLBACK, 'attachments-too-large' );
				return $short;
			}
			$attachments = $this->build_attachments( $atts_in );
			if ( ! empty( $attachments ) ) {
				$payload['attachments'] = $attachments;
			}

			$res = $this->sdk_request( '/__bext/sdk/email/send', $payload );
			if ( is_array( $res ) && 200 === $res['code'] ) {
				$decoded = json_decode( $res['body'], true );
				if ( is_array( $decoded ) && ! empty( $decoded['ok'] ) ) {
					$this->log( $payload, 'bext', Log::STATUS_OK, '' );
					return true; // Delivered by bext.
				}
			}

			// bext couldn't take it (no SMTP config, error, unreachable). Surface
			// the reason and fall back so nothing is silently dropped.
			$reason = $this->describe_failure( $res );
			do_action( 'inklura/inklura-mail/fallback', $res, $payload );

			// On a TRANSIENT failure, also schedule a background bext retry (the
			// fall-open below still delivers the message right now). Transient =
			// worth trying again later; permanent = don't bother.
			$scheduled = false;
			if ( $this->is_transient_failure( $res ) ) {
				$scheduled = $this->schedule_retry( $payload, 1, $reason );
			}

			$note = $scheduled ? ( $reason . ' (retry scheduled)' ) : $reason;
			$this->log( $payload, 'wp', Log::STATUS_FALLBACK, $note );
		} catch ( \Throwable $e ) {
			do_action( 'inklura/inklura-mail/fallback', $e, $atts );
			$this->log_raw( $atts, 'wp', Log::STATUS_FAIL, 'exception: ' . $e->getMessage() );
		}
		return $short; // null → WordPress sends it the normal way.
	}

	// ---------------------------------------------------------------------
	// Retry orchestration
	// ---------------------------------------------------------------------

	/**
	 * Decide whether a failure is worth retrying. Transient: transport/timeout
	 * errors (WP_Error), HTTP 0 (unreachable), 408, 425, 429, and any 5xx.
	 * Permanent: other 4xx and a 200-with-ok:false (a real bext rejection, e.g.
	 * no SMTP configured). Pure; unit-tested.
	 *
	 * @param array|\WP_Error|mixed $res sdk_request result.
	 * @return bool
	 */
	public function is_transient_failure( $res ): bool {
		if ( is_wp_error( $res ) ) {
			return true; // Couldn't even reach bext.
		}
		if ( ! is_array( $res ) ) {
			return false;
		}
		$code = isset( $res['code'] ) ? (int) $res['code'] : 0;
		if ( 0 === $code ) {
			return true; // No/garbled response.
		}
		if ( in_array( $code, array( 408, 425, 429 ), true ) ) {
			return true;
		}
		if ( $code >= 500 && $code <= 599 ) {
			return true;
		}
		return false; // 200/ok:false and other 4xx are permanent.
	}

	/**
	 * Hand a failed payload to the Retry module for a later re-attempt. Returns
	 * true when a retry was actually scheduled.
	 *
	 * @param array<string,mixed> $payload The email/send payload.
	 * @param int                 $attempt The attempt number that just failed (1-based).
	 * @param string              $reason  Failure reason (for the log).
	 * @return bool
	 */
	private function schedule_retry( array $payload, int $attempt, string $reason ): bool {
		$retry = $this->plugin->module( 'retry' );
		if ( ! ( $retry instanceof Retry ) ) {
			return false;
		}
		return $retry->schedule( $payload, $attempt, $reason );
	}

	/**
	 * Send a payload to bext directly (used by the Retry module on a re-attempt).
	 * Returns ['ok'=>bool, 'transient'=>bool, 'reason'=>string]. Never throws.
	 *
	 * @param array<string,mixed> $payload
	 * @return array{ok:bool,transient:bool,reason:string}
	 */
	public function attempt_send( array $payload ): array {
		try {
			$res = $this->sdk_request( '/__bext/sdk/email/send', $payload );
			if ( is_array( $res ) && 200 === $res['code'] ) {
				$decoded = json_decode( $res['body'], true );
				if ( is_array( $decoded ) && ! empty( $decoded['ok'] ) ) {
					return array(
						'ok'        => true,
						'transient' => false,
						'reason'    => '',
					);
				}
			}
			return array(
				'ok'        => false,
				'transient' => $this->is_transient_failure( $res ),
				'reason'    => $this->describe_failure( $res ),
			);
		} catch ( \Throwable $e ) {
			return array(
				'ok'        => false,
				'transient' => true,
				'reason'    => 'exception: ' . $e->getMessage(),
			);
		}
	}

	// ---------------------------------------------------------------------
	// Transport
	// ---------------------------------------------------------------------

	/**
	 * POST a JSON payload to a bext SDK endpoint over loopback with the
	 * X-Bext-App-Id header. Returns ['code'=>int,'body'=>string] or a WP_Error.
	 *
	 * @param string $path    e.g. '/__bext/sdk/email/send'.
	 * @param array  $payload JSON-encodable body.
	 * @return array|\WP_Error
	 */
	public function sdk_request( string $path, array $payload ) {
		$headers = array(
			'Content-Type'  => 'application/json',
			'X-Bext-App-Id' => $this->plugin->app_id(),
			'Host'          => $this->plugin->canonical_host(),
		);

		/**
		 * Filter the request timeout (seconds) for the bext email send call.
		 *
		 * @param int $timeout Seconds.
		 */
		$timeout = (int) apply_filters( 'inklura/inklura-mail/request_timeout', 8 );

		$res = wp_remote_post(
			$this->plugin->endpoint_base() . $path,
			array(
				'method'      => 'POST',
				'timeout'     => max( 1, $timeout ),
				'blocking'    => true,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $res ),
			'body' => (string) wp_remote_retrieve_body( $res ),
		);
	}

	/**
	 * Human-readable failure reason from an sdk_request result.
	 *
	 * @param array|\WP_Error|mixed $res
	 * @return string
	 */
	private function describe_failure( $res ): string {
		if ( is_wp_error( $res ) ) {
			return 'transport: ' . $res->get_error_message();
		}
		if ( is_array( $res ) ) {
			$code    = isset( $res['code'] ) ? (int) $res['code'] : 0;
			$decoded = isset( $res['body'] ) ? json_decode( (string) $res['body'], true ) : null;
			if ( is_array( $decoded ) && ! empty( $decoded['error'] ) ) {
				return 'http ' . $code . ': ' . sanitize_text_field( (string) $decoded['error'] );
			}
			return 'http ' . $code;
		}
		return 'unknown';
	}

	// ---------------------------------------------------------------------
	// From / headers / attachments helpers
	// ---------------------------------------------------------------------

	/** The configured From header value ("Name <email>" / "email" / ""). */
	private function configured_from(): string {
		$email = trim( (string) $this->plugin->resolved( 'from_email', '' ) );
		$name  = trim( (string) $this->plugin->resolved( 'from_name', '' ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return '';
		}
		if ( '' !== $name ) {
			return sprintf( '%s <%s>', $name, $email );
		}
		return $email;
	}

	/**
	 * Normalize wp_mail headers (string or array) into a lowercase-keyed map.
	 *
	 * @param string|string[] $headers Raw headers.
	 * @return array<string,string>
	 */
	private function parse_headers( $headers ): array {
		$out = array();
		if ( empty( $headers ) ) {
			return $out;
		}
		if ( is_string( $headers ) ) {
			$headers = preg_split( "/\r\n|\n|\r/", $headers );
		}
		foreach ( (array) $headers as $line ) {
			$line = (string) $line;
			if ( false === strpos( $line, ':' ) ) {
				continue;
			}
			list( $name, $value ) = explode( ':', $line, 2 );

			$name  = strtolower( trim( $name ) );
			$value = trim( $value );

			// WordPress accepts more than one Cc or Bcc line.
			if ( ( 'cc' === $name || 'bcc' === $name ) && isset( $out[ $name ] ) ) {
				$out[ $name ] .= ', ' . $value;
			} else {
				$out[ $name ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Total on-disk size of the given attachment paths (readable ones only).
	 *
	 * @param string|string[] $attachments File paths.
	 */
	private function attachments_total_bytes( $attachments ): int {
		$total = 0;
		foreach ( (array) $attachments as $path ) {
			$path = (string) $path;
			if ( '' !== $path && @is_readable( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$size   = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$total += is_int( $size ) ? $size : 0;
			}
		}
		return $total;
	}

	/**
	 * Read attachment files and base64-encode them for the email/send API.
	 *
	 * @param string|string[] $attachments File paths.
	 * @return array<int,array{filename:string,content_type:string,content_base64:string}>
	 */
	private function build_attachments( $attachments ): array {
		$out = array();
		foreach ( (array) $attachments as $path ) {
			$path = (string) $path;
			if ( '' === $path || ! @is_readable( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				continue;
			}
			$data = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $data ) {
				continue;
			}
			$out[] = array(
				'filename'       => basename( $path ),
				'content_type'   => $this->guess_mime( $path ),
				'content_base64' => base64_encode( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			);
		}
		return $out;
	}

	/**
	 * Best-effort MIME type for an attachment path.
	 *
	 * @param string $path
	 * @return string
	 */
	private function guess_mime( string $path ): string {
		if ( function_exists( 'mime_content_type' ) ) {
			$mime = @mime_content_type( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_string( $mime ) && '' !== $mime ) {
				return $mime;
			}
		}
		if ( function_exists( 'wp_check_filetype' ) ) {
			$ft = wp_check_filetype( $path );
			if ( ! empty( $ft['type'] ) ) {
				return (string) $ft['type'];
			}
		}
		return 'application/octet-stream';
	}

	// ---------------------------------------------------------------------
	// Logging
	// ---------------------------------------------------------------------

	/**
	 * Record a send into the mail log (if logging + a Log module are available).
	 *
	 * @param array  $payload The email/send payload (has to/subject).
	 * @param string $via     'bext' | 'wp'.
	 * @param string $status  One of Log::STATUS_* (ok|fail|fallback).
	 * @param string $note    Optional failure reason / note.
	 */
	private function log( array $payload, string $via, string $status, string $note ): void {
		$log = $this->log_module();
		if ( null === $log || ! $this->plugin->logging_enabled() ) {
			return;
		}
		$to = isset( $payload['to'] ) ? (array) $payload['to'] : array();
		$log->record(
			array(
				'to'      => implode( ', ', array_map( 'strval', $to ) ),
				'subject' => (string) ( isset( $payload['subject'] ) ? $payload['subject'] : '' ),
				'via'     => $via,
				'status'  => $status,
				'note'    => $note,
			)
		);
	}

	/**
	 * Log directly from raw $atts (used in the exception path where building the
	 * payload may have failed).
	 *
	 * @param array  $atts
	 * @param string $via
	 * @param string $status One of Log::STATUS_*.
	 * @param string $note
	 */
	private function log_raw( array $atts, string $via, string $status, string $note ): void {
		$log = $this->log_module();
		if ( null === $log || ! $this->plugin->logging_enabled() ) {
			return;
		}
		$to = isset( $atts['to'] ) ? $atts['to'] : array();
		if ( is_array( $to ) ) {
			$to = implode( ', ', array_map( 'strval', $to ) );
		}
		$log->record(
			array(
				'to'      => (string) $to,
				'subject' => (string) ( isset( $atts['subject'] ) ? $atts['subject'] : '' ),
				'via'     => $via,
				'status'  => $status,
				'note'    => $note,
			)
		);
	}

	/** @return Log|null */
	private function log_module() {
		$mod = $this->plugin->module( 'log' );
		return ( $mod instanceof Log ) ? $mod : null;
	}
}
