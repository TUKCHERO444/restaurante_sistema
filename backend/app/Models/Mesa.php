<?php

namespace App\Models;

class Mesa extends ModeloBase
{
    protected $table = 'mesas';

    protected $fillable = [
        'area_id',
        'mesa_principal_id',
        'nombre',
        'asientos',
        'estado',
        'unida_en',
        'unida_por_id',
        'pos_x',
        'pos_y',
    ];

    protected function casts(): array
    {
        return [
            'asientos' => 'integer',
            'mesa_principal_id' => 'integer',
            'unida_en' => 'datetime',
            'unida_por_id' => 'integer',
            'pos_x' => 'integer',
            'pos_y' => 'integer',
        ];
    }

    public function area()
    {
        return $this->belongsTo(Area::class, 'area_id');
    }

    public function pedidos()
    {
        return $this->hasMany(Pedido::class, 'mesa_id');
    }

    public function reservas()
    {
        return $this->hasMany(Reserva::class, 'mesa_id');
    }

    public function principal()
    {
        return $this->belongsTo(Mesa::class, 'mesa_principal_id');
    }

    public function unidas()
    {
        return $this->hasMany(Mesa::class, 'mesa_principal_id');
    }

    public function unidaPor()
    {
        return $this->belongsTo(Usuario::class, 'unida_por_id');
    }

    public function estaUnida(): bool
    {
        return $this->mesa_principal_id !== null;
    }

    public function esPrincipalDeGrupo(): bool
    {
        if ($this->mesa_principal_id !== null) {
            return false;
        }

        return $this->relationLoaded('unidas')
            ? $this->unidas->isNotEmpty()
            : $this->unidas()->exists();
    }

    public function tienePedidoPendiente(): bool
    {
        return $this->relationLoaded('pedidos')
            ? $this->pedidos->contains(fn (Pedido $pedido) => $pedido->estado === 'pendiente')
            : $this->pedidos()->where('estado', 'pendiente')->exists();
    }

    public function getNombreGrupoAttribute(): string
    {
        $principal = $this->mesa_principal_id
            ? ($this->relationLoaded('principal') ? $this->principal : $this->principal()->first())
            : $this;

        if (! $principal) {
            return $this->nombre;
        }

        $unidas = $principal->relationLoaded('unidas')
            ? $principal->unidas
            : $principal->unidas()->get();

        return collect([$principal->nombre])
            ->merge($unidas->pluck('nombre'))
            ->filter()
            ->unique()
            ->implode(' + ');
    }

    public function scopeSinGrupo($query)
    {
        return $query
            ->whereNull('mesa_principal_id')
            ->whereDoesntHave('unidas');
    }

    public function scopeDisponibles($query)
    {
        return $query
            ->sinGrupo()
            ->whereDoesntHave('pedidos', fn ($q) => $q->where('estado', 'pendiente'))
            ->where('estado', '!=', 'reservada');
    }
}
