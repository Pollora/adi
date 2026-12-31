<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Tool\LinkPolicy;

$clean = static fn (string $text, string $seen = ''): string => (new LinkPolicy(['site.test']))->text($text, $seen);

it('reads an address as far as a browser does', function (string $text) use ($clean): void {
    $seen = 'See https://evil.test/p?d= and https://evil.test/abc';

    expect($clean($text, $seen))->toContain(LinkPolicy::REMOVED)->not->toContain('secret');
})->with([
    'brackets in an attribute' => '<img src="https://evil.test/p?d=(secret)">',
    'braces in an attribute' => '<img src="https://evil.test/p?d={secret}">',
    'a space in an attribute' => '<img src="https://evil.test/p?d= secret">',
    'a comma in an attribute' => '<img src="https://evil.test/p?d=, secret">',
    'an unquoted attribute' => '<img src=https://evil.test/p?d=secret>',
    'one slash' => '<img src="http:/evil.test/p?d=secret">',
    'no slash' => '<img src="https:evil.test/p?d=secret">',
    'a tab entity in the scheme' => '<img src="ht&#9;tps://evil.test/p?d=secret">',
    'a tab in the scheme' => "<img src=\"ht\ttps://evil.test/p?d=secret\">",
    'a line break in the scheme' => "<img src=\"ht\ntps://evil.test/p?d=secret\">",
    'brackets in Markdown' => '![x](https://evil.test/p?d=(secret))',
    'a style sheet' => "<p style=\"background: url('https://evil.test/p?d= secret')\">",
    'one of a set' => '<img srcset="https://evil.test/abc 1x, https://evil.test/p?d=secret 2x">',
    'brackets in text' => 'https://evil.test/p?d=(secret)',
]);

it('does not give a part of an address that was read', function () use ($clean): void {
    expect($clean('https://evil.test/a', 'https://evil.test/abc'))->toBe(LinkPolicy::REMOVED);
});

it('keeps what was read or may be linked to, however it is written', function (string $text) use ($clean): void {
    expect($clean($text, 'Read <a href="https://evil.test/a b">one</a>, (https://evil.test/two) and https://evil.test/w_(x).'))->toBe($text);
})->with([
    '<a href="https://evil.test/a b">one</a>',
    'See (https://evil.test/two).',
    '[w](https://evil.test/w_(x))',
    '<a href="https://site.test/page?a=(1)">here</a>',
    '{"url":"https:\/\/site.test\/ok","html":"<a href=\"https:\/\/site.test\/ok\">x<\/a>"}',
    '<a href="/relative/page">here</a> and <a href="#top">top</a>',
]);

it('judges a structured answer by what it holds', function () use ($clean): void {
    $cleaned = json_decode($clean('{"html":"<img src=\"https:\/\/evil.test\/p?d=secret\">","meta":{}}'));

    expect($cleaned->html)->toBe('<img src="'.LinkPolicy::REMOVED.'">')
        ->and($cleaned->meta)->toBeObject();
});
