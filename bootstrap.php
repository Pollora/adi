<?php

declare(strict_types=1);

/*
 * Version arbitration: with several copies of this package on one site (plugins that
 * each bundle their own, plus the one a Composer project installs), the newest serves
 * every class, whatever the order the plugins load in.
 *
 * Each copy runs this file and offers its version; the first one also sets up the
 * resolver. Composer runs a `files` entry once per package whatever the number of
 * copies, so a plugin that bundles the package requires this file itself:
 *
 *     require_once __DIR__ . '/vendor/pollora/adi/bootstrap.php';
 *
 * and reads no class of the package before `plugins_loaded`: one loaded earlier
 * settles the matter.
 *
 * No named function or class here: a second copy would redeclare it. The two globals
 * are a protocol between copies of different versions, so their shape must not change.
 */

// Keyed by path: a copy that arrives twice counts once. Raised at each release.
$GLOBALS['pollora_adi_copies'][__DIR__.'/src/'] = '0.1.0';

if (! isset($GLOBALS['pollora_adi_resolver'])) {
    $GLOBALS['pollora_adi_resolver'] = static function (): void {
        $copies = $GLOBALS['pollora_adi_copies'];
        uasort($copies, 'version_compare');
        $newest = array_key_last($copies);

        // A class already loaded settles the matter: switching now would mix two versions.
        foreach ([...get_declared_classes(), ...get_declared_interfaces()] as $declared) {
            if (! str_starts_with($declared, 'Pollora\\Adi\\')) {
                continue;
            }

            $file = (string) (new ReflectionClass($declared))->getFileName();
            $loaded = '0';

            foreach ($copies as $path => $version) {
                if (str_starts_with($file, realpath($path).'/')) {
                    $loaded = $version;
                }
            }

            if (version_compare($copies[$newest], $loaded, '>') && defined('WP_DEBUG') && WP_DEBUG) {
                error_log(sprintf(
                    'pollora/adi %s is bundled on this site, but classes were already loaded from %s before plugins_loaded.',
                    $copies[$newest],
                    dirname($file),
                ));
            }

            return;
        }

        $load = static function (string $class) use ($newest): void {
            if (! str_starts_with($class, 'Pollora\\Adi\\')) {
                return;
            }

            $file = $newest.str_replace('\\', '/', substr($class, strlen('Pollora\\Adi\\'))).'.php';

            if (is_file($file)) {
                require_once $file;
            }
        };

        spl_autoload_register($load, true, true);

        // Alone, the copy is loaded as its classes are asked for.
        if (count($copies) === 1) {
            return;
        }

        // With several, the whole winning copy is loaded now. Leaving it to autoloading would depend
        // on the order of the loaders, which others change after this point (WP-CLI moves a project's
        // loader back first).
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($newest, FilesystemIterator::SKIP_DOTS)) as $file) {
            $class = 'Pollora\\Adi\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($newest), -4));

            // Autoloading here pulls in whatever a class depends on, from the same copy, first.
            class_exists($class) || interface_exists($class) || trait_exists($class);
        }

        spl_autoload_unregister($load);
    };

    if (function_exists('add_action')) {
        add_action('plugins_loaded', $GLOBALS['pollora_adi_resolver'], PHP_INT_MIN);
    } else {
        // Composer autoloaders of Bedrock and Pollora run before WordPress: it picks this up when it starts.
        $GLOBALS['wp_filter']['plugins_loaded'][PHP_INT_MIN]['pollora_adi'] = [
            'function' => $GLOBALS['pollora_adi_resolver'],
            'accepted_args' => 0,
        ];
    }
}
