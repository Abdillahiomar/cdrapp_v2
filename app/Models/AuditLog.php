<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    /** Libellés des événements (journal) */
    public const EVENTS = [
        'login'               => 'Connexion',
        'logout'              => 'Déconnexion',
        'user.created'        => 'Utilisateur créé',
        'user.updated'        => 'Utilisateur modifié',
        'user.password_reset' => 'Mot de passe réinitialisé',
        'user.deactivated'    => 'Compte désactivé',
        'user.activated'      => 'Compte réactivé',
    ];

    protected $fillable = [
        'user_id',
        'user_name',
        'email',
        'target_user_id',
        'event',
        'details',
        'ip_address',
        'user_agent',
        'logged_at',
    ];

    protected $casts = [
        'logged_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }

    /**
     * Trace une action d'administration faite par l'utilisateur connecté sur $target.
     * Le mot de passe n'est jamais écrit dans $details.
     */
    public static function admin(string $event, User $target, ?string $details = null): void
    {
        $actor = auth()->user();

        static::create([
            'user_id'        => $actor?->id,
            'user_name'      => $actor?->name,
            'email'          => $actor?->email,
            'target_user_id' => $target->id,
            'event'          => $event,
            'details'        => trim($target->name . ' (' . $target->email . ')' . ($details ? ' : ' . $details : '')),
            'ip_address'     => request()->ip(),
            'user_agent'     => (string) request()->userAgent(),
            'logged_at'      => now(),
        ]);
    }
}
