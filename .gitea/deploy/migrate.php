<?php

declare(strict_types=1);

/*
 * Opérations du déploiement qui demandent PHP, sans accès console, lancées par deploy.sh :
 *
 *   prepare    copie le .env.local de la version en ligne, puis applique les migrations
 *   clean-new  vide var/ de la nouvelle version
 *   clean-old  supprime ce que PHP peut supprimer dans l'ancienne sauvegarde
 *
 * PHP et le compte FTP sont deux utilisateurs différents : les fichiers de cache créés par
 * l'un ne sont pas toujours supprimables par l'autre.
 *
 * La CI dépose ce fichier dans public/ de la nouvelle version avec l'empreinte SHA-256
 * d'une clé tirée au hasard, puis le supprime avant la mise en ligne.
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
$action = $_SERVER['HTTP_X_MIGRATE_ACTION'] ?? '';

if ('clean-new' === $action || 'clean-old' === $action) {
    $target = 'clean-new' === $action ? $projectDir.'/var' : dirname($projectDir).'/'.CURRENT_DIR.'_old';

    if (is_dir($target) && !is_link($target)) {
        // Les liens symboliques sont supprimés sans être suivis.
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($entries as $entry) {
            // Ce que PHP ne peut pas supprimer est laissé au compte FTP.
            $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
    }

    // Un cache restant dans la nouvelle version contiendrait le chemin du dossier provisoire.
    http_response_code('clean-old' === $action || [] === array_diff(scandir($target) ?: [], ['.', '..']) ? 200 : 500);
    exit;
}

if ('prepare' !== $action) {
    http_response_code(400);
    exit;
}

// Copié d'un dossier à l'autre : les secrets ne passent ni par le FTP ni par la CI.
$currentEnv = dirname($projectDir).'/'.CURRENT_DIR.'/.env.local';
$newEnv = $projectDir.'/.env.local';
if (!is_readable($currentEnv) || !is_writable($newEnv) || !is_writable($projectDir.'/var') || !copy($currentEnv, $newEnv)) {
    // Uniquement des oui/non : les journaux de la CI sont publics.
    $yesNo = static fn (bool $value): string => $value ? 'oui' : 'non';
    exit(sprintf(
        "Droits insuffisants pour PHP : .env.local en ligne lisible %s, nouveau .env.local modifiable %s, var/ modifiable %s, open_basedir actif %s.\n",
        $yesNo(is_readable($currentEnv)),
        $yesNo(is_writable($newEnv)),
        $yesNo(is_writable($projectDir.'/var')),
        $yesNo('' !== (string) ini_get('open_basedir')),
    ));
}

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
