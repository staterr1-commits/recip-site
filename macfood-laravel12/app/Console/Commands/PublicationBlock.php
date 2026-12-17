<?php

namespace App\Console\Commands;

class PublicationBlock extends PublicationDecision
{
    protected $signature = 'publication:block
        {type : recipe | archive_recipe}
        {id : Record id}
        {--reason= : Why (required)}
        {--by= : Name of the person deciding (required)}
        {--dry-run : Run in a transaction that is rolled back}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Publication permission: block (stage 2, by a person)';

    protected function action(): string
    {
        return 'block';
    }
}
