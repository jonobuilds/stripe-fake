<?php

declare(strict_types=1);

/*
 * PROTOTYPE. Packs the server, stripe-fake and stripe-php behind a static PHP, into one program.
 *
 *   php -d phar.readonly=0 prototypes/local-server/pack.php <micro.sfx> <program>
 *
 * micro.sfx is PHP built with https://github.com/static-php/phpmicro. The README has the build.
 */

[, $php, $program] = $argv + [1 => '', 2 => ''];
if (! is_file($php) || $program === '') {
    fwrite(STDERR, "Give the micro.sfx to use and the program to write.\n");
    exit(1);
}

$root = dirname(__DIR__, 2);
$archive = sys_get_temp_dir().'/stripe-fake-'.bin2hex(random_bytes(4)).'.phar';
$phar = new Phar($archive, 0, 'stripe-fake.phar');
$phar->startBuffering();
$phar->addFile(__DIR__.'/server.php', 'server.php');
foreach (['src' => "{$root}/src", 'stripe-php' => "{$root}/vendor/stripe/stripe-php/lib"] as $to => $from) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS)) as $file) {
        $phar->addFile($file->getPathname(), $to.substr($file->getPathname(), strlen($from)));
    }
}
$phar->addFile("{$root}/LICENSE", 'LICENSE');
$phar->addFile("{$root}/vendor/stripe/stripe-php/LICENSE", 'stripe-php/LICENSE');
// Composer's own autoloader also loads the development tools, which are not packed.
$phar->addFromString('vendor/autoload.php', <<<'PHP'
<?php
spl_autoload_register(function (string $class): void {
    foreach (['JonoBuilds\\StripeFake\\' => 'src/', 'Stripe\\' => 'stripe-php/'] as $prefix => $directory) {
        if (str_starts_with($class, $prefix)) {
            $file = dirname(__DIR__)."/{$directory}".str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }
});
PHP);
$phar->setStub("<?php Phar::mapPhar('stripe-fake.phar'); require 'phar://stripe-fake.phar/server.php'; __HALT_COMPILER();");
$phar->stopBuffering();
unset($phar);

// Written beside it first, because a program that is running cannot be overwritten.
file_put_contents("{$program}.new", file_get_contents($php).file_get_contents($archive));
chmod("{$program}.new", 0755);
rename("{$program}.new", $program);
unlink($archive);
printf("%s: %.1f MB\n", $program, filesize($program) / 1e6);
