<?php

declare(strict_types=1);

/**
 * Two copies of the package, each with its bootstrap and one class saying which it is,
 * resolved in a process of their own: the classes of this one are already loaded.
 *
 * @param  list<string>  $versions  In the order the copies are loaded.
 */
function resolvedVersion(array $versions): string
{
    $root = sys_get_temp_dir().'/adi-copies-'.bin2hex(random_bytes(6));
    $script = '<?php';

    foreach ($versions as $version) {
        mkdir("{$root}/{$version}/src", recursive: true);
        $bootstrap = (string) file_get_contents(dirname(__DIR__, 3).'/bootstrap.php');
        file_put_contents("{$root}/{$version}/bootstrap.php", preg_replace("/(\['pollora_adi_copies'\]\[__DIR__\.'\/src\/'\] = )'[^']+'/", "\$1'{$version}'", $bootstrap));
        file_put_contents("{$root}/{$version}/src/Which.php", "<?php namespace Pollora\\Adi; final class Which { public const string VERSION = '{$version}'; }");
        $script .= "\nrequire '{$root}/{$version}/bootstrap.php';";
    }

    $script .= "\n\$GLOBALS['pollora_adi_resolver']();\necho Pollora\\Adi\\Which::VERSION;";
    file_put_contents("{$root}/run.php", $script);

    return (string) shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg("{$root}/run.php"));
}

it('serves the newest copy, in whatever order they load', function (array $versions, string $served): void {
    expect(resolvedVersion($versions))->toBe($served);
})->with([
    'newest last' => [['0.1.0', '0.10.0'], '0.10.0'],
    'newest first' => [['0.10.0', '0.2.0'], '0.10.0'],
    'alone' => [['0.3.0'], '0.3.0'],
]);

it('is run by Composer', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/composer.json'), true);

    expect($composer['autoload']['files'])->toBe(['bootstrap.php']);
});
