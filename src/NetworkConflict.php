<?php
declare(strict_types=1);

namespace MiPro;

use RuntimeException;

/** A feeder route changed under the person (stale version, or another person saving the same thing now): answered 409. */
final class NetworkConflict extends RuntimeException
{
}
