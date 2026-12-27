<?php

declare(strict_types=1);

$loader = require __DIR__ . '/../vendor/autoload.php';

// Register workspace sibling SDK when not yet published/installed in vendor/
$localLinkedInApi = __DIR__ . '/../../linkedin-api-anibal/src/';
if (is_dir($localLinkedInApi)) {
    $loader->addPsr4('Anibalealvarezs\\LinkedInApi\\', $localLinkedInApi);
}
$loader->addPsr4('Anibalealvarezs\\LinkedInHubDriver\\Tests\\', __DIR__ . '/');
