<?php

namespace App\Support;

/**
 * The three frontmatter fields streams.dev owns and a package repository never
 * carries, per STYLE.md "Documentation ownership": status, tracking_task and
 * editorial_status record what this site has verified, so their truth-maker is
 * the registry audit here, not the package.
 *
 * Consequently a push removes these lines before prose lands in a package
 * repository, and a pull puts the site's own line back for each of them.
 *
 * This class edits whole frontmatter lines and nothing else. It never parses or
 * re-emits the YAML, so quoting, key order, comments, blank lines and body
 * prose travel byte for byte: stripping deletes lines, restoring re-inserts the
 * site's lines at the positions the site had them. That is what the doctrine
 * means by a tool that never transforms, and it is what makes a pull of
 * unchanged prose reproduce the site file exactly instead of churning it.
 */
class DocsGovernance
{
    /**
     * @var list<string>
     */
    public const KEYS = ['status', 'tracking_task', 'editorial_status'];

    /**
     * Frontmatter block. Same shape the docs tests recognise, so the sync and
     * the linter cannot disagree about where frontmatter ends.
     */
    protected const BLOCK = '/^---\n(.*?)\n---(\n|$)/s';

    /**
     * The frontmatter lines of a page, or null when it has no frontmatter block.
     *
     * @return ?list<string>
     */
    public static function lines(string $markdown): ?array
    {
        return static::split($markdown)['lines'] ?? null;
    }

    /**
     * Which governance keys a page carries, in the order they appear.
     *
     * @return list<string>
     */
    public static function keys(string $markdown): array
    {
        $carried = [];

        foreach (static::lines($markdown) ?? [] as $line) {
            $key = static::key($line);

            if ($key !== null && ! in_array($key, $carried, true)) {
                $carried[] = $key;
            }
        }

        return $carried;
    }

    /**
     * The governance of a page as the site wrote it: every governance line
     * paired with the frontmatter line it sat on, so it can go back where it
     * belongs rather than at the end of the block.
     *
     * @return array<int, string>
     */
    public static function record(string $markdown): array
    {
        $record = [];

        foreach (static::lines($markdown) ?? [] as $index => $line) {
            if (static::key($line) !== null) {
                $record[$index] = $line;
            }
        }

        return $record;
    }

    /**
     * The page as it should land on this site: the incoming prose and
     * descriptive keys, with each governance line of the site's own page back
     * at the position that page had it.
     *
     * @param  array<int, string>  $record  taken from the site's page, see record()
     */
    public static function restore(string $markdown, array $record): string
    {
        $block = static::split($markdown);

        if ($block === null) {
            // No block to hold governance. What the page says is still true,
            // so it copies untouched; the caller decides whether a site page
            // with governance to restore may accept it at all.
            return $markdown;
        }

        $lines = static::withoutGovernance($block['lines']);

        ksort($record);

        foreach ($record as $index => $line) {
            $lines = array_merge(array_slice($lines, 0, $index), [$line], array_slice($lines, $index));
        }

        return '---'.static::render($lines).$block['tail'];
    }

    /**
     * The page as it should land in a package repository: every governance line
     * removed, everything else untouched.
     */
    public static function strip(string $markdown): string
    {
        return static::restore($markdown, []);
    }

    /**
     * @return ?array{lines: list<string>, tail: string}
     */
    protected static function split(string $markdown): ?array
    {
        if (! preg_match(static::BLOCK, $markdown, $match)) {
            return null;
        }

        return [
            'lines' => explode("\n", $match[1]),
            'tail' => "\n---".$match[2].substr($markdown, strlen($match[0])),
        ];
    }

    /**
     * A block emptied of its keys keeps the block: the page still has
     * frontmatter, it simply holds none of this site's governance.
     *
     * @param  list<string>  $lines
     */
    protected static function render(array $lines): string
    {
        return $lines === [] ? '' : "\n".implode("\n", $lines);
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    protected static function withoutGovernance(array $lines): array
    {
        return array_values(array_filter(
            $lines,
            fn (string $line): bool => static::key($line) === null
        ));
    }

    /**
     * The governance key of a frontmatter line, or null.
     *
     * Anchored at column zero on purpose. A `status:` indented under another
     * key describes that key's subject, and is not this site's field.
     */
    protected static function key(string $line): ?string
    {
        if (! preg_match('/^([A-Za-z0-9_-]+)[ \t]*:/', $line, $match)) {
            return null;
        }

        return in_array($match[1], static::KEYS, true) ? $match[1] : null;
    }
}
