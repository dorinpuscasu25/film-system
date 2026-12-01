<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** The persistent pseudonym of a viewer in the reports of one titular (S000001, numbered per titular). */
#[Fillable(['content_creator_id', 'user_id', 'sequence', 'code'])]
class HolderViewerPseudonym extends Model
{
    protected function casts(): array
    {
        return ['sequence' => 'integer'];
    }
}
