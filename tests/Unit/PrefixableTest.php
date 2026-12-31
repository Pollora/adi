<?php

declare(strict_types=1);

/*
 * A plugin that bundles adi prefixes the libraries with it. The prefixer renames a string
 * that reads as a global helper of one of them, and the code then asks for something else.
 */
it('writes no name of a global helper as a string', function (): void {
    $found = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
        foreach (file($file->getPathname()) ?: [] as $number => $line) {
            if (preg_match('/([\'"])(collect|data_fill|data_forget|data_get|data_has|data_set|head|last|value|when)\1(?!\s*(=>|\]))/', $line) === 1) {
                $found[] = $file->getFilename().':'.($number + 1);
            }
        }
    }

    expect($found)->toBe([]);
});
