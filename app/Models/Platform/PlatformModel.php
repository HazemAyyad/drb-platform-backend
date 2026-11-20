<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

abstract class PlatformModel extends Model
{
    use HasUuids;

    protected $connection = 'platform';
}
