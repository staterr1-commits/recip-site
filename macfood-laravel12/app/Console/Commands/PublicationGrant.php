<?php

namespace App\Console\Commands;

class PublicationGrant extends PublicationDecision
{
    protected $signature = 'publication:grant
        {type : recipe | archive_recipe}
        {id : Record id}
        {--scope=* : web_page | listing | search | sitemap | structured_data (default: all)}
        {--reason= : Why (required)}
        {--by= : Name of the person deciding (required)}
        {--dry-run : Run in a transaction that is rolled back}
        {--yes : Do not ask for confirmation}';

    protected $description = 'Publication permission: grant (stage 2, by a person)';

    protected function action(): string
    {
        return 'grant';
    }
}
