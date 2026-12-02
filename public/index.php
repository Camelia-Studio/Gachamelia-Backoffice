<?php

declare(strict_types=1);

use App\Kernel;

$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';

// Hébergement mutualisé : la racine pointe sur le projet et le .htaccess réécrit vers public/.
// On masque le segment /public pour que les URL générées restent propres.
if (str_ends_with($scriptName, '/public/index.php')) {
    $publicScriptName = substr(
        $scriptName,
        0,
        -strlen('/public/index.php'),
    ).'/index.php';

    $_SERVER['SCRIPT_NAME'] = $publicScriptName;
    $_SERVER['PHP_SELF'] = $publicScriptName;
}

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context): Kernel {
    return new Kernel(
        $context['APP_ENV'],
        (bool) $context['APP_DEBUG'],
    );
};
