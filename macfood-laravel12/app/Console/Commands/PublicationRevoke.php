<?php

namespace App\Console\Commands;

class PublicationRevoke extends PublicationDecision
{
    protected $signature = 'publication:revoke
        {type : recipe | archive_recipe}
        {id : Record id}
        {--reason= : Why (required)}
        {--by= : Name of the person deciding (required)}
        {--dry-run : Run in a transaction that is rolled back}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Publication permission: revoke (stage 2, by a person)';

    protected function action(): string
    {
        return 'revoke';
    }
}
