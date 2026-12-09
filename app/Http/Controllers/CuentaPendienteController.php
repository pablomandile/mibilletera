<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * La pantalla de espera de una cuenta que ningún admin aprobó todavía
 * (ver el middleware `CuentaAprobada`).
 */
class CuentaPendienteController extends Controller
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        // Ya la aprobaron: «Volver a fijarme» la lleva a la app.
        if ($request->user()->isApproved()) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('Cuenta/Pendiente', [
            'email' => $request->user()->email,
        ]);
    }
}
