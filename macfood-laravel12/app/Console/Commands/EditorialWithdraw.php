<?php

namespace App\Console\Commands;

class EditorialWithdraw extends EditorialDecisionCommand
{
    protected $signature = 'editorial:withdraw
        {type : recipe | archive_recipe}
        {id : Record id}
        {--reason= : Why (required)}
        {--by= : Name of the person deciding (required)}
        {--dry-run : Run in a transaction that is rolled back}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Editorial decision: withdraw one recipe (by a person, journaled)';

    protected function action(): string
    {
        return 'withdraw';
    }
}
