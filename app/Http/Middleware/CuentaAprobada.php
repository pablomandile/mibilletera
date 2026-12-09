<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Frena a las cuentas que ningún admin autorizó todavía (`approved_at` null):
 * las altas nuevas, por email o con Google, y las que un admin suspendió.
 *
 * Como `AceptoTerminos`, va en todo el grupo `web`: una ruta nueva nace
 * cubierta y lo que se exceptúa está a la vista en una sola lista. Corre
 * después de ese: primero se aceptan los términos, después se espera.
 */
class CuentaAprobada
{
    /**
     * Lo que se puede hacer sin estar aprobado: ver la pantalla de espera,
     * salir, leer los textos y los derechos que no dependen de nada —llevarse
     * los datos y borrar la cuenta—.
     *
     * @var list<string>
     */
    public const EXENTAS = [
        'cuenta.pendiente',
        'terminos',
        'terminos.*',
        'privacidad',
        'cookies',
        'logout',
        'profile.edit',
        'profile.destroy',
        'exportacion.datos',
        'verification.*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $usuario = $request->user();

        if (! $usuario instanceof User || $usuario->isApproved() || $this->exenta($request)) {
            return $next($request);
        }

        // El precalentado del modo sin conexión: ver AceptoTerminos.
        if ($request->hasHeader('X-Precalentado')) {
            return response()->noContent(409);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'message' => 'Tu cuenta todavía no fue aprobada por un administrador.',
            ], 403);
        }

        return redirect()->route('cuenta.pendiente');
    }

    private function exenta(Request $request): bool
    {
        $nombre = $request->route()?->getName();

        // Sin nombre: la raíz (que redirige) y rutas de paquetes, no pantallas.
        return $nombre === null || Str::is(self::EXENTAS, $nombre);
    }
}
