<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProfessionalBlock extends Model
{
    protected $fillable = ['professional_id', 'starts_at', 'ends_at', 'reason'];

    protected $casts = [
        'starts_at' => 'datetime:Y-m-d H:i',
        'ends_at' => 'datetime:Y-m-d H:i',
    ];

    public function professional()
    {
        return $this->belongsTo(Professional::class);
    }
}
