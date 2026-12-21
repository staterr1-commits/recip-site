<?php

namespace App\Seo\Audit;

use RuntimeException;

/**
 * A statement that would change data outside the seo_* tables was stopped.
 */
class ReadOnlyViolation extends RuntimeException {}
