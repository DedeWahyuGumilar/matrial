<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

/*
|--------------------------------------------------------------------------
| cPanel Separated Core Directory Path
|--------------------------------------------------------------------------
| In production cPanel: /home/user/public_html -> /home/user/toko_core
*/
$corePath = env_path_override() ?: dirname(__DIR__).'/toko_core';

function env_path_override(): ?string
{
    $override = getenv('LARAVEL_CORE_PATH');

    return is_string($override) && $override !== '' ? $override : null;
}

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = $corePath.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require $corePath.'/vendor/autoload.php';

// Bootstrap Laravel and bind public_html as public path...
/** @var Application $app */
$app = require_once $corePath.'/bootstrap/app.php';
$app->usePublicPath(__DIR__);

$app->handleRequest(Request::capture());
