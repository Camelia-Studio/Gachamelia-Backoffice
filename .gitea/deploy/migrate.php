<?php

declare(strict_types=1);

/*
 * Préparation de la nouvelle version sans accès console, lancée par deploy.sh :
 * copie du .env.local de la version en ligne, puis migrations Doctrine.
 *
 * La CI dépose ce fichier dans public/ de la nouvelle version avec l'empreinte SHA-256
 * d'une clé tirée au hasard, l'appelle une fois, puis le supprime avant la mise en ligne.
 */
const MIGRATE_KEY_HASH = '__MIGRATE_KEY_HASH__';
const CURRENT_DIR = '__CURRENT_DIR__';

use App\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Dotenv\Dotenv;

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
    http_response_code(405);
    exit;
}

// Clé lue dans un en-tête : dans l'URL, elle finirait dans les journaux d'Apache.
if (!hash_equals(MIGRATE_KEY_HASH, hash('sha256', (string) ($_SERVER['HTTP_X_MIGRATE_KEY'] ?? '')))) {
    http_response_code(403);
    exit;
}

// Une coupure côté client ne doit pas interrompre une migration en cours.
ignore_user_abort(true);
set_time_limit(300);

// Reste à 500 si PHP s'arrête avant la fin.
http_response_code(500);

$projectDir = dirname(__DIR__);

// Copié d'un dossier à l'autre : les secrets ne passent ni par le FTP ni par la CI.
$currentEnv = dirname($projectDir).'/'.CURRENT_DIR.'/.env.local';
if (!is_file($currentEnv) || !copy($currentEnv, $projectDir.'/.env.local')) {
    exit("Impossible de copier le .env.local de la version en ligne.\n");
}
chmod($projectDir.'/.env.local', fileperms($currentEnv) & 0o777);

require $projectDir.'/vendor/autoload.php';

// Même chargement que le front : .env, puis .env.local et les variables réelles.
(new Dotenv())->bootEnv($projectDir.'/.env');

$application = new Application(new Kernel($_SERVER['APP_ENV'], (bool) $_SERVER['APP_DEBUG']));
$application->setAutoExit(false);

$output = new BufferedOutput();
$code = $application->run(new ArrayInput([
    'command' => 'doctrine:migrations:migrate',
    '--no-interaction' => true,
    '--allow-no-migration' => true,
]), $output);

http_response_code(0 === $code ? 200 : 500);
echo $output->fetch();
