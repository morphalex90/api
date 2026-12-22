<?php

declare(strict_types=1);

namespace App\Models\Tools;

use Database\Factories\Tools\StarFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

final class Star extends Model
{
    /** @use HasFactory<StarFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'tools_stars';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'vote',
        'ip_address',
    ];
}
