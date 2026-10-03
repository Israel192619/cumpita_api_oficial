<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Tymon\JWTAuth\Contracts\JWTSubject;


#[Fillable(['name', 'username', 'email', 'password', 'pin', 'role_id', 'estacion_id', 'asignacion_delivery_automatica'])]
#[Hidden(['password', 'pin', 'remember_token'])]
class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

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
            'asignacion_delivery_automatica' => 'boolean',
        ];
    }
    /**
     * Get the identifier that will be stored in the JWT token.
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return an array with custom claims to be added to the JWT token.
     */
    public function getJWTCustomClaims()
    {
        return [];
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function estacion()
    {
        return $this->belongsTo(EstacionTrabajo::class, 'estacion_id');
    }

    public function perfilUsuarios(){
        return $this->hasOne(PerfilUsuario::class, 'user_id');
    }

    public function cajas()
    {
        return $this->hasMany(Caja::class);
    }

    public function cajasCompartidas()
    {
        return $this->belongsToMany(Caja::class, 'caja_usuarios')
            ->wherePivot('estado', 'aceptada')
            ->withPivot('asignado_por', 'estado', 'respondida_en')
            ->withTimestamps();
    }

    public function historialCambiosOrden()
    {
        return $this->hasMany(HistorialCambioOrden::class, 'user_id');
    }

    public function fichasServicio()
    {
        return $this->hasMany(Orden::class, 'mesero_id');
    }
}
