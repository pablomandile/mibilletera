<script setup>
import { computed, ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { offline } from '@/offline/connection';
import { ops } from '@/offline/outbox';
import { IconFileImport, IconFileSpreadsheet } from '@tabler/icons-vue';

const props = defineProps({
    accounts: { type: Array, default: () => [] },
    defaultAccountId: { type: Number, default: null },
});

const form = useForm({
    archivo: null,
    account_id: props.defaultAccountId ?? props.accounts.find((a) => a.currency_code === 'ARS')?.id ?? null,
    preguntar: true,
});

const input = ref(null);
const elegir = (e) => (form.archivo = e.target.files?.[0] ?? null);

// Sin conexión no se puede leer el archivo; y con cambios sin sincronizar, las
// categorías nuevas todavía no existen en el server.
const bloqueo = computed(() => {
    if (offline.value) return 'Necesitás conexión para importar.';
    if (ops.value.length) return 'Esperá a que se sincronicen los cambios pendientes.';
    return null;
});

const enviar = () =>
    form
        .transform((d) => ({ ...d, preguntar: d.preguntar ? 1 : 0 }))
        .post(route('importar.leer'), { forceFormData: true });

const card = 'rounded-2xl bg-white dark:bg-surface-900 border border-surface-200 dark:border-surface-800';
const inputClass = 'mt-1 w-full rounded-lg border-surface-300 dark:border-surface-700 bg-white dark:bg-surface-800 focus:border-primary focus:ring-primary';
</script>

<template>
    <Head title="Importar de Mercado Pago" />

    <AppLayout title="Importar de Mercado Pago">
        <div class="mx-auto max-w-xl space-y-4">
            <p class="text-sm text-surface-500">
                Subí el <strong class="font-semibold text-surface-700 dark:text-surface-200">resumen de cuenta</strong> de Mercado Pago en CSV
                (se llama <span class="font-mono text-xs break-all">account_statement-…csv</span>): trae todas las operaciones con el nombre
                del comercio o de la persona. También sirve el reporte de liquidaciones (<span class="font-mono text-xs break-all">settlement_…csv</span>),
                pero sin nombres. Podés subir el mismo reporte más de una vez, o uno de cada tipo: lo que ya importaste no se repite.
            </p>

            <form :class="card" class="p-4 space-y-4" @submit.prevent="enviar">
                <div>
                    <span class="text-sm font-medium">Archivo</span>
                    <button
                        type="button"
                        class="mt-1 w-full flex items-center gap-3 rounded-xl border-2 border-dashed px-4 py-4 text-left transition"
                        :class="form.archivo ? 'border-primary/50 bg-primary/5' : 'border-surface-300 dark:border-surface-700 hover:border-primary'"
                        @click="input.click()"
                    >
                        <IconFileSpreadsheet :size="28" class="shrink-0 text-surface-400" />
                        <span class="min-w-0">
                            <span class="block text-sm font-medium break-all">{{ form.archivo ? form.archivo.name : 'Elegir el CSV' }}</span>
                            <span class="block text-xs text-surface-500">{{ form.archivo ? 'Tocá para cambiarlo' : 'El archivo se lee y se descarta: no se guarda.' }}</span>
                        </span>
                    </button>
                    <input ref="input" type="file" accept=".csv,text/csv" class="hidden" @change="elegir" />
                    <p v-if="form.errors.archivo" class="mt-1 text-sm text-rose-500">{{ form.errors.archivo }}</p>
                </div>

                <label class="block">
                    <span class="text-sm font-medium">Cuenta donde se cargan</span>
                    <select v-model="form.account_id" :class="inputClass">
                        <option :value="null" disabled>Elegí una cuenta</option>
                        <option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }} ({{ a.currency_code }})</option>
                    </select>
                    <span v-if="form.errors.account_id" class="mt-1 block text-sm text-rose-500">{{ form.errors.account_id }}</span>
                    <span v-else class="mt-1 block text-xs text-surface-500">Si no tenés una cuenta de Mercado Pago, creala en Ajustes → Cuentas.</span>
                </label>

                <label class="flex items-start gap-3">
                    <input v-model="form.preguntar" type="checkbox" class="mt-0.5 rounded border-surface-300 dark:border-surface-700 text-primary focus:ring-primary" />
                    <span>
                        <span class="block text-sm font-medium">Preguntar categorías</span>
                        <span class="block text-xs text-surface-500">Elegís la categoría de cada movimiento antes de importar. Si no, quedan sin categoría para asignarla después.</span>
                    </span>
                </label>

                <p v-if="bloqueo" class="text-sm text-amber-600 dark:text-amber-400">{{ bloqueo }}</p>

                <button
                    type="submit"
                    class="w-full flex items-center justify-center gap-2 rounded-xl bg-primary py-3 font-semibold text-primary-contrast disabled:opacity-50"
                    :disabled="!form.archivo || !form.account_id || form.processing || !!bloqueo"
                >
                    <IconFileImport :size="20" />
                    {{ form.processing ? 'Leyendo…' : 'Revisar movimientos' }}
                </button>
            </form>
        </div>
    </AppLayout>
</template>
