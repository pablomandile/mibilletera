<script setup>
import { computed, reactive } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { formatMoney } from '@/money';

const props = defineProps({
    filas: { type: Array, default: () => [] },
    repetidas: { type: Number, default: 0 },
    preguntar: { type: Boolean, default: false },
    account: { type: Object, default: null },
    categories: { type: Array, default: () => [] },
});

// Lo que elige la persona por fila; importes y fechas quedan en el server.
const elecciones = reactive(
    Object.fromEntries(props.filas.map((f) => [f.external_id, { incluir: f.incluir ?? true, category_id: f.category_id ?? null }]))
);

const porTipo = computed(() => ({
    expense: props.categories.filter((c) => c.type === 'expense'),
    income: props.categories.filter((c) => c.type === 'income'),
}));

const nombreCategoria = computed(() => Object.fromEntries(props.categories.map((c) => [c.id, c.name])));
const hayComercios = props.filas.some((f) => f.comercio);

const incluidas = computed(() => props.filas.filter((f) => elecciones[f.external_id].incluir));
const sinCategoria = computed(() => incluidas.value.filter((f) => !elecciones[f.external_id].category_id).length);
const total = (type) => incluidas.value.filter((f) => f.type === type).reduce((s, f) => s + f.amount, 0);

const todas = computed({
    get: () => incluidas.value.length === props.filas.length,
    set: (v) => props.filas.forEach((f) => (elecciones[f.external_id].incluir = v)),
});

// Arriba el comercio si el reporte lo trae (si no, el canal); abajo el canal,
// la fecha y el número de operación.
const titulo = (f) => f.comercio || f.etiqueta || f.note.split(' · op. ')[0];
const detalle = (f) => [f.comercio ? f.etiqueta : null, fecha(f.date), `op. ${f.external_id.split(':')[0]}`].filter(Boolean).join(' · ');
// El resumen de cuenta trae solo el día: sin hora no se muestra «00:00».
const fecha = (d) => `${d.slice(8, 10)}/${d.slice(5, 7)}` + (d.slice(11, 16) === '00:00' ? '' : ` ${d.slice(11, 16)}`);

const form = useForm({ filas: [] });
const importar = () =>
    form
        .transform(() => ({
            filas: props.filas.map((f) => ({ external_id: f.external_id, ...elecciones[f.external_id], incluir: elecciones[f.external_id].incluir ? 1 : 0 })),
        }))
        .post(route('importar.confirmar'));

const cancelar = () => router.delete(route('importar.cancelar'));

const selectClass = 'w-full rounded-lg border-surface-300 dark:border-surface-700 bg-white dark:bg-surface-800 text-sm focus:border-primary focus:ring-primary';
</script>

<template>
    <Head title="Revisar importación" />

    <AppLayout title="Revisar importación">
        <div class="mx-auto max-w-3xl space-y-4">
            <div class="text-sm text-surface-500 space-y-1">
                <p>
                    <span class="font-semibold text-surface-900 dark:text-surface-100">{{ filas.length }} {{ filas.length === 1 ? 'movimiento nuevo' : 'movimientos nuevos' }}</span>
                    para <span class="font-semibold text-surface-900 dark:text-surface-100">{{ account?.name }}</span>.
                    <template v-if="repetidas">{{ repetidas }} ya {{ repetidas === 1 ? 'estaba importado' : 'estaban importados' }} y se saltean.</template>
                </p>
                <p>Destildá los que no quieras cargar (por ejemplo, una transferencia desde otra cuenta tuya que ya cargaste): no se van a volver a ofrecer.</p>
                <p v-if="!preguntar">Los que no tienen categoría van a quedar así: en Inicio vas a ver cuáles te faltan asignar.</p>
                <p v-if="hayComercios">La categoría que le des a cada comercio se recuerda para la próxima vez.</p>
            </div>

            <p v-if="form.errors.filas" class="text-sm text-rose-500">{{ form.errors.filas }}</p>

            <div class="rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800 overflow-hidden">
                <label class="flex items-center gap-3 px-4 py-2 border-b border-surface-100 dark:border-surface-800 bg-surface-50/50 dark:bg-surface-800/30 text-xs text-surface-500">
                    <input v-model="todas" type="checkbox" class="rounded border-surface-300 dark:border-surface-700 text-primary focus:ring-primary" />
                    Importar todos
                </label>

                <ul class="divide-y divide-surface-100 dark:divide-surface-800">
                    <li v-for="f in filas" :key="f.external_id" class="px-4 py-3" :class="{ 'opacity-50': !elecciones[f.external_id].incluir }">
                        <div class="flex items-start gap-3">
                            <input
                                v-model="elecciones[f.external_id].incluir"
                                type="checkbox"
                                class="mt-1 rounded border-surface-300 dark:border-surface-700 text-primary focus:ring-primary"
                                :aria-label="`Importar ${titulo(f)} del ${fecha(f.date)}`"
                            />
                            <div class="min-w-0 flex-1">
                                <div class="flex items-baseline justify-between gap-3">
                                    <p class="min-w-0 text-sm font-medium break-words">{{ titulo(f) }}</p>
                                    <p class="text-sm font-semibold whitespace-nowrap" :class="f.type === 'income' ? 'text-emerald-500' : 'text-rose-500'">
                                        {{ f.type === 'income' ? '+' : '−' }} {{ formatMoney(f.amount, '$') }}
                                    </p>
                                </div>
                                <p class="text-xs text-surface-500 break-words">{{ detalle(f) }}</p>
                                <p v-if="!preguntar && elecciones[f.external_id].category_id" class="mt-1 text-xs font-medium text-primary break-words">
                                    {{ nombreCategoria[elecciones[f.external_id].category_id] }}
                                </p>
                                <select
                                    v-if="preguntar"
                                    v-model="elecciones[f.external_id].category_id"
                                    :class="selectClass"
                                    class="mt-2"
                                    :disabled="!elecciones[f.external_id].incluir"
                                    :aria-label="`Categoría de ${titulo(f)} del ${fecha(f.date)}`"
                                >
                                    <option :value="null">Sin categoría</option>
                                    <option v-for="c in porTipo[f.type]" :key="c.id" :value="c.id">{{ c.name }}</option>
                                </select>
                            </div>
                        </div>
                    </li>
                </ul>
            </div>

            <!-- Pie con el resumen y las acciones: queda pegado abajo mientras se recorre la lista. -->
            <div id="pie-importacion" class="sticky bottom-20 md:bottom-4 z-10 rounded-2xl border border-surface-200 dark:border-surface-800 bg-white/95 dark:bg-surface-900/95 backdrop-blur shadow-lg px-4 py-3">
                <div class="flex flex-wrap items-center gap-3">
                    <p class="w-full sm:w-auto sm:flex-1 min-w-0 text-xs text-surface-500">
                        <span class="text-rose-500 font-semibold">− {{ formatMoney(total('expense'), '$') }}</span>
                        ·
                        <span class="text-emerald-500 font-semibold">+ {{ formatMoney(total('income'), '$') }}</span>
                        <template v-if="sinCategoria"> · {{ sinCategoria }} sin categoría</template>
                    </p>
                    <button type="button" class="ml-auto sm:ml-0 rounded-xl px-4 py-2.5 text-sm font-semibold text-surface-600 dark:text-surface-300 hover:bg-surface-100 dark:hover:bg-surface-800" @click="cancelar">Cancelar</button>
                    <button
                        type="button"
                        class="rounded-xl bg-primary px-5 py-2.5 text-sm font-semibold text-primary-contrast disabled:opacity-50"
                        :disabled="form.processing"
                        @click="importar"
                    >
                        {{ form.processing ? 'Importando…' : incluidas.length ? `Importar ${incluidas.length}` : 'Terminar' }}
                    </button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
