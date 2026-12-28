<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures\Output;

use Pollora\Adi\Attributes\ListOf;

final class Report
{
    public static string $ignored = 'static';

    public string $title;

    public int $score;

    public float $ratio;

    public bool $publish;

    public ?Tone $tone;

    public Link $main;

    /** @var list<Link> */
    #[ListOf(Link::class)]
    public array $links;

    /** @var list<string>|null */
    #[ListOf('string')]
    public ?array $keywords;

    protected string $hidden = '';
}
