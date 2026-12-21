<?php

namespace App\Seo\Audit\Checks;

use App\Seo\Audit\AuditContext;

/**
 * One group of read-only checks. A check only reads (the database through
 * queries, pages through the context) and reports through the context.
 */
interface Check
{
    public function group(): string;

    public function run(AuditContext $context): void;
}
