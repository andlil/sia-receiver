<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
$GLOBALS['APP_CONFIG'] = require APP_ROOT . '/config.php';
date_default_timezone_set($GLOBALS['APP_CONFIG']['timezone']);

spl_autoload_register(static function (string $class): void {
    $file = APP_ROOT . '/lib/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});
require_once APP_ROOT . '/lib/Sia.php'; // also defines SiaException
