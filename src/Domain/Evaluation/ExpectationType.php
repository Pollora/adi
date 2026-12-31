<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Evaluation;

/**
 * The kinds of check an answer can be given.
 */
enum ExpectationType: string
{
    case Keywords = 'keywords';
    case Pattern = 'pattern';
    case Length = 'length';
    case Json = 'json';
    case Proposes = 'proposes';
    case Rule = 'rule';
    case Judged = 'judged';
}
