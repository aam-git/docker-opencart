<?php
/**
 * Send one HTML order-style message through OpenCart's SMTP adaptor and
 * check that Mailpit accepted and parsed it.
 *
 * Environment:
 *   SMTP_HOSTNAME  Mailpit SMTP host (default mailpit)
 *   SMTP_PORT      Mailpit SMTP port (default 1025)
 *   MAILPIT_URL    Mailpit HTTP API base (default http://mailpit:8025)
 *   SMTP_PHP       Optional path to smtp.php
 *   EXPECT_REJECT  If 1, the send must fail and Mailpit must store nothing
 */

$smtp_php = getenv('SMTP_PHP') ?: '';
$candidates = [];

if ($smtp_php !== '') {
	$candidates[] = $smtp_php;
}

$candidates[] = '/usr/src/opencart/system/library/mail/smtp.php';
$candidates[] = '/var/www/html/system/library/mail/smtp.php';

$found = '';
foreach ($candidates as $path) {
	if (is_file($path)) {
		$found = $path;
		break;
	}
}

if ($found === '') {
	fwrite(STDERR, "smtp.php was not found\n");
	exit(1);
}

require $found;

$smtp_hostname = getenv('SMTP_HOSTNAME') ?: 'mailpit';
$smtp_port = (int)(getenv('SMTP_PORT') ?: 1025);
$mailpit_url = rtrim(getenv('MAILPIT_URL') ?: 'http://mailpit:8025', '/');
$expect_reject = getenv('EXPECT_REJECT') === '1';

if (!putenv('SERVER_NAME=opencart.local')) {
	fwrite(STDERR, "SERVER_NAME could not be set\n");
	exit(1);
}

$subject = 'Order confirmation ' . gmdate('YmdHis');
$html = '<p>Thank you for your order.</p><p>Order ID: <strong>1234</strong></p>';
$text = "Thank you for your order.\nOrder ID: 1234";

$mail = new \Opencart\System\Library\Mail\Smtp([
	'to' => 'customer@example.com',
	'from' => 'store@example.com',
	'sender' => 'Your Store',
	'subject' => $subject,
	'html' => $html,
	'text' => $text,
	'smtp_hostname' => $smtp_hostname,
	'smtp_port' => $smtp_port,
	'smtp_timeout' => 15,
]);

http_request('DELETE', $mailpit_url . '/api/v1/messages');

$send_error = '';

try {
	$mail->send();
} catch (Throwable $e) {
	$send_error = $e->getMessage();
}

if ($expect_reject) {
	if ($send_error === '') {
		fwrite(STDERR, "Expected SMTP DATA to be rejected, but the send succeeded\n");
		exit(1);
	}

	echo "UNPATCHED_SEND_FAILED: {$send_error}\n";
} elseif ($send_error !== '') {
	fwrite(STDERR, "SMTP_SEND_FAIL: {$send_error}\n");
	exit(1);
} else {
	echo "SMTP_SEND_OK\n";
}

$messages_json = http_request('GET', $mailpit_url . '/api/v1/messages');
$messages = json_decode($messages_json, true);

if (!is_array($messages)) {
	fwrite(STDERR, "Mailpit messages API did not return JSON\n");
	exit(1);
}

$total = $messages['total'] ?? $messages['messages_count'] ?? count($messages['messages'] ?? []);

if ($expect_reject) {
	if ((int)$total !== 0) {
		fwrite(STDERR, "Expected Mailpit to store no messages after a rejected send, found {$total}\n");
		exit(1);
	}

	echo "UNPATCHED_MAILPIT_EMPTY_OK\n";
	exit(0);
}

if ((int)$total < 1 || empty($messages['messages'][0]['ID'])) {
	fwrite(STDERR, "Mailpit stored no messages after a successful send\n");
	echo $messages_json . "\n";
	exit(1);
}

$id = $messages['messages'][0]['ID'];
$detail_json = http_request('GET', $mailpit_url . '/api/v1/message/' . rawurlencode($id));
$detail = json_decode($detail_json, true);

if (!is_array($detail)) {
	fwrite(STDERR, "Mailpit message API did not return JSON\n");
	exit(1);
}

$raw = http_request('GET', $mailpit_url . '/api/v1/message/' . rawurlencode($id) . '/raw');
$decoded_subject = (string)($detail['Subject'] ?? $messages['messages'][0]['Subject'] ?? '');

if (!preg_match('/^Subject:\s*.+/mi', $raw)) {
	fwrite(STDERR, "Raw message is missing the Subject header\n");
	echo $raw . "\n";
	exit(1);
}

if (strpos($decoded_subject, 'Order confirmation') === false) {
	fwrite(STDERR, "Parsed subject does not contain Order confirmation\n");
	echo $detail_json . "\n";
	exit(1);
}

if (!preg_match('/^MIME-Version:\s*1\.0\s*$/mi', $raw)) {
	fwrite(STDERR, "Raw message is missing MIME-Version\n");
	echo $raw . "\n";
	exit(1);
}

if (!preg_match('/Content-Type:\s*multipart\/mixed;\s*boundary="(----=_NextPart_[^"]+)"/i', $raw, $boundary_match)) {
	fwrite(STDERR, "Raw message is missing a multipart/mixed boundary\n");
	echo $raw . "\n";
	exit(1);
}

$boundary = $boundary_match[1];

if (!preg_match('/Content-Type:\s*multipart\/mixed;[^\n]*\n\n--' . preg_quote($boundary, '/') . '/s', $raw)
	&& !preg_match('/Content-Type:\s*multipart\/mixed;[^\r]*\r\n\r\n--' . preg_quote($boundary, '/') . '/', $raw)) {
	fwrite(STDERR, "Raw message is missing the blank line before the first MIME boundary\n");
	echo $raw . "\n";
	exit(1);
}

$html_body = (string)($detail['HTML'] ?? '');
$text_body = (string)($detail['Text'] ?? '');

if (strpos($html_body, 'Thank you for your order') === false && strpos($html_body, 'Order ID') === false) {
	fwrite(STDERR, "Parsed message is missing the HTML part\n");
	echo $detail_json . "\n";
	exit(1);
}

if (strpos($text_body, 'Thank you for your order') === false && strpos($text_body, 'Order ID') === false) {
	fwrite(STDERR, "Parsed message is missing the text part\n");
	echo $detail_json . "\n";
	exit(1);
}

echo "MAILPIT_PARSED_OK boundary={$boundary}\n";
echo "MAILPIT_SUBJECT=" . ($detail['Subject'] ?? '') . "\n";
echo "MAILPIT_HTML_OK\n";
echo "MAILPIT_TEXT_OK\n";

function http_request(string $method, string $url): string {
	$context = stream_context_create([
		'http' => [
			'method' => $method,
			'timeout' => 15,
			'ignore_errors' => true,
		],
	]);

	$result = file_get_contents($url, false, $context);

	if ($result === false) {
		fwrite(STDERR, "HTTP {$method} failed: {$url}\n");
		exit(1);
	}

	return $result;
}
