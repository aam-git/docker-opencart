<?php
$path = '/usr/src/opencart/system/library/mail/smtp.php';
$source = file_get_contents($path);

if ($source === false) {
	fwrite(STDERR, "smtp.php was not found\n");
	exit(1);
}

$replace = <<<'PHP'
			$lines = explode("\n", $message);

			foreach ($lines as $line) {
				// see https://php.watch/versions/8.2/str_split-empty-string-empty-array
				$results = ($line === '') ? [''] : str_split($line, 998);

				foreach ($results as $result) {
					fputs($handle, $result . "\r\n");
				}
			}
PHP;

$needle4000 = <<<'PHP'
			$length = (mb_detect_encoding($message, mb_detect_order(), true) == 'ASCII') ? 998 : 249;

			$lines = explode("\n", $message);

			foreach ($lines as $line) {
				$results = str_split($line, $length);

				foreach ($results as $result) {
					if (substr(PHP_OS, 0, 3) != 'WIN') {
						fputs($handle, $result . "\r\n");
					} else {
						fputs($handle, str_replace("\n", "\r\n", $result) . "\r\n");
					}
				}
			}
PHP;

$needle401x = <<<'PHP'
			$lines = explode("\n", $message);

			foreach ($lines as $line) {
				$results = str_split($line, 998);

				foreach ($results as $result) {
					fputs($handle, $result . "\r\n");
				}
			}
PHP;

if (substr_count($source, $needle4000) === 1) {
	$updated = str_replace($needle4000, $replace, $source);
} elseif (substr_count($source, $needle401x) === 1) {
	$updated = str_replace($needle401x, $replace, $source);
} else {
	fwrite(STDERR, "smtp.php DATA line-split anchor was not found\n");
	exit(1);
}

if (file_put_contents($path, $updated) === false) {
	fwrite(STDERR, "smtp.php could not be updated\n");
	exit(1);
}
