<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Staff extends Model
{
    use HasFactory;

    protected $fillable = [
        'organizer_id',
        'user_id',
        'gate_id',
        'nama',
        'email',
        'peran',
        'status',
    ];

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(Organizer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sessions(): BelongsToMany
    {
        return $this->belongsToMany(EventSession::class, 'staff_event_session')->orderBy('event_sessions.urutan')->orderBy('event_sessions.id');
    }

    public function gate(): BelongsTo
    {
        return $this->belongsTo(Gate::class);
    }
}
