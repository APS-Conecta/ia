<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Ia;

use RuntimeException;

/** What the caller asks for can't be done now, but may be later (no provider takes the task yet), with the reason in Spanish. */
class Unavailable extends RuntimeException {
}
