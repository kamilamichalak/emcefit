<?php

namespace App\Domain\Scheduling\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Wariant zajęć na dany dzień, np. „Duże piłki” na TBC (biblioteka Majki). */
class ClassVariant extends Model
{
    protected $fillable = ['name', 'hidden'];

    protected function casts(): array
    {
        return ['hidden' => 'boolean'];
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('hidden', false);
    }
}
