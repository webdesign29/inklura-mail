<?php
/**
 * Unit tests for the Mailer: header parsing and wp_mail $atts → bext payload
 * mapping. WP-free (uses the shared stub bootstrap).
 *
 * Run: php tests/unit/MailerPayloadTest.php
 *
 * @package Inklura\Mail
 */

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../../src/Plugin.php';
require __DIR__ . '/../../src/Mailer.php';

use Inklura\Mail\Plugin;
use Inklura\Mail\Mailer;

$failures = 0;
$check    = function ( $cond, $label ) use ( &$failures ) {
	echo ( $cond ? '  ok   ' : '  FAIL ' ) . $label . "\n";
	if ( ! $cond ) {
		++$failures;
	}
};

im_test_reset();
$plugin = Plugin::instance();
$plugin->flush_settings_cache();
$mailer = new Mailer( $plugin );

// --- parse_headers (private, via reflection) ---
$ph = new ReflectionMethod( Mailer::class, 'parse_headers' );
$ph->setAccessible( true );

$h = $ph->invoke( $mailer, "Content-Type: text/html; charset=UTF-8\r\nReply-To: a@b.co" );
$check( ( isset( $h['content-type'] ) ? $h['content-type'] : '' ) === 'text/html; charset=UTF-8', 'parses Content-Type from string' );
$check( ( isset( $h['reply-to'] ) ? $h['reply-to'] : '' ) === 'a@b.co', 'parses Reply-To from string' );

$h = $ph->invoke( $mailer, array( 'From: WP <wp@x.co>', 'Cc: c@x.co' ) );
$check( ( isset( $h['from'] ) ? $h['from'] : '' ) === 'WP <wp@x.co>', 'parses From from array' );
$check( ( isset( $h['cc'] ) ? $h['cc'] : '' ) === 'c@x.co', 'parses Cc from array' );

$check( $ph->invoke( $mailer, '' ) === array(), 'empty headers -> empty map' );
$check( $ph->invoke( $mailer, array( 'no-colon-here' ) ) === array(), 'malformed line ignored' );

// --- build_payload: recipients ---
$check( $mailer->build_payload( array() ) === null, 'no recipients -> null payload' );
$check( $mailer->build_payload( array( 'to' => array() ) ) === null, 'empty to array -> null payload' );

$p = $mailer->build_payload( array( 'to' => 'a@x.co, b@x.co' ) );
$check( is_array( $p ) && $p['to'] === array( 'a@x.co', 'b@x.co' ), 'comma string to -> array, trimmed' );

$p = $mailer->build_payload( array( 'to' => array( 'a@x.co', '', 'b@x.co' ) ) );
$check( is_array( $p ) && $p['to'] === array( 'a@x.co', 'b@x.co' ), 'array to with empties filtered' );

// --- build_payload: text vs html (content-type drives it) ---
$p = $mailer->build_payload(
	array(
		'to'      => 'a@x.co',
		'subject' => 'Hi',
		'message' => '<b>x</b>',
	)
);
$check( isset( $p['text'] ) && ! isset( $p['html'] ), 'no content-type -> text body' );
$check( $p['subject'] === 'Hi', 'subject mapped' );

$p = $mailer->build_payload(
	array(
		'to'      => 'a@x.co',
		'subject' => 'Hi',
		'message' => '<b>x</b>',
		'headers' => 'Content-Type: text/html',
	)
);
$check( isset( $p['html'] ), 'text/html content-type -> html body' );
$check( $p['html'] === '<b>x</b>', 'html body content mapped' );
// Multipart: an HTML body ALSO carries a derived plain-text alternative.
$check( isset( $p['text'] ) && $p['text'] === 'x', 'html body -> derived text alternative (multipart)' );

// Plain-text body has NO html key and the text is the message verbatim.
$p = $mailer->build_payload(
	array(
		'to'      => 'a@x.co',
		'message' => 'just text',
	)
);
$check( isset( $p['text'] ) && ! isset( $p['html'] ), 'plain message -> text only, no html' );
$check( $p['text'] === 'just text', 'plain text body verbatim' );

// --- build_payload: reply_to, from, cc, bcc from headers ---
$p = $mailer->build_payload(
	array(
		'to'      => 'a@x.co',
		'headers' => array(
			'Reply-To: r@x.co',
			'From: Site <s@x.co>',
			'Cc: c1@x.co, c2@x.co',
			'Bcc: b1@x.co',
		),
	)
);
$check( ( isset( $p['reply_to'] ) ? $p['reply_to'] : '' ) === 'r@x.co', 'reply_to mapped' );
$check( ( isset( $p['from'] ) ? $p['from'] : '' ) === 'Site <s@x.co>', 'from header wins' );
$check( isset( $p['cc'] ) && $p['cc'] === array( 'c1@x.co', 'c2@x.co' ), 'cc split into array' );
$check( isset( $p['bcc'] ) && $p['bcc'] === array( 'b1@x.co' ), 'bcc split into array' );

// Repeated copy headers can be interleaved and contain comma-separated lists.
$lines = array(
	'Cc: first@example.test, second@example.test',
	'Bcc: hidden@example.test',
	'CC: third@example.test',
	'bCc: other@example.test',
);
foreach ( array( $lines, implode( "\r\n", $lines ) ) as $headers ) {
	$p = $mailer->build_payload(
		array(
			'to'      => 'recipient@example.test',
			'headers' => $headers,
		)
	);
	$check( $p['cc'] === array( 'first@example.test', 'second@example.test', 'third@example.test' ), 'keeps all repeated Cc recipients in order' );
	$check( $p['bcc'] === array( 'hidden@example.test', 'other@example.test' ), 'keeps repeated Bcc recipients separate from Cc' );
}

// --- build_payload: configured From override applies when no From header ---
im_test_reset();
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array(
	'from_name'  => 'My Site',
	'from_email' => 'noreply@example.test',
);
$plugin->flush_settings_cache();
$p = $mailer->build_payload( array( 'to' => 'a@x.co' ) );
$check( ( isset( $p['from'] ) ? $p['from'] : '' ) === 'My Site <noreply@example.test>', 'configured From "Name <email>" applied' );

$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'from_email' => 'noreply@example.test' );
$plugin->flush_settings_cache();
$p = $mailer->build_payload( array( 'to' => 'a@x.co' ) );
$check( ( isset( $p['from'] ) ? $p['from'] : '' ) === 'noreply@example.test', 'configured From email-only applied' );

// Invalid configured email -> no from key.
$GLOBALS['_im_opts'][ Plugin::SETTINGS_OPTION ] = array( 'from_email' => 'not-an-email' );
$plugin->flush_settings_cache();
$p = $mailer->build_payload( array( 'to' => 'a@x.co' ) );
$check( ! isset( $p['from'] ), 'invalid configured From email -> omitted' );

echo $failures ? "\n$failures failure(s)\n" : "\nall passed\n";
exit( $failures ? 1 : 0 );
