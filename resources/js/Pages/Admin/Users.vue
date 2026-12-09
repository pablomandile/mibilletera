<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { IconShieldCheck, IconUser, IconUserCheck, IconUserX, IconUserPause, IconHourglass } from '@tabler/icons-vue';
import { computed } from 'vue';
import { confirmAction } from '@/composables/useConfirm';

const props = defineProps({
    users: { type: Array, default: () => [] },
});

const page = usePage();
const errors = computed(() => page.props.errors ?? {});

const pending = computed(() => props.users.filter((u) => !u.approved));
const active = computed(() => props.users.filter((u) => u.approved));

const changeRole = (user, role) => {
    if (role === user.role) return;
    router.patch(route('admin.users.role', user.id), { role }, { preserveScroll: true });
};

const approve = (user) => {
    router.post(route('admin.users.approve', user.id), {}, { preserveScroll: true });
};

const reject = async (user) => {
    const ok = await confirmAction({
        title: '¿Rechazar esta cuenta?',
        message: `Se borra la cuenta de ${user.email}. Si se vuelve a registrar, va a aparecer de nuevo acá.`,
        confirmLabel: 'Rechazar',
        danger: true,
    });
    if (ok) router.delete(route('admin.users.reject', user.id), { preserveScroll: true });
};

const revoke = async (user) => {
    const ok = await confirmAction({
        title: '¿Suspender el acceso?',
        message: `${user.name} no va a poder usar la app hasta que lo vuelvas a aprobar. Sus datos se conservan.`,
        confirmLabel: 'Suspender',
        danger: true,
    });
    if (ok) router.post(route('admin.users.revoke', user.id), {}, { preserveScroll: true });
};
</script>

<template>
    <Head title="Usuarios" />

    <AppLayout title="Usuarios">
        <div class="mx-auto max-w-3xl space-y-6">
            <p class="text-sm text-surface-500">
                Las cuentas nuevas quedan <span class="font-medium">pendientes</span> hasta que las autorices: mientras
                tanto no pueden usar la app. Asigná el rol <span class="font-medium">Admin</span> para dar acceso al
                panel de administración.
            </p>

            <p v-if="errors.role" class="rounded-lg bg-rose-500/10 px-3 py-2 text-sm text-rose-500">
                {{ errors.role }}
            </p>

            <!-- Pendientes de aprobación -->
            <section v-if="pending.length" class="space-y-2">
                <p class="px-1 text-xs font-medium uppercase tracking-wide text-surface-500">
                    Esperan aprobación ({{ pending.length }})
                </p>
                <div class="rounded-2xl bg-white dark:bg-surface-900 border border-amber-300 dark:border-amber-700/60 divide-y divide-surface-100 dark:divide-surface-800 overflow-hidden">
                    <div v-for="u in pending" :key="u.id" class="flex flex-wrap items-center gap-3 px-4 py-3">
                        <span class="grid place-items-center h-10 w-10 rounded-full overflow-hidden shrink-0 bg-amber-500/15 text-amber-600">
                            <img v-if="u.avatar" :src="u.avatar" alt="" class="h-full w-full object-cover" />
                            <IconHourglass v-else :size="20" />
                        </span>

                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium break-words hyphens-auto">{{ u.name }}</p>
                            <p class="text-xs text-surface-500 break-all">{{ u.email }} · {{ u.created_at }}</p>
                        </div>

                        <div class="flex w-full gap-2 sm:w-auto">
                            <button
                                type="button"
                                class="flex flex-1 items-center justify-center gap-1.5 rounded-lg bg-primary px-3 py-2 text-sm font-semibold text-primary-contrast hover:brightness-95 transition sm:flex-none"
                                @click="approve(u)"
                            >
                                <IconUserCheck :size="18" /> Aprobar
                            </button>
                            <button
                                type="button"
                                class="flex flex-1 items-center justify-center gap-1.5 rounded-lg border border-surface-300 dark:border-surface-700 px-3 py-2 text-sm font-medium text-rose-500 hover:bg-rose-500/10 transition sm:flex-none"
                                @click="reject(u)"
                            >
                                <IconUserX :size="18" /> Rechazar
                            </button>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Con acceso -->
            <section class="space-y-2">
                <p v-if="pending.length" class="px-1 text-xs font-medium uppercase tracking-wide text-surface-500">Con acceso</p>
                <div class="rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800 divide-y divide-surface-100 dark:divide-surface-800 overflow-hidden">
                    <div v-for="u in active" :key="u.id" class="flex items-center gap-3 px-4 py-3">
                        <span class="grid place-items-center h-10 w-10 rounded-full overflow-hidden shrink-0"
                            :class="u.role === 'admin' ? 'bg-primary text-primary-contrast' : 'bg-surface-200 dark:bg-surface-700'">
                            <img v-if="u.avatar" :src="u.avatar" alt="" class="h-full w-full object-cover" />
                            <IconShieldCheck v-else-if="u.role === 'admin'" :size="20" />
                            <IconUser v-else :size="20" class="text-surface-500" />
                        </span>

                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium break-words hyphens-auto">
                                {{ u.name }}
                                <span v-if="u.is_self" class="ml-1 text-xs text-primary">(vos)</span>
                            </p>
                            <p class="text-xs text-surface-500 break-all">{{ u.email }} · {{ u.created_at }}</p>
                        </div>

                        <select
                            :value="u.role"
                            class="text-sm rounded-lg border-surface-300 dark:border-surface-700 bg-surface-50 dark:bg-surface-800 py-1.5 pr-8"
                            @change="changeRole(u, $event.target.value)"
                        >
                            <option value="user">Usuario</option>
                            <option value="admin">Admin</option>
                        </select>

                        <button
                            v-if="u.role !== 'admin'"
                            type="button"
                            class="grid place-items-center h-9 w-9 shrink-0 rounded-lg text-surface-500 hover:bg-rose-500/10 hover:text-rose-500 transition"
                            title="Suspender acceso"
                            aria-label="Suspender acceso"
                            @click="revoke(u)"
                        >
                            <IconUserPause :size="20" />
                        </button>
                        <span v-else class="h-9 w-9 shrink-0" aria-hidden="true"></span>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
