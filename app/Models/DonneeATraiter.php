<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DonneeATraiter extends Model
{
    protected $table = 'donnees_a_traiter';

    protected $fillable = [
        'type',
        'source_id',
        'menage_id',
        'enqueteur_id',
        'payload',
        'statut',
        'traite_at',
        'traite_par_id',
    ];

    protected $casts = [
        'payload' => 'array',
        'traite_at' => 'datetime',
    ];

    public function menage(): BelongsTo
    {
        return $this->belongsTo(Menage::class);
    }

    public function enqueteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enqueteur_id');
    }

    public function validePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'traite_par_id');
    }
}
