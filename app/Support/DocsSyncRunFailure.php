<?php

namespace App\Support;

use RuntimeException;
use Throwable;

/**
 * A failure of the run that is not a failure of any package.
 *
 * A package can do the whole of what it was asked and the run can still have
 * failed: the commit landed and the `git push` of it did not. That must not
 * travel as a refusal. `DocsSyncRefusal` says what became of one package, and a
 * `refused` line under `0 packages applied` and `Nothing was written.` is the
 * opposite of what happened in a run whose commit is sitting in `git log` — the
 * opposite, in the one text an operator quotes afterwards.
 *
 * So the two statements travel apart. The package keeps the disposition that is
 * true of it, `applied committed <sha>`, with the page count from the plan that
 * drove the writes and the hash of the commit this run made — the same two
 * numbers the block prints for a package that completed, and neither of them
 * looked up again on the way out. The failure carries the operator's line: what
 * was committed, where it is, what to do about it, and what the command that
 * failed actually said.
 *
 * Deliberately not a subclass of `DocsSyncRefusal`: a run failure that could be
 * relabelled a refusal is one `wrapped()` call away from being one.
 */
class DocsSyncRunFailure extends RuntimeException
{
    private function __construct(
        public readonly string $reason,
        public readonly string $sha,
        public readonly int $pages,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The commit this run asked for landed and the push of it did not.
     *
     * `$sha` is the commit the destination is on now, which the caller asks for
     * only after it has proved HEAD moved — so it is this run's commit and not
     * somebody else's. `$repository` is named in the message because the operator
     * has to push it by hand, and the two directions write to different
     * repositories.
     */
    public static function committedNotPushed(
        string $direction,
        string $package,
        string $sha,
        int $pages,
        string $repository,
        Throwable $failure,
    ): self {
        $reason = "{$direction} {$package} committed {$sha} and the push of it failed.";

        return new self(
            $reason,
            $sha,
            $pages,
            implode(PHP_EOL, [
                $reason,
                "  The commit is in {$repository} and this run does not undo a commit it made.",
                '  Push that branch yourself once the remote will take it. What the command said:',
                $failure->getMessage(),
            ]),
            $failure,
        );
    }
}
