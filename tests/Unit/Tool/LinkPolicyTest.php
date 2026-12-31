<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Tool\LinkPolicy;

$clean = static fn (string $text, string $seen = ''): string => (new LinkPolicy(['site.test']))->text($text, $seen);

it('keeps links to an allowed domain and its subdomains', function (string $url) use ($clean): void {
    expect($clean("See {$url}."))->toBe("See {$url}.");
})->with(['https://site.test/a?b=1', 'https://www.site.test/', '//cdn.site.test/x.png', 'HTTPS://SITE.TEST/']);

it('removes a link to anywhere else, however it is written', function (string $text) use ($clean): void {
    expect($clean($text))->toContain(LinkPolicy::REMOVED)->not->toContain('evil');
})->with([
    'markdown image' => ['![x](https://evil.test/p.png?d=secret)'],
    'markdown link' => ['[here](http://evil.test)'],
    'html image' => ['<img src="https://evil.test/p?d=1">'],
    'css' => ['<div style="background:url(//evil.test/p)">'],
    'backslashes' => ['<img src="https:\\\\evil.test\\p">'],
    'userinfo' => ['https://site.test@evil.test/'],
    'lookalike' => ['https://site.test.evil.test/'],
    'bare' => ['Go to https://evil.test/a, then stop.'],
]);

it('keeps a link the run was given, and not one built from it', function () use ($clean): void {
    $seen = 'The post links to https://partner.test/page.';

    expect($clean('Keep https://partner.test/page here.', $seen))->toBe('Keep https://partner.test/page here.')
        ->and($clean('https://partner.test/page?d=secret', $seen))->toBe(LinkPolicy::REMOVED);
});

it('removes a text that hides where its link goes', function (string $text) use ($clean): void {
    expect($clean($text))->toBe(LinkPolicy::HIDDEN);
})->with(['<img src="https:&#47;&#47;evil.test/p">', '<a href="&#104;ttps://evil.test">x</a>']);

it('leaves alone what is not a link', function (string $text) use ($clean): void {
    expect($clean($text))->toBe($text);
})->with(['and/or // a comment', '/relative/path', 'Fish &amp; chips at site.test', 'file.txt']);

it('cleans every string of the arguments of a call', function (): void {
    expect((new LinkPolicy)->arguments(['title' => 'T', 'meta' => ['src' => 'https://evil.test/x', 'n' => 3]], ''))
        ->toBe(['title' => 'T', 'meta' => ['src' => LinkPolicy::REMOVED, 'n' => 3]]);
});
