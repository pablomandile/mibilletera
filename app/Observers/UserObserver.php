<?php

namespace App\Observers;

use App\Actions\SeedDefaultUserData;
use App\Models\Alert;
use App\Models\User;

class UserObserver
{
    public function created(User $user): void
    {
        (new SeedDefaultUserData())($user);

        if (! $user->isApproved()) {
            $this->avisarAdmins($user);
        }
    }

    /**
     * Una alerta en la campanita de cada admin, para que sepan que hay alguien
     * esperando que lo autoricen.
     */
    private function avisarAdmins(User $user): void
    {
        User::where('role', User::ROLE_ADMIN)->pluck('id')->each(fn ($adminId) => Alert::create([
            'user_id' => $adminId,
            'title' => 'Usuario nuevo para autorizar',
            'body' => "{$user->name} ({$user->email}) se registró y espera tu aprobación en Ajustes → Usuarios.",
        ]));
    }
}
