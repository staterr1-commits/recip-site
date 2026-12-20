<?php

namespace App\Console\Commands;

class EditorialPublish extends EditorialDecisionCommand
{
    protected $signature = 'editorial:publish
        {type : recipe | archive_recipe}
        {id : Record id}
        {--reason= : Why (required)}
        {--by= : Name of the person deciding (required)}
        {--dry-run : Run in a transaction that is rolled back}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Editorial decision: publish one recipe (by a person, journaled; refused unless the publication gate has no other objection)';

    protected function action(): string
    {
        return 'publish';
    }
}
