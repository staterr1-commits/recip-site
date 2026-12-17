<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A person named in a source. death_year is bibliographic data only: no code
 * derives a rights status from it.
 */
class Person extends Model
{
    protected $table = 'persons';

    protected $fillable = ['display_name', 'sort_name', 'birth_year', 'death_year', 'death_year_source', 'authority_id'];

    protected function casts(): array
    {
        return ['birth_year' => 'integer', 'death_year' => 'integer'];
    }
}
