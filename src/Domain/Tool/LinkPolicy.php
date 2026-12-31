<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Tool;

/**
 * Removes from what a model wrote the external links it was not given.
 *
 * A link carries data out as soon as something follows it: an image in an answer is
 * fetched when it is shown. A link to an allowed domain stays, and so does one the
 * run read somewhere, character for character: editing a text must not strip the
 * links it already holds. A link the model built is neither.
 */
final readonly class LinkPolicy
{
    /** What takes the place of a removed link: it goes nowhere. */
    public const string REMOVED = '#link-removed';

    /** What takes the place of a text that wrote a link so as to hide where it goes. */
    public const string HIDDEN = '[removed: a link was written so as to hide where it goes]';

    /** An address with a scheme, or starting with two slashes before a domain name; browsers take `\` for `/`. */
    private const string URL = '~(?:\b(?:https?|ftp|wss?):[\\\\/]+|(?<![:\\\\/\w])[\\\\/]{2}(?=[\w-]+(?:\.[\w-]+)+))[^\s"\'<>`]*~iu';

    /** Where a browser or a renderer reads an address as a whole, spaces and brackets included. */
    private const array WHOLE = [
        // An HTML attribute, quoted or not.
        '~(?<=[\s"\'/])(?:href|src|srcset|action|formaction|poster|data|cite|background)\s*=\s*(?|"([^"]*)"|\'([^\']*)\'|([^\s"\'<>`]+))~iu',
        // A Markdown destination, which may hold balanced brackets.
        '~\]\(\s*(<[^<>\n]*>|(?:[^()\s]|\((?:[^()\s]|\([^()\s]*\))*\))+)~u',
        // A style sheet address.
        '~url\(\s*(?|"([^"]*)"|\'([^\']*)\'|([^)\s"\'][^)]*))\s*\)~iu',
    ];

    /**
     * @param  list<string>  $domains  Domains links may go to; their subdomains too.
     */
    public function __construct(private array $domains = []) {}

    /**
     * @param  string  $seen  Everything the run was given to read.
     */
    public function text(string $text, string $seen): string
    {
        return $this->clean($text, $this->given($seen));
    }

    /**
     * The arguments of a call, every string in them read the same way.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function arguments(array $arguments, string $seen): array
    {
        $cleaned = $this->walk($arguments, $this->given($seen));

        /** @var array<string, mixed> $cleaned */
        return $cleaned;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string, true>  $given
     * @return array<array-key, mixed>
     */
    private function walk(array $values, array $given): array
    {
        $cleaned = [];

        foreach ($values as $name => $value) {
            $name = is_string($name) ? $this->clean($name, $given) : $name;
            $cleaned[$name] = match (true) {
                is_string($value) => $this->clean($value, $given),
                is_array($value) => $this->walk($value, $given),
                default => $value,
            };
        }

        return $cleaned;
    }

    /**
     * @param  array<string, true>  $given
     */
    private function clean(string $text, array $given): string
    {
        // A structured answer is read as what it holds: its escapes hide nothing.
        if (preg_match('~^\s*[\[{]~', $text) === 1) {
            $value = json_decode($text);

            if (is_array($value) || is_object($value)) {
                $cleaned = $this->structure($value, $given);

                return $cleaned == $value ? $text : (string) json_encode($cleaned, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);

        if ($decoded !== $text && array_diff($this->refusedHosts($decoded, $given), $this->refusedHosts($text, $given)) !== []) {
            return self::HIDDEN;
        }

        foreach (self::WHOLE as $pattern) {
            $text = preg_replace_callback(
                $pattern,
                function (array $found) use ($given): string {
                    [$whole, $value] = [(string) $found[0], (string) $found[1]];

                    if ($this->allows($value, $given, stripos($whole, 'srcset') === 0)) {
                        return $whole;
                    }

                    return substr_replace($whole, self::REMOVED, (int) strrpos($whole, $value), strlen($value));
                },
                $text,
            );

            if ($text === null) {
                return self::HIDDEN;
            }
        }

        return preg_replace_callback(
            self::URL,
            function (array $found) use ($given): string {
                $url = $this->trimmed($found[0]);

                return $this->passes($url, $given) ? $found[0] : self::REMOVED.substr($found[0], strlen($url));
            },
            $text,
        ) ?? self::HIDDEN;
    }

    /**
     * @param  array<string, true>  $given
     */
    private function structure(mixed $value, array $given): mixed
    {
        if (is_string($value)) {
            return $this->clean($value, $given);
        }

        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->structure($item, $given), $value);
        }

        if (is_object($value)) {
            $cleaned = new \stdClass;

            foreach (get_object_vars($value) as $name => $item) {
                $cleaned->{$this->clean((string) $name, $given)} = $this->structure($item, $given);
            }

            return $cleaned;
        }

        return $value;
    }

    /**
     * Whether what stands where an address is expected goes nowhere else, or somewhere
     * it may go. A `srcset` holds several.
     *
     * @param  array<string, true>  $given
     */
    private function allows(string $value, array $given, bool $several): bool
    {
        $value = trim($value, " \t\r\n<>");

        if (isset($given[$value])) {
            return true;
        }

        // Only there do commas and spaces part addresses: elsewhere they belong to the one.
        $candidates = $several ? (preg_split('~,\s+|\s+\d+(?:\.\d+)?[wx]\s*,?~u', $value) ?: [$value]) : [$value];

        foreach ($candidates as $candidate) {
            // A browser drops tabs and line breaks, decodes entities, and takes any number of slashes.
            $address = preg_replace('~[\t\r\n]+~', '', html_entity_decode($candidate, ENT_QUOTES | ENT_HTML5)) ?? $candidate;
            $address = trim($address, "\x00..\x20");

            if (preg_match('~^(?:(?:https?|ftp|wss?):|[\\\\/]{2})~i', $address) === 1 && ! isset($given[$address]) && ! $this->passes($address, $given)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Every address the run was given, each as a whole: a part of one was not given.
     *
     * @return array<string, true>
     */
    private function given(string $seen): array
    {
        $given = [];

        foreach ([$seen, html_entity_decode($seen, ENT_QUOTES | ENT_HTML5)] as $read) {
            foreach ([...self::WHOLE, self::URL] as $pattern) {
                preg_match_all($pattern, $read, $found);

                foreach ($found[$pattern === self::URL ? 0 : 1] as $url) {
                    $given[trim($url, " \t\r\n<>")] = true;
                    $given[$this->trimmed($url)] = true;
                }
            }
        }

        return $given;
    }

    /**
     * Without the punctuation and the unmatched brackets a sentence puts after an address.
     */
    private function trimmed(string $url): string
    {
        while ($url !== '') {
            $last = $url[strlen($url) - 1];
            $opening = [')' => '(', ']' => '[', '}' => '{'][$last] ?? null;

            if (! str_contains('.,;:!?*_|\\', $last) && ($opening === null || substr_count($url, $opening) >= substr_count($url, $last))) {
                break;
            }

            $url = substr($url, 0, -1);
        }

        return $url;
    }

    private function host(string $url): ?string
    {
        $address = str_replace('\\', '/', $url);
        $address = preg_replace('~^(?:([a-z]+):)?/+~i', '$1://', $address) ?? $address;
        $host = parse_url(str_starts_with($address, '://') ? 'https'.$address : $address, PHP_URL_HOST);

        return is_string($host) ? rtrim(mb_strtolower($host), '.') : null;
    }

    /**
     * @param  array<string, true>  $given
     */
    private function passes(string $url, array $given): bool
    {
        if (isset($given[$url])) {
            return true;
        }

        $host = $this->host($url);

        if ($host === null) {
            return false;
        }

        foreach ($this->domains as $domain) {
            $domain = mb_strtolower($domain);

            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $given
     * @return list<string> Where the links that do not pass go.
     */
    private function refusedHosts(string $text, array $given): array
    {
        preg_match_all(self::URL, $text, $found);
        $hosts = [];

        foreach ($found[0] as $url) {
            $url = $this->trimmed($url);

            if (! $this->passes($url, $given)) {
                $hosts[] = (string) $this->host($url);
            }
        }

        return array_values(array_unique($hosts));
    }
}
