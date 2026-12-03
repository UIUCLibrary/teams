<?php
/**
 * PHPUnit bootstrap for the Teams module, modelled on Omeka S core's
 * application/test/bootstrap.php.
 *
 * Expects this module to be installed at <omeka-s>/modules/Teams, with Omeka
 * S's dev dependencies installed and application/test/config/database.ini
 * pointing at a disposable database. The Docker stack in docker/ provides all
 * of this; see bin/test.
 *
 * Every run drops the test database, installs a fresh Omeka S schema, and
 * installs and activates Teams in it, so tests always start from a known state.
 */

require dirname(__DIR__, 3) . '/bootstrap.php';

error_reporting(E_ALL);
ini_set('display_errors', '1');

$loader = require OMEKA_PATH . '/vendor/autoload.php';
$loader->addPsr4('Teams\\', dirname(__DIR__) . '/src');
$loader->addPsr4('TeamsTest\\', __DIR__ . '/TeamsTest');

file_put_contents('php://stdout', "Dropping test database schema…\n");
\TeamsTest\DbTestCase::dropSchema();
file_put_contents('php://stdout', "Installing Omeka S test schema…\n");
\TeamsTest\DbTestCase::installSchema();
file_put_contents('php://stdout', "Installing Teams module…\n");
\TeamsTest\DbTestCase::installModule();
