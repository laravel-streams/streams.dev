<?php

namespace App\Support;

use RuntimeException;
use Throwable;

/**
 * A refusal `docs:sync` can attribute to one package and account for in one line.
 *
 * The command reports a refusal twice, and the two reports answer different
 * questions. The operator reads the whole report — the multi-line text that says
 * what was wrong and what to do about it. The end-of-run disposition block needs
 * one line per package, because a block that wrapped a paragraph per package
 * would not be a ledger of six packages, it would be the same report printed
 * again.
 *
 * So a refusal carries both, and only this class knows how they relate. The
 * reason is written by the site that raises it, never derived from the report:
 * a first line taken from a wrapped message is a sentence cut in half, and a
 * half sentence in a ledger is a claim nobody can quote.
 *
 * `residue` is the count of files this run wrote and could not put back. It is
 * not decoration. The block closes by saying what the run did not write, and a
 * run that left a page modified on disk has not earned that sentence.
 */
class DocsSyncRefusal extends RuntimeException
{
    /**
     * @param  list<string>  $report
     */
    private function __construct(
        public readonly string $package,
        public readonly string $reason,
        string $message,
        public readonly int $residue = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Refuse, with the one line the disposition block will print and the report
     * the operator reads.
     *
     * @param  list<string>  $report
     */
    public static function raised(string $package, string $reason, array $report, int $residue = 0): self
    {
        return new self($package, self::oneLine($reason), implode(PHP_EOL, $report), $residue);
    }

    /**
     * Account for anything else that stopped a package: a checkout that is not
     * there, a tree that is dirty, a file that could not be read. Those throw
     * plain exceptions because nothing else needs them, and the ledger still has
     * to name them, so one line is taken from the message here rather than at
     * the print site, where a caller would have to guess which line it was.
     */
    public static function wrapped(string $package, Throwable $throwable): self
    {
        if ($throwable instanceof self) {
            return $throwable;
        }

        $message = trim($throwable->getMessage());
        $message = $message === '' ? $throwable::class : $message;

        return new self(
            $package,
            self::oneLine(explode(PHP_EOL, $message)[0]),
            $message,
            0,
            $throwable,
        );
    }

    /**
     * One physical line, whatever the text arrived as: the block prints a
     * package per line, and a reason holding a newline breaks that for every
     * package printed after it.
     */
    protected static function oneLine(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
