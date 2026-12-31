<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CsRoster extends Model
{
    use HasUuids;

    protected $table = 'cs_rosters';

    protected $keyType = 'string';
    public $incrementing = false;

    public const CODE_PAGI = 'P';
    public const CODE_SIANG = 'S';
    public const CODE_LIBUR = 'X';
    public const CODE_HARI_RAYA = 'HR';

    public const VALID_CODES = [
        self::CODE_PAGI,
        self::CODE_SIANG,
        self::CODE_LIBUR,
        self::CODE_HARI_RAYA,
    ];

    protected $fillable = [
        'cs_user_id',
        'tanggal',
        'shift_code',
        'building_id',
        'catatan',
        'updated_by',
    ];

    protected $casts = [
        'tanggal' => 'date:Y-m-d',
    ];

    public function cs(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cs_user_id');
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class, 'building_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function isDayOff(): bool
    {
        return in_array($this->shift_code, [self::CODE_LIBUR, self::CODE_HARI_RAYA], true);
    }
}
