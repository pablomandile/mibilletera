<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class AdminUserController extends Controller
{
    public function index()
    {
        $users = User::query()
            // Primero los que esperan aprobación, los más nuevos arriba.
            ->orderByRaw('approved_at IS NULL AND role <> ? DESC', [User::ROLE_ADMIN])
            ->orderByDesc('created_at')
            ->get(['id', 'name', 'email', 'role', 'avatar', 'approved_at', 'created_at'])
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'avatar' => $u->avatar,
                'approved' => $u->isApproved(),
                'created_at' => $u->created_at->translatedFormat('d M Y'),
                'is_self' => $u->id === Auth::id(),
            ]);

        return Inertia::render('Admin/Users', [
            'users' => $users,
        ]);
    }

    public function updateRole(Request $request, User $user)
    {
        $data = $request->validate([
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_USER])],
        ]);

        // Evita que un admin se quite a sí mismo el rol (riesgo de quedar sin acceso).
        if ($user->id === Auth::id() && $data['role'] !== User::ROLE_ADMIN) {
            return back()->withErrors(['role' => 'No podés quitarte el rol de administrador a vos mismo.']);
        }

        $user->role = $data['role'];

        // Hacerlo admin es darle acceso: si después le sacan el rol, sigue aprobado.
        if ($user->isAdmin()) {
            $user->approved_at ??= now();
        }

        $user->save();

        return back()->with('success', 'Rol actualizado.');
    }

    /**
     * Autoriza una cuenta nueva (o una suspendida) para usar la app.
     */
    public function approve(User $user): RedirectResponse
    {
        $user->approve();

        return back()->with('success', "{$user->name} ya puede usar la app.");
    }

    /**
     * Suspende el acceso de una cuenta aprobada: sus datos quedan, pero vuelve
     * a la pantalla de espera hasta que la aprueben de nuevo.
     */
    public function revoke(User $user): RedirectResponse
    {
        if ($user->isAdmin()) {
            return back()->withErrors(['role' => 'A un administrador no se le puede suspender el acceso: primero pasalo a Usuario.']);
        }

        $user->revokeApproval();

        return back()->with('success', "Se suspendió el acceso de {$user->name}.");
    }

    /**
     * Rechaza una cuenta que esperaba aprobación: la borra, como si la persona
     * la hubiera eliminado. Solo para pendientes: una cuenta en uso se suspende.
     */
    public function reject(User $user): RedirectResponse
    {
        if ($user->isApproved()) {
            return back()->withErrors(['role' => 'Solo se pueden rechazar cuentas pendientes. Para una cuenta en uso, suspendé el acceso.']);
        }

        // Igual que ProfileController@destroy: archivos y sesiones, después la fila.
        Storage::disk('public')->deleteDirectory("transactions/{$user->id}");
        Storage::disk('public')->deleteDirectory("categories/{$user->id}");
        DB::table('sessions')->where('user_id', $user->id)->delete();

        $user->delete();

        return back()->with('success', "Se rechazó la cuenta de {$user->email}.");
    }
}
