<?php
declare(strict_types=1);

namespace MiPro;

/**
 * A failure of BoqChangeGuard itself (broken shadow transaction, a change left after the rollback). Reviewer M-1
 * (2026-12-09): only this class is turned into a refusal message by $guardedBoqAction; every other exception of the
 * guarded run (PDOException, InvalidArgumentException, DomainException …) propagates to the route's own catch blocks,
 * so database errors are never shown raw and each route keeps its own messages.
 */
final class BoqGuardException extends \RuntimeException
{
}
