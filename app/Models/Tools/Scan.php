<?php

declare(strict_types=1);

namespace App\Models\Tools;

use Database\Factories\Tools\ScanFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $uuid
 * @property string $url
 * @property string $user_agent
 * @property string $ip_address
 * @property array<string, mixed>|null $results
 * @property \Illuminate\Support\Carbon $created_at
 */
final class Scan extends Model
{
    /** @use HasFactory<ScanFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'tools_scans';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'uuid',
        'url',
        'ip_address',
        'user_agent',
        'results',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'results' => 'array',
        ];
    }
}
