<?php

// Load local configuration and Composer's generated class autoloader.
$config = require __DIR__ . '/config.php';
$composerLoader = require __DIR__ . '/vendor/autoload.php';
$composerLoader->addPsr4('PlateGame\\', __DIR__ . '/src/');

return $config;
