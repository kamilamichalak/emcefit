<?php

namespace App\Domain\Clients\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Wpis z publicznej strony „Dołącz” (/dolacz, dawniej /dane) — imię i nazwisko, e-mail i telefon.
 * Nikt poza adminem/bazą go nie widzi.
 */
class EmailSubmission extends Model
{
    protected $fillable = ['full_name', 'email', 'phone', 'consent_at'];

    protected function casts(): array
    {
        return ['consent_at' => 'datetime'];
    }
}
