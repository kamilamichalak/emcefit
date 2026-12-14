<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ClassTypeBadge from '@/Components/ClassTypeBadge.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { confirmDialog } from '@/Utils/dialog';
import { computed, reactive, ref } from 'vue';

const props = defineProps({
    month: { type: Object, required: true },
    monthOptions: { type: Array, default: () => [] },
    price: { type: Number, default: null },
    isExtra: { type: Boolean, default: false },
    bankAccount: { type: String, default: null },
    days: { type: Array, default: () => [] },
});

const money = (value) =>
    new Intl.NumberFormat('pl-PL', { style: 'currency', currency: 'PLN', maximumFractionDigits: 0 }).format(value);

const selected = reactive(new Set());
const toggle = (id) => (selected.has(id) ? selected.delete(id) : selected.add(id));
const count = computed(() => selected.size);
const total = computed(() => (props.price ?? 0) * count.value);
const entriesLabel = (n) => (n === 1 ? 'wejście' : n < 5 ? 'wejścia' : 'wejść');

const chosen = computed(() =>
    props.days.flatMap((day) =>
        day.items.filter((item) => selected.has(item.id)).map((item) => `• ${day.label}, ${item.start_time} ${item.type_name}`),
    ),
);

const changeMonth = (value) => {
    selected.clear();
    router.get(route('client.single-entry.index'), { month: value }, { preserveScroll: false });
};

const sending = ref(false);
const submit = async () => {
    if (count.value === 0) return;
    const ok = await confirmDialog(
        `Zapisać Cię na ${count.value} ${entriesLabel(count.value)} jednorazowe za ${money(total.value)}?\n${chosen.value.join('\n')}\n\nZapłać przelewem albo gotówką najpóźniej na zajęciach.`,
        { confirmText: 'Zapisuję się' },
    );
    if (!ok) return;

    router.post(
        route('client.single-entry.store'),
        { month: props.month.value, occurrence_ids: [...selected] },
        {
            preserveScroll: true,
            onStart: () => (sending.value = true),
            onFinish: () => (sending.value = false),
        },
    );
};
</script>

<template>
    <Head title="Wejście jednorazowe" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Wejście jednorazowe</h2>
        </template>

        <div class="px-4 py-6 pb-32 sm:py-10">
            <div class="mx-auto max-w-2xl space-y-4">
                <div v-if="$page.props.flash?.error" class="rounded-md bg-red-50 p-4 text-sm text-red-800">
                    {{ $page.props.flash.error }}
                </div>

                <section class="rounded-lg bg-white p-5 text-sm text-gray-700 shadow-sm">
                    <p class="text-base font-semibold text-gray-900">
                        {{ money(price) }} za wejście<template v-if="isExtra"> — dodatkowy trening przy Twoim karnecie</template>
                    </p>
                    <p class="mt-2">Zaznacz zajęcia, na które chcesz przyjść — możesz wybrać kilka naraz.</p>
                    <p class="mt-1">Zapłać przelewem albo gotówką <strong>najpóźniej na zajęciach</strong>.</p>
                    <p class="mt-1 text-gray-500">
                        Nie dasz rady przyjść? Zwolnij miejsce w „Moich zajęciach” co najmniej godzinę przed zajęciami —
                        wejście do Ciebie wróci i wybierzesz inny termin w „Wolnych miejscach” do końca miesiąca.
                        Później wejście przepada.
                    </p>

                    <div v-if="monthOptions.length > 1" class="mt-4 flex gap-2">
                        <button
                            v-for="option in monthOptions"
                            :key="option.value"
                            type="button"
                            class="rounded-full px-3 py-1 text-sm font-medium"
                            :class="option.value === month.value ? 'bg-indigo-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200'"
                            @click="changeMonth(option.value)"
                        >
                            {{ option.label }}
                        </button>
                    </div>
                </section>

                <p v-if="days.length === 0" class="rounded-lg bg-white p-5 text-center text-sm text-gray-500 shadow-sm">
                    W tym miesiącu nie ma już zajęć z wolnymi miejscami.
                </p>

                <section v-for="day in days" :key="day.label" class="rounded-lg bg-white shadow-sm">
                    <h3 class="px-5 pt-4 text-sm font-semibold text-gray-700">{{ day.label }}</h3>
                    <ul class="mt-1 divide-y divide-gray-100">
                        <li v-for="item in day.items" :key="item.id">
                            <label
                                class="flex cursor-pointer items-center gap-3 px-5 py-3"
                                :class="selected.has(item.id) ? 'bg-indigo-50' : 'hover:bg-gray-50'"
                            >
                                <input
                                    type="checkbox"
                                    class="h-5 w-5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                                    :checked="selected.has(item.id)"
                                    @change="toggle(item.id)"
                                />
                                <ClassTypeBadge :color="item.type_color" :icon="item.type_icon" />
                                <div class="min-w-0 flex-1">
                                    <div class="font-medium text-gray-900">{{ item.start_time }}–{{ item.end_time }}</div>
                                    <div class="text-sm text-gray-600">
                                        {{ item.type_name }}<template v-if="item.variant"> ({{ item.variant }})</template> ·
                                        <span :class="item.free <= 2 ? 'text-amber-700' : ''">
                                            {{ item.free === 1 ? 'ostatnie miejsce' : `wolne: ${item.free}` }}
                                        </span>
                                    </div>
                                </div>
                            </label>
                        </li>
                    </ul>
                </section>

                <p class="text-center text-sm">
                    <Link :href="route('client.enrollment.create')" class="text-gray-500 underline hover:text-gray-700">‹ Wróć do zapisów</Link>
                </p>
            </div>
        </div>

        <!-- Podsumowanie zawsze pod ręką -->
        <div
            v-if="count > 0"
            class="fixed inset-x-0 bottom-[calc(64px+env(safe-area-inset-bottom))] z-30 border-t border-gray-200 bg-white px-4 py-3 shadow-lg sm:bottom-0"
        >
            <div class="mx-auto flex max-w-2xl items-center justify-between gap-3">
                <div class="text-sm">
                    <div class="text-gray-500">{{ count }} {{ entriesLabel(count) }} × {{ money(price) }}</div>
                    <div class="font-semibold text-gray-900">Razem {{ money(total) }}</div>
                </div>
                <button
                    type="button"
                    class="rounded-md bg-indigo-600 px-5 py-3 text-sm font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                    :disabled="sending"
                    @click="submit"
                >
                    Zapisuję się
                </button>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
