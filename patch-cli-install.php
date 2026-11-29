<?php
$path = '/usr/src/opencart/install/cli_install.php';
$source = file_get_contents($path);

if ($source === false) {
	fwrite(STDERR, "cli_install.php was not found\n");
	exit(1);
}

$needle = "require_once(DIR_SYSTEM . 'startup.php');";
$replace = <<<'PHP'
define('APPLICATION', 'Install');
require_once(DIR_SYSTEM . 'helper/general.php');
require_once(DIR_SYSTEM . 'helper/utf8.php');
if (is_file(DIR_SYSTEM . 'helper/db_schema.php')) {
	require_once(DIR_SYSTEM . 'helper/db_schema.php');
}
require_once(DIR_SYSTEM . 'engine/autoloader.php');
$autoloader = new \Opencart\System\Engine\Autoloader();
$autoloader->register('Opencart\\Install', DIR_APPLICATION);
$autoloader->register('Opencart\\Extension', DIR_EXTENSION);
$autoloader->register('Opencart\\System', DIR_SYSTEM);
if (is_file(DIR_STORAGE . 'vendor/autoload.php')) {
	require_once(DIR_STORAGE . 'vendor/autoload.php');
}
PHP;

if (substr_count($source, $needle) !== 1) {
	fwrite(STDERR, "cli_install.php startup anchor was not found\n");
	exit(1);
}

$updated = str_replace($needle, $replace, $source);
$updated = str_replace('if (!$cloud) {', 'if (empty($cloud)) {', $updated);
$updated = str_replace("\t\t\t\$db->query(\"UPDATE `\" . \$db_prefix . \"product` SET `viewed` = '0'\");\n", '', $updated);

// OpenCart 4.0.0.0 cli_install.php omitted define('APPLICATION', ...) from config.php and admin/config.php.
$cfgAnchor = "\t\t\t\$output = '<?php' . \"\\n\";\n\t\t\t\$output .= '// HTTP' . \"\\n\";";
if (substr_count($updated, $cfgAnchor) === 2) {
	$catalogCfg = "\t\t\t\$output = '<?php' . \"\\n\";\n\t\t\t\$output .= '// APPLICATION' . \"\\n\";\n\t\t\t\$output .= 'define(\\'APPLICATION\\', \\'Catalog\\');' . \"\\n\\n\";\n\t\t\t\$output .= '// HTTP' . \"\\n\";";
	$adminCfg = "\t\t\t\$output = '<?php' . \"\\n\";\n\t\t\t\$output .= '// APPLICATION' . \"\\n\";\n\t\t\t\$output .= 'define(\\'APPLICATION\\', \\'Admin\\');' . \"\\n\\n\";\n\t\t\t\$output .= '// HTTP' . \"\\n\";";
	$pos1 = strpos($updated, $cfgAnchor);
	$updated = substr_replace($updated, $catalogCfg, $pos1, strlen($cfgAnchor));
	$pos2 = strpos($updated, $cfgAnchor);
	$updated = substr_replace($updated, $adminCfg, $pos2, strlen($cfgAnchor));
}

if (file_put_contents($path, $updated) === false) {
	fwrite(STDERR, "cli_install.php could not be updated\n");
	exit(1);
}
