<script setup>
import { computed, ref, watch, onMounted } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import TransactionRow from '@/Components/TransactionRow.vue';
import TransactionDetail from '@/Components/TransactionDetail.vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { mutate } from '@/offline/mutate';
import { openTransactionEdit } from '@/offline/pages';
import { formatMoney } from '@/money';
import { IconSearch, IconX, IconAdjustmentsHorizontal, IconChevronDown } from '@tabler/icons-vue';

const props = defineProps({
    query: { type: String, default: '' },
    month: { type: String, default: null },
    category: { type: String, default: null },
    months: { type: Array, default: () => [] },
    categories: { type: Array, default: () => [] },
    totals: { type: Object, default: null },
    transactions: { type: Array, default: () => [] },
    truncated: { type: Boolean, default: false },
    baseSymbol: { type: String, default: '$' },
    symbols: { type: Object, default: () => ({}) },
});

// ---- Campo de búsqueda: busca mientras se escribe, con una pausa corta ----
const term = ref(props.query);
const input = ref(null);
let timer = null;

// ---- Opciones avanzadas: mes y categoría. Se combinan con el texto. ----
const month = ref(props.month ?? '');
const category = ref(props.category ?? '');
const advancedOpen = ref(Boolean(props.month || props.category));
const hasFilters = computed(() => Boolean(props.month || props.category));
const active = computed(() => Boolean(props.query || hasFilters.value));

const MONTHS_LONG = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
const monthLabel = (ym) => `${MONTHS_LONG[Number(ym.slice(5, 7)) - 1]} ${ym.slice(0, 4)}`;
const byType = computed(() => ({
    expense: props.categories.filter((c) => c.type === 'expense'),
    income: props.categories.filter((c) => c.type === 'income'),
}));
const categoryLabel = computed(() => {
    if (props.category === 'none') return 'sin categoría';
    const c = props.categories.find((c) => String(c.id) === String(props.category));
    return c ? `en ${c.name}` : '';
});

const search = () => {
    clearTimeout(timer);
    const params = {};
    if (term.value.trim()) params.q = term.value.trim();
    if (month.value) params.month = month.value;
    if (category.value) params.category = category.value;
    router.get(route('transactions.search'), params, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    });
};

watch(term, (value) => {
    clearTimeout(timer);
    if (value.trim() === props.query) return;
    timer = setTimeout(search, 350);
});
watch([month, category], search);

const clearFilters = () => {
    month.value = '';
    category.value = '';
};

const clear = () => {
    term.value = '';
    input.value?.focus();
};

onMounted(() => { if (!props.query) input.value?.focus(); });

// Borrados encolados sin conexión: se ocultan hasta que vuelva la señal.
const removed = ref(new Set());
const shown = computed(() => props.transactions.filter((t) => !removed.value.has(String(t.id))));

const MONTHS_SHORT = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];
const WEEKDAYS = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];

// Los resultados cruzan meses y años: el separador lleva el año completo.
function dateLabel(dateStr) {
    const d = new Date(dateStr + 'T00:00:00');
    return { day: `${d.getDate()} ${MONTHS_SHORT[d.getMonth()]} ${d.getFullYear()}`, weekday: WEEKDAYS[d.getDay()] };
}

const groups = computed(() => {
    const map = new Map();
    for (const t of shown.value) {
        if (!map.has(t.date)) map.set(t.date, []);
        map.get(t.date).push(t);
    }
    return Array.from(map.entries()).map(([date, items]) => ({ date, ...dateLabel(date), items }));
});

const countLabel = computed(() => {
    const n = shown.value.length;
    if (props.truncated) return `Mostrando los ${n} más recientes`;
    return n === 1 ? '1 movimiento' : `${n} movimientos`;
});

// Qué se buscó, para el cartel de «no hay resultados».
const searchedLabel = computed(() =>
    [props.query ? `con «${props.query}» en la nota` : '', categoryLabel.value, props.month ? `en ${monthLabel(props.month)}` : '']
        .filter(Boolean)
        .join(', ')
);

const selectClass = 'w-full rounded-xl border-surface-200 dark:border-surface-700 bg-white dark:bg-surface-800 text-sm focus:border-primary focus:ring-primary';

// ---- Ficha de detalle + borrado ----
const selectedTransaction = ref(null);
const openDetail = (t) => (selectedTransaction.value = t);
const closeDetail = () => (selectedTransaction.value = null);
const deleteTransaction = async (id) => {
    const row = shown.value.find((t) => String(t.id) === String(id));
    const result = await mutate(
        { entity: 'transaction', action: 'delete', id, before: row ?? null },
        (extra) =>
            router.delete(route('transactions.destroy', id), {
                preserveScroll: true,
                onSuccess: () => (selectedTransaction.value = null),
                ...extra,
            })
    );
    if (result === 'queued') {
        removed.value = new Set([...removed.value, String(id)]);
        selectedTransaction.value = null;
    }
};

const page = usePage();
const editTransaction = (row) => openTransactionEdit(row, page.version);
</script>

<template>
    <Head title="Buscar" />

    <AppLayout title="Buscar">
        <div class="mx-auto max-w-3xl space-y-4">
            <form class="relative" role="search" @submit.prevent="search">
                <IconSearch :size="20" class="absolute left-3 top-1/2 -translate-y-1/2 text-surface-400 pointer-events-none" />
                <input
                    ref="input"
                    v-model="term"
                    type="search"
                    enterkeyhint="search"
                    placeholder="Buscar en las notas de ingresos y gastos"
                    aria-label="Buscar en las notas"
                    class="w-full rounded-2xl border border-surface-200 dark:border-surface-800 bg-white dark:bg-surface-900 pl-10 pr-10 py-3 text-sm focus:border-primary focus:ring-primary [&::-webkit-search-cancel-button]:hidden"
                />
                <button
                    v-if="term"
                    type="button"
                    class="absolute right-2 top-1/2 -translate-y-1/2 grid place-items-center h-8 w-8 rounded-lg text-surface-400 hover:bg-surface-100 dark:hover:bg-surface-800"
                    aria-label="Borrar búsqueda"
                    @click="clear"
                >
                    <IconX :size="18" />
                </button>
            </form>

            <div class="rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800">
                <button
                    type="button"
                    class="flex w-full items-center gap-2 px-4 py-2.5 text-sm text-surface-600 dark:text-surface-300"
                    :aria-expanded="advancedOpen"
                    aria-controls="busqueda-avanzada"
                    @click="advancedOpen = !advancedOpen"
                >
                    <IconAdjustmentsHorizontal :size="18" class="text-surface-400" />
                    <span class="font-medium">Opciones avanzadas</span>
                    <span v-if="hasFilters" class="rounded-full bg-primary/15 px-2 py-0.5 text-2xs font-semibold text-primary">{{ (month ? 1 : 0) + (category ? 1 : 0) }}</span>
                    <IconChevronDown :size="18" class="ml-auto text-surface-400 transition-transform" :class="{ 'rotate-180': advancedOpen }" />
                </button>

                <div v-show="advancedOpen" id="busqueda-avanzada" class="grid gap-3 border-t border-surface-100 dark:border-surface-800 px-4 py-3 sm:grid-cols-2">
                    <label class="block space-y-1">
                        <span class="text-xs font-medium text-surface-500">Mes</span>
                        <select v-model="month" :class="selectClass">
                            <option value="">Cualquier mes</option>
                            <option v-for="m in months" :key="m" :value="m">{{ monthLabel(m) }}</option>
                        </select>
                    </label>
                    <label class="block space-y-1">
                        <span class="text-xs font-medium text-surface-500">Categoría</span>
                        <select v-model="category" :class="selectClass">
                            <option value="">Cualquier categoría</option>
                            <option value="none">Sin categoría</option>
                            <optgroup v-if="byType.expense.length" label="Gastos">
                                <option v-for="c in byType.expense" :key="c.id" :value="String(c.id)">{{ c.name }}</option>
                            </optgroup>
                            <optgroup v-if="byType.income.length" label="Ingresos">
                                <option v-for="c in byType.income" :key="c.id" :value="String(c.id)">{{ c.name }}</option>
                            </optgroup>
                        </select>
                    </label>
                    <button
                        v-if="month || category"
                        type="button"
                        class="justify-self-start text-xs font-semibold text-primary sm:col-span-2"
                        @click="clearFilters"
                    >
                        Quitar filtros
                    </button>
                </div>
            </div>

            <p v-if="active && groups.length" class="px-1 text-xs text-surface-500">
                {{ countLabel }}
                <template v-if="totals">
                    <template v-if="totals.expense"> · <span class="font-semibold text-rose-500">− {{ formatMoney(totals.expense, baseSymbol) }}</span></template>
                    <template v-if="totals.income"> · <span class="font-semibold text-emerald-500">+ {{ formatMoney(totals.income, baseSymbol) }}</span></template>
                </template>
            </p>

            <div v-if="!active" class="rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800 p-10 text-center">
                <p class="text-surface-500">Escribí una palabra de la nota, o elegí un mes o una categoría en las opciones avanzadas, para encontrar ingresos y gastos de cualquier fecha.</p>
            </div>

            <div v-else-if="!groups.length" class="rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800 p-10 text-center">
                <p class="text-surface-500 break-words">No hay ingresos ni gastos {{ searchedLabel }}.</p>
            </div>

            <div v-for="group in groups" :key="group.date" class="rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800 overflow-hidden">
                <div class="flex items-center gap-2 px-4 py-2 border-b border-surface-100 dark:border-surface-800 bg-surface-50/50 dark:bg-surface-800/30 text-2xs text-surface-500">
                    <span class="font-medium text-surface-600 dark:text-surface-400 whitespace-nowrap">{{ group.day }}</span>
                    <span>{{ group.weekday }}</span>
                </div>

                <div class="divide-y divide-surface-100 dark:divide-surface-800">
                    <TransactionRow
                        v-for="t in group.items"
                        :key="t.id"
                        :transaction="t"
                        :symbols="symbols"
                        :base-symbol="baseSymbol"
                        @open="openDetail"
                        @delete="deleteTransaction"
                    />
                </div>
            </div>
        </div>

        <TransactionDetail
            :transaction="selectedTransaction"
            :symbols="symbols"
            :base-symbol="baseSymbol"
            @close="closeDetail"
            @delete="deleteTransaction"
            @edit="editTransaction"
        />
    </AppLayout>
</template>
