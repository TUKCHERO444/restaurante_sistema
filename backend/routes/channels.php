<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

// Cola de cocina: sólo cocina y administración.
Broadcast::channel('cocina', function ($user) {
    return in_array($user->rol, ['cocina', 'administrador'], true);
});

// POS de una mesa/pedido: personal de salón y administración.
Broadcast::channel('pedido.{pedidoId}', function ($user) {
    return in_array($user->rol, ['mozo', 'cajero', 'administrador'], true);
});

// Mapa de mesas del POS.
Broadcast::channel('pos', function ($user) {
    return in_array($user->rol, ['mozo', 'cajero', 'administrador'], true);
});
