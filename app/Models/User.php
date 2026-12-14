<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
//use Spatie\LaravelPermission\Traits\HasRoles;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'phone', 'matricule', 'job_title', 'is_active', 'password', 'department_id', 'agency_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasRoles; // ← doit être présent

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    /** Compte autorisé à se connecter (absent = actif, avant la migration) */
    public function isActive(): bool
    {
        return $this->is_active ?? true;
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    /** Agence de l'utilisateur (une seule) : reprise sur les cash-out PCA */
    public function agency()
    {
        return $this->belongsTo(Agency::class);
    }

    
        
    
}
