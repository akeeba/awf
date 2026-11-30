<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

/**
 * Pin the request environment Uri::base() derives the site's URL from.
 *
 * Under the PHP CLI, SCRIPT_NAME is the path phpunit was started with. `vendor/bin/phpunit` makes it relative, so
 * Uri::base() returned http://localhostvendor/bin/ (a different host) and every "internal" URL in the tests counted as
 * external. Composer starts phpunit by its absolute path, which only happened to work. Tests which need other values
 * still set (and restore) their own.
 */
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF']    = '/index.php';
