<?php

declare(strict_types=1);

/*
 * Runs the full suite on one stripe-php release, in a copy of this project, so that your own vendor folder stays as it is.
 *
 *   php tools/test-release.php 17.6.1
 *   php tools/test-release.php 17.6.1 tests/Feature/RefundTest.php --filter=pending
 *
 * The copy stays in the folder for temporary files, or in STRIPE_FAKE_COPIES, so the next run only has to bring its files up to date.
 * It needs the network for Composer, and for Stripe's OpenAPI specification when tests/Fixtures does not have the one of that release.
 * STRIPE_FAKE_SPECIFICATIONS can name a folder that has them, each called after its version.
 */

$release = $argv[1] ?? '';
if (preg_match('/^\d+\.\d+\.\d+$/', $release) !== 1) {
    fwrite(STDERR, "Usage: php tools/test-release.php <stripe-php release> [arguments for Pest]\n");
    exit(1);
}
$project = dirname(__DIR__);
$copy = (getenv('STRIPE_FAKE_COPIES') ?: sys_get_temp_dir().'/stripe-fake-releases').'/'.$release;

putenv('COMPOSER_ALLOW_SUPERUSER=1'); // Without it, Composer leaves out Pest's plugin in a container that runs as root.

/** Runs a command in a folder, and ends this script when it fails. */
function run(string $folder, string ...$command): void
{
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $folder);
    $code = $process === false ? 1 : proc_close($process);
    if ($code !== 0) {
        exit($code);
    }
}

/** @return list<string> The files of a folder that belong in the project, without those of the documentation. */
function files(string $folder): array
{
    $found = [];
    foreach (['src', 'bin', 'tests', 'tools', 'resources'] as $name) {
        foreach (is_dir("{$folder}/{$name}") ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$folder}/{$name}", FilesystemIterator::SKIP_DOTS)) : [] as $file) {
            $found[] = substr((string) $file, strlen($folder) + 1);
        }
    }

    return [...$found, 'README.md', 'composer.json', 'phpunit.xml', 'phpstan.neon', 'pint.json'];
}

$wanted = files($project);
foreach ($wanted as $file) {
    $to = "{$copy}/{$file}";
    is_dir(dirname($to)) || mkdir(dirname($to), recursive: true);
    if ($file !== 'composer.json' && (! is_file($to) || md5_file($to) !== md5_file("{$project}/{$file}"))) {
        copy("{$project}/{$file}", $to);
        chmod($to, fileperms("{$project}/{$file}") & 0777);
    }
}
// The documentation is part of the suite, but not what is installed or built there.
foreach (glob("{$project}/docs/{*.md,*/*.md,reference/api/*.md,.vitepress/config.mts}", GLOB_BRACE) ?: [] as $page) {
    $to = $copy.substr($page, strlen($project));
    is_dir(dirname($to)) || mkdir(dirname($to), recursive: true);
    copy($page, $to);
}

$composer = json_decode((string) file_get_contents("{$project}/composer.json"), true, flags: JSON_THROW_ON_ERROR);
$composer['require']['stripe/stripe-php'] = $release;
$json = json_encode($composer, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if (! is_file("{$copy}/vendor/autoload.php") || ! is_file("{$copy}/composer.json") || file_get_contents("{$copy}/composer.json") !== $json) {
    file_put_contents("{$copy}/composer.json", $json);
    run($copy, 'composer', 'update', '--no-interaction', '--no-progress', '--prefer-dist', '--quiet');
}

$version = trim((string) shell_exec(PHP_BINARY.' -r '.escapeshellarg('require $argv[1]; echo Stripe\Util\ApiVersion::CURRENT;').' '.escapeshellarg("{$copy}/vendor/autoload.php")));
foreach (array_diff(files($copy), $wanted) as $old) {
    if ($old !== "tests/Fixtures/openapi/{$version}.json") {
        unlink("{$copy}/{$old}");
    }
}
if (! is_file("{$copy}/tests/Fixtures/openapi/{$version}.json")) {
    $folder = getenv('STRIPE_FAKE_SPECIFICATIONS');
    run($copy, PHP_BINARY, '-d', 'memory_limit=-1', 'tools/build-openapi-fixtures.php', "--fixtures={$version}", ...($folder === false ? [] : [$folder]));
}

echo "stripe-php {$release}, Stripe API {$version}, PHP ".PHP_VERSION."\n";
run($copy, PHP_BINARY, 'vendor/bin/pest', ...array_slice($argv, 2));
