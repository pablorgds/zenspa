<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Professional extends Model
{
    use HasFactory;
    protected $fillable = ['name', 'role', 'avatar', 'rating', 'specialties'];

    // The link to a user is internal: only admin and the owner's own routes read it.
    protected $hidden = ['user_id'];

    protected $casts = [
        'specialties' => 'array',
        'rating' => 'float',
    ];

    public function availabilities()
    {
        return $this->hasMany(Availability::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function blocks()
    {
        return $this->hasMany(ProfessionalBlock::class);
    }

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }
}
