<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import Chart from 'primevue/chart';
import { computed, ref } from 'vue';

/*
 * Estadísticas de uso para admins. Solo totales anónimos: la política de
 * privacidad promete no analizar cómo usa la app cada persona (ver
 * AdminStatsController). Nada acá dice quién, solo cuántos.
 */
const props = defineProps({
    kpis: { type: Object, required: true },
    weekly: { type: Array, default: () => [] },
    engagement: { type: Array, default: () => [] },
    features: { type: Array, default: () => [] },
    total: { type: Number, default: 0 },
});

// Una sola serie por gráfico: ámbar 600, validado contra la superficie clara y
// la oscura (contraste ≥ 3:1 en las dos).
const SERIES = '#d97706';
const tick = '#a1a1aa';
const grid = 'rgba(148,163,184,0.15)';

const barDataset = (data, label) => ({
    label,
    data,
    backgroundColor: SERIES,
    borderRadius: { topLeft: 4, topRight: 4 },
    borderSkipped: 'start',
    maxBarThickness: 22,
});

const movementsData = computed(() => ({
    labels: props.weekly.map((w) => w.label),
    datasets: [barDataset(props.weekly.map((w) => w.movements), 'Movimientos')],
}));

const usersData = computed(() => ({
    labels: props.weekly.map((w) => w.label),
    datasets: [barDataset(props.weekly.map((w) => w.users), 'Usuarios activos')],
}));

const options = {
    maintainAspectRatio: false,
    plugins: {
        legend: { display: false },
        tooltip: { callbacks: { title: (items) => `Semana del ${items[0].label}` } },
    },
    scales: {
        x: { ticks: { color: tick, maxRotation: 0, autoSkipPadding: 8 }, grid: { display: false } },
        y: { ticks: { color: tick, precision: 0 }, grid: { color: grid }, border: { display: false }, beginAtZero: true },
    },
};

const showTable = ref(false);

const pct = (n) => (props.total ? Math.round((n / props.total) * 100) : 0);
const maxEngagement = computed(() => Math.max(1, ...props.engagement.map((e) => e.count)));

const tiles = computed(() => [
    { label: 'Usuarios con acceso', value: props.kpis.users, hint: props.kpis.pending ? `${props.kpis.pending} esperando aprobación` : 'ninguno esperando aprobación' },
    { label: 'Activos últimos 7 días', value: props.kpis.active7, hint: `${pct(props.kpis.active7)}% de los usuarios` },
    { label: 'Activos últimos 30 días', value: props.kpis.active30, hint: `${pct(props.kpis.active30)}% de los usuarios` },
    { label: 'Movimientos en 30 días', value: props.kpis.movementsLast30, hint: 'cargados a mano' },
    { label: 'Altas en 30 días', value: props.kpis.newLast30, hint: 'cuentas nuevas' },
]);
</script>

<template>
    <Head title="Estadísticas de uso" />

    <AppLayout title="Estadísticas de uso">
        <div class="mx-auto max-w-3xl space-y-6">
            <p class="text-sm text-surface-500">
                Totales de toda la app, sin datos de ninguna persona en particular. «Activo» es quien cargó al menos un
                movimiento en el período; los que genera la app sola (fijos, cuotas, recurrentes) no cuentan.
                Para administrar las cuentas, andá a <Link :href="route('admin.users.index')" class="text-primary underline underline-offset-4">Usuarios</Link>.
            </p>

            <!-- Números principales -->
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                <div
                    v-for="t in tiles"
                    :key="t.label"
                    class="rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800 px-4 py-3 min-w-0"
                >
                    <p class="text-xs text-surface-500">{{ t.label }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums">{{ t.value }}</p>
                    <p class="mt-0.5 text-xs text-surface-500 break-words">{{ t.hint }}</p>
                </div>
            </div>

            <!-- Por semana -->
            <section class="rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800 p-4 space-y-5">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="text-sm font-semibold">Últimas 12 semanas</h2>
                    <button type="button" class="text-xs font-medium text-primary" @click="showTable = !showTable">
                        {{ showTable ? 'Ver gráficos' : 'Ver como tabla' }}
                    </button>
                </div>

                <template v-if="!showTable">
                    <div>
                        <p class="mb-2 text-xs text-surface-500">Movimientos cargados por semana</p>
                        <Chart type="bar" :data="movementsData" :options="options" class="h-48" />
                    </div>
                    <div>
                        <p class="mb-2 text-xs text-surface-500">Usuarios activos por semana</p>
                        <Chart type="bar" :data="usersData" :options="options" class="h-48" />
                    </div>
                </template>

                <table v-else class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-xs text-surface-500">
                            <th class="py-1.5 font-medium">Semana del</th>
                            <th class="py-1.5 font-medium text-right">Movimientos</th>
                            <th class="py-1.5 font-medium text-right">Usuarios activos</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-surface-100 dark:divide-surface-800">
                        <tr v-for="w in weekly" :key="w.label">
                            <td class="py-1.5">{{ w.label }}</td>
                            <td class="py-1.5 text-right tabular-nums">{{ w.movements }}</td>
                            <td class="py-1.5 text-right tabular-nums">{{ w.users }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>

            <!-- Intensidad de uso -->
            <section class="rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800 p-4 space-y-3">
                <div>
                    <h2 class="text-sm font-semibold">Cuánto se usa</h2>
                    <p class="text-xs text-surface-500">Usuarios según cuántos movimientos cargaron en los últimos 30 días.</p>
                </div>
                <div v-for="e in engagement" :key="e.label" class="grid grid-cols-[5.5rem_1fr_auto] items-center gap-3">
                    <span class="text-sm">{{ e.label }}</span>
                    <span class="h-2.5 rounded-full bg-surface-100 dark:bg-surface-800 overflow-hidden">
                        <span class="block h-full rounded-full" :style="{ width: `${(e.count / maxEngagement) * 100}%`, backgroundColor: SERIES }"></span>
                    </span>
                    <span class="text-sm tabular-nums text-right w-8">{{ e.count }}</span>
                </div>
            </section>

            <!-- Funciones -->
            <section class="rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800 p-4 space-y-3">
                <div>
                    <h2 class="text-sm font-semibold">Qué funciones se usan</h2>
                    <p class="text-xs text-surface-500">Usuarios que la usaron alguna vez, sobre {{ total }} con acceso.</p>
                </div>
                <div v-for="f in features" :key="f.label" class="grid grid-cols-[minmax(0,10rem)_1fr_auto] items-center gap-3">
                    <span class="text-sm break-words">{{ f.label }}</span>
                    <span class="h-2.5 rounded-full bg-surface-100 dark:bg-surface-800 overflow-hidden">
                        <span class="block h-full rounded-full" :style="{ width: `${pct(f.count)}%`, backgroundColor: SERIES }"></span>
                    </span>
                    <span class="text-sm tabular-nums text-right whitespace-nowrap">
                        {{ f.count }} <span class="text-xs text-surface-500">({{ pct(f.count) }}%)</span>
                    </span>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
