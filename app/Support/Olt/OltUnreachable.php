<?php

declare(strict_types=1);

namespace App\Support\Olt;

use RuntimeException;

/** The OLT did not answer over SNMP (as opposed to answering "no"): the same change may still be made over telnet. */
final class OltUnreachable extends RuntimeException {}
