<?php

namespace App\Models;

use App\Models\Concerns\HasCircuitEvent;
use App\Models\Concerns\HasPlayoff;
use App\Models\Concerns\HasTournament;
use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['competition_id', 'name', 'match_format', 'slots', 'registration_mode', 'circuit_tier', 'registration_closes_at', 'final_qualifiers'])]
class Category extends Model
{
    use HasCircuitEvent;

    /** @use HasFactory<CategoryFactory> */
    use HasFactory;
    use HasPlayoff;
    use HasTournament;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bracket_seeds' => 'array',
            'draw_seeds' => 'array',
            'registration_closes_at' => 'datetime',
            'final_qualifiers' => 'integer',
        ];
    }

    public function competition(): BelongsTo
    {
        return $this->belongsTo(Competition::class);
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    public function phases(): HasMany
    {
        return $this->hasMany(Phase::class);
    }

    public function rankings(): HasMany
    {
        return $this->hasMany(Ranking::class);
    }
}
