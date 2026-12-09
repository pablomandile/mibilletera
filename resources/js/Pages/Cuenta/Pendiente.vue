<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { IconHourglass } from '@tabler/icons-vue';

/*
 * La muestra el middleware `CuentaAprobada` a quien todavía no autorizó
 * ningún admin. Sin aprobar igual se puede salir, llevarse los datos o
 * borrar la cuenta.
 */
defineProps({
    email: { type: String, required: true },
});

const check = () => router.reload();
</script>

<template>
    <GuestLayout>
        <Head title="Cuenta pendiente" />

        <div class="flex items-center gap-3">
            <span class="grid place-items-center h-10 w-10 rounded-full bg-primary/10 text-primary shrink-0">
                <IconHourglass :size="22" :stroke="1.8" />
            </span>
            <h1 class="text-lg font-semibold text-surface-900 dark:text-surface-100">Tu cuenta está pendiente</h1>
        </div>

        <div class="mt-4 space-y-5">
            <p class="text-sm text-surface-600 dark:text-surface-300">
                Creaste la cuenta <span class="font-medium break-all">{{ email }}</span>, pero para usar
                Mi Billetera un administrador tiene que autorizarla. Ya le avisamos: cuando la apruebe vas a
                poder entrar con normalidad.
            </p>

            <button
                type="button"
                class="w-full rounded-lg bg-primary py-2.5 font-semibold text-primary-contrast hover:brightness-95 transition"
                @click="check"
            >
                Volver a fijarme
            </button>

            <p class="text-center text-sm text-surface-500">
                <Link :href="route('logout')" method="post" as="button" class="underline underline-offset-4 hover:text-primary">Salir</Link>
                ·
                <Link :href="route('profile.edit')" class="underline underline-offset-4 hover:text-primary">Eliminar mi cuenta</Link>
            </p>
        </div>
    </GuestLayout>
</template>
