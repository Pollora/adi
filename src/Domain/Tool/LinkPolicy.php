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
    private const string URL = '~(?:\b(?:https?|ftp|wss?):[\\\\/]{2}|(?<![:\\\\/\w])[\\\\/]{2}(?=[\w-]+(?:\.[\w-]+)+))[^\s"\'<>`\[\]{}()\\\\|^]*(?:\\\\[^\s"\'<>`\[\]{}()|^]*)*~iu';

    /**
     * @param  list<string>  $domains  Domains links may go to; their subdomains too.
     */
    public function __construct(private array $domains = []) {}

    /**
     * @param  string  $seen  Everything the run was given to read.
     */
    public function text(string $text, string $seen): string
    {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);

        if ($decoded !== $text && array_diff($this->refusedHosts($decoded, $seen), $this->refusedHosts($text, $seen)) !== []) {
            return self::HIDDEN;
        }

        return preg_replace_callback(
            self::URL,
            function (array $found) use ($seen): string {
                $url = rtrim($found[0], '.,;:!?*_');

                return $this->passes($url, $seen) ? $found[0] : self::REMOVED.substr($found[0], strlen($url));
            },
            $text,
        ) ?? self::HIDDEN;
    }

    /**
     * The arguments of a call, every string in them read the same way.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function arguments(array $arguments, string $seen): array
    {
        $cleaned = [];

        foreach ($arguments as $name => $value) {
            $name = is_string($name) ? $this->text($name, $seen) : $name;
            $cleaned[$name] = match (true) {
                is_string($value) => $this->text($value, $seen),
                is_array($value) => $this->arguments($value, $seen),
                default => $value,
            };
        }

        /** @var array<string, mixed> $cleaned */
        return $cleaned;
    }

    private function passes(string $url, string $seen): bool
    {
        if (str_contains($seen, $url)) {
            return true;
        }

        $normalised = str_replace('\\', '/', $url);
        $host = parse_url(str_starts_with($normalised, '//') ? 'https:'.$normalised : $normalised, PHP_URL_HOST);

        if (! is_string($host)) {
            return false;
        }

        $host = rtrim(mb_strtolower($host), '.');

        foreach ($this->domains as $domain) {
            $domain = mb_strtolower($domain);

            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> Where the links that do not pass go.
     */
    private function refusedHosts(string $text, string $seen): array
    {
        preg_match_all(self::URL, $text, $found);
        $hosts = [];

        foreach ($found[0] as $url) {
            $url = rtrim($url, '.,;:!?*_');

            if (! $this->passes($url, $seen)) {
                $normalised = str_replace('\\', '/', $url);
                $hosts[] = (string) parse_url(str_starts_with($normalised, '//') ? 'https:'.$normalised : $normalised, PHP_URL_HOST);
            }
        }

        return array_values(array_unique($hosts));
    }
}
