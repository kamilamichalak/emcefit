<script setup>
import { confirmDialog, promptDialog } from '@/Utils/dialog';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ClassTypeBadge from '@/Components/ClassTypeBadge.vue';
import { readableTextColor } from '@/Utils/color';
import { iconComponent } from '@/Utils/classTypeIcons';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import Modal from '@/Components/Modal.vue';

const props = defineProps({
    month: { type: Object, required: true },
    occurrences: { type: Array, default: () => [] },
    generated: { type: Boolean, default: false },
    hasEnrollments: { type: Boolean, default: false },
    patternCount: { type: Number, default: 0 },
    enrollmentOpen: { type: Boolean, default: false },
    notification: { type: Object, default: () => ({ sent_at: null, sent_count: null, recipients: 0 }) },
    monthEnded: { type: Boolean, default: false },
    variants: { type: Array, default: () => [] },
    variantsMissing: { type: Object, default: () => ({ missing: 0, total: 0, type_names: [], from: '' }) },
});

// ── Warianty zajęć (np. TBC: „Duże piłki”) — nieobowiązkowe, ustawiane na konkretny dzień ──
const NEW_VARIANT = '__new';

// nowy wariant w bibliotece; zwraca jego id po odświeżeniu listy
const addVariant = () =>
    new Promise(async (resolve) => {
        const name = (await promptDialog('Nazwa nowego wariantu (np. „Duże piłki”):', { confirmText: 'Dodaj', required: true }))?.trim();
        if (!name) return resolve(null);
        router.post(route('admin.class-variants.store'), { name }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => resolve(props.variants.find((v) => v.name.toLowerCase() === name.toLowerCase())?.id ?? null),
            onError: () => resolve(null),
        });
    });

const assignVariant = async (item, value) => {
    let id = value === '' ? null : value;
    if (id === NEW_VARIANT) {
        id = await addVariant();
        if (id === null) return;
    }
    router.patch(route('admin.schedule.occurrences.variant', item.id), { class_variant_id: id }, { preserveScroll: true, preserveState: true });
};

// zachęta nad kalendarzem — można schować (pamiętane w przeglądarce, osobno dla miesiąca)
const bannerKey = computed(() => `variants-banner-hidden-${props.month.value}`);
const bannerHidden = ref(typeof localStorage !== 'undefined' && localStorage.getItem(`variants-banner-hidden-${props.month.value}`) === '1');
const hideBanner = () => {
    bannerHidden.value = true;
    localStorage.setItem(bannerKey.value, '1');
};

// lista całego miesiąca („Uzupełnij”)
const variantModal = ref(false);
const variantDraft = reactive({});
// od dziś — minione można poprawić w szczegółach dnia
const variantRows = computed(() => props.occurrences.filter((o) => o.has_variants && o.date >= props.variantsMissing.from));
const openVariantModal = () => {
    for (const o of variantRows.value) variantDraft[o.id] = o.variant_id ?? '';
    variantModal.value = true;
};
const draftChanged = async (row, value) => {
    if (value !== NEW_VARIANT) return;
    variantDraft[row.id] = row.variant_id ?? '';
    variantModal.value = false; // okno z pytaniem o nazwę musi być na wierzchu
    const id = await addVariant();
    variantModal.value = true;
    if (id !== null) variantDraft[row.id] = id;
};
const saveVariants = () => {
    const items = variantRows.value
        .filter((o) => (variantDraft[o.id] || null) !== (o.variant_id ?? null))
        .map((o) => ({ id: o.id, class_variant_id: variantDraft[o.id] || null }));
    if (!items.length) {
        variantModal.value = false;
        return;
    }
    router.patch(route('admin.schedule.variants'), { items }, { preserveScroll: true, onSuccess: () => (variantModal.value = false) });
};
const rowDate = (o) => {
    const d = new Date(o.date + 'T12:00:00');
    return `${dayNames[(d.getDay() + 6) % 7]} ${d.getDate()}.${String(d.getMonth() + 1).padStart(2, '0')}`;
};

const dayNames = ['Pon', 'Wt', 'Śr', 'Czw', 'Pt', 'Sob', 'Ndz'];

const byDate = computed(() => {
    const map = {};
    for (const o of props.occurrences) {
        (map[o.date] ??= []).push(o);
    }
    return map;
});

// Siatka kalendarza: puste komórki na początek + dni miesiąca.
const cells = computed(() => {
    const [y, m] = props.month.value.split('-').map(Number);
    const first = new Date(y, m - 1, 1);
    const daysInMonth = new Date(y, m, 0).getDate();
    const leading = (first.getDay() + 6) % 7; // pon = 0

    const result = [];
    for (let i = 0; i < leading; i++) result.push(null);
    for (let d = 1; d <= daysInMonth; d++) {
        const date = `${props.month.value}-${String(d).padStart(2, '0')}`;
        result.push({ day: d, date, items: byDate.value[date] ?? [] });
    }
    while (result.length % 7 !== 0) result.push(null);
    return result;
});

const selectedDate = ref(null);
const selectedItems = computed(() =>
    selectedDate.value ? byDate.value[selectedDate.value] ?? [] : [],
);
const expandedId = ref(null);
const toggleRoster = (id) => {
    expandedId.value = expandedId.value === id ? null : id;
};

const reservationBadge = {
    potwierdzona: 'bg-green-100 text-green-800',
    waitlist: 'bg-blue-100 text-blue-800',
    oczekuje_platnosci: 'bg-amber-100 text-amber-800',
    zwolnione: 'bg-red-100 text-red-700',
    odrobiona: 'bg-indigo-100 text-indigo-800',
};

const goToMonth = (value) => {
    selectedDate.value = null;
    expandedId.value = null;
    router.get(route('admin.schedule.index', { month: value }), {}, { preserveScroll: true });
};

const generateForm = useForm({ month: props.month.value, regenerate: false });

const generate = () => {
    generateForm.regenerate = false;
    generateForm.month = props.month.value;
    generateForm.post(route('admin.schedule.generate'), { preserveScroll: true });
};

const regenerate = async () => {
    if (!(await confirmDialog('Uzupełnić harmonogram z aktualnego wzorca? Zajęcia, na które ktoś jest zapisany, oraz odwołane zostaną bez zmian — usuniemy tylko puste zajęcia, których nie ma już we wzorcu, i dodamy brakujące.', { confirmText: 'Zregeneruj' }))) {
        return;
    }
    generateForm.regenerate = true;
    generateForm.month = props.month.value;
    generateForm.post(route('admin.schedule.generate'), { preserveScroll: true });
};

const toggleEnrollment = async () => {
    const opening = !props.enrollmentOpen;
    const q = opening
        ? `Otworzyć zapisy klientów na ${props.month.label}? Klienci będą mogli się zapisywać.`
        : `Zamknąć zapisy klientów na ${props.month.label}?`;
    if (!(await confirmDialog(q, { confirmText: opening ? 'Otwórz zapisy' : 'Zamknij zapisy' }))) return;
    router.patch(
        route('admin.schedule.enrollment'),
        { month: props.month.value, open: opening },
        { preserveScroll: true },
    );
};

const notifyClients = async () => {
    const n = props.notification.recipients;
    if (!(await confirmDialog(`Wysłać mail „Zapisy na ${props.month.label} są otwarte” do ${n} klientek z aktywnym kontem? Można to zrobić tylko raz.`, { confirmText: 'Wyślij' }))) return;
    router.post(route('admin.schedule.enrollment.notify'), { month: props.month.value }, { preserveScroll: true });
};

const cancelOccurrence = async (item) => {
    const reason = await promptDialog(`Powód odwołania zajęć „${item.type_name}” (${selectedDate.value}, ${item.start_time}):`, {
        confirmText: 'Odwołaj zajęcia',
        cancelText: 'Wróć',
        danger: true,
        required: true,
    });
    if (!reason) return;
    // Od 2027: za święto tylko odrobienie, za zwykłe odwołanie — odrobienie albo odliczenie.
    let holiday = false;
    if (item.asks_holiday) {
        holiday = await confirmDialog(
            (item.public_holiday ? 'To dzień ustawowo wolny. ' : '') +
                'Czy to odwołanie z powodu święta?\nŚwięto: dziewczyny dostaną tylko odrobienie.\nZwykłe odwołanie: odrobienie, a gdy zostanie im mniej niż 4 pełne tygodnie — także możliwość odliczenia.',
            { confirmText: 'Tak, święto', cancelText: 'Nie, zwykłe odwołanie' },
        );
    }
    // Mail do zapisanych tylko na wyraźne „tak” — gdy Majka uprzedziła na grupie, nie wysyłamy.
    const notify = await confirmDialog(
        `Powiadomić mailem dziewczyny zapisane na te zajęcia?\nOdrobienie dostaną w obu przypadkach.`,
        { confirmText: 'Tak, wyślij maila', cancelText: 'Nie wysyłaj' },
    );
    router.patch(
        route('admin.schedule.occurrences.cancel', item.id),
        { reason: reason.trim(), notify, holiday },
        { preserveScroll: true },
    );
};

// Wejścia prezentowe (spec §28): Majka wpisuje, ile darmowych wejść daje (0 = wyłącz).
const setGifts = async (item) => {
    const max = item.gift_taken + item.free_seats;
    const value = await promptDialog(
        `Ile wejść prezentowych dajesz na „${item.type_name}” (${selectedDate.value}, ${item.start_time})?\n` +
            `Wolnych miejsc: ${item.free_seats}` + (item.gift_taken ? `, wzięte prezenty: ${item.gift_taken}` : '') + `. Wpisz 0, żeby wyłączyć.\n` +
            `Prezent może wziąć klientka z opłaconym karnetem na ten miesiąc, raz w miesiącu. Chcesz dać znać dziewczynom? Opublikuj komunikat w zakładce „Komunikaty”.`,
        { confirmText: 'Zapisz', cancelText: 'Wróć', value: String(item.gift_total || Math.min(3, max)), required: true },
    );
    if (value === null) return;
    router.patch(route('admin.schedule.occurrences.gifts', item.id), { total: Number(value) }, { preserveScroll: true });
};

const restoreOccurrence = async (item) => {
    if (!(await confirmDialog('Przywrócić te zajęcia jako planowane?', { confirmText: 'Przywróć' }))) return;
    router.patch(route('admin.schedule.occurrences.restore', item.id), {}, { preserveScroll: true });
};
</script>

<template>
    <Head title="Harmonogram" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Harmonogram miesięczny</h2>
        </template>

        <div class="py-6 sm:py-12">
            <div class="px-4 mx-auto max-w-6xl space-y-4 sm:px-6 lg:px-8">
                <div v-if="$page.props.flash?.success" class="rounded-md bg-green-50 p-4 text-sm text-green-800">
                    {{ $page.props.flash.success }}
                </div>
                <div v-if="$page.props.flash?.warning" class="rounded-md bg-amber-50 p-4 text-sm text-amber-800">
                    {{ $page.props.flash.warning }}
                </div>
                <div v-if="$page.props.flash?.error" class="rounded-md bg-red-50 p-4 text-sm text-red-800">
                    {{ $page.props.flash.error }}
                </div>

                <!-- Pasek: miesiąc + generowanie -->
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div class="flex items-center gap-3">
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50"
                            @click="goToMonth(month.prev)"
                        >
                            ‹
                        </button>
                        <span class="w-44 text-center text-sm font-semibold capitalize text-gray-800">
                            {{ month.label }}
                        </span>
                        <button
                            type="button"
                            class="rounded-md border border-gray-300 px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50"
                            @click="goToMonth(month.next)"
                        >
                            ›
                        </button>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            v-if="!generated"
                            type="button"
                            :disabled="generateForm.processing || patternCount === 0"
                            class="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500 disabled:opacity-50"
                            @click="generate"
                        >
                            Wygeneruj harmonogram na <span class="capitalize">{{ month.label }}</span>
                        </button>
                        <template v-else>
                            <span class="text-sm text-gray-500">{{ occurrences.length }} zajęć w tym miesiącu</span>
                            <button
                                v-if="!hasEnrollments"
                                type="button"
                                :disabled="generateForm.processing"
                                class="rounded-md border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50"
                                @click="regenerate"
                            >
                                Regeneruj z wzorca
                            </button>
                        </template>
                    </div>
                </div>

                <p v-if="patternCount === 0" class="rounded-md bg-amber-50 p-3 text-sm text-amber-800">
                    Brak wzorca tygodniowego dla tego miesiąca — ułóż go najpierw w zakładce „Grafik".
                </p>

                <!-- Zapisy klientów na ten miesiąc -->
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-white p-4 text-sm shadow-sm">
                    <div>
                        <span class="font-medium text-gray-700">Zapisy klientów na
                            <span class="capitalize">{{ month.label }}</span>:</span>
                        <span
                            class="ml-1 inline-flex rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="enrollmentOpen ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-600'"
                        >
                            {{ enrollmentOpen ? 'otwarte' : 'zamknięte' }}
                        </span>
                        <p class="mt-0.5 text-xs text-gray-400">
                            {{
                                monthEnded
                                    ? 'Ten miesiąc już się zakończył — zapisów nie można otworzyć.'
                                    : 'Wygenerowanie harmonogramu nie otwiera zapisów — to osobna decyzja.'
                            }}
                        </p>
                    </div>
                    <button
                        v-if="!monthEnded"
                        type="button"
                        class="rounded-md border px-3 py-2 text-sm font-medium"
                        :class="
                            enrollmentOpen
                                ? 'border-gray-300 text-gray-700 hover:bg-gray-50'
                                : 'border-transparent bg-indigo-600 text-white hover:bg-indigo-500'
                        "
                        @click="toggleEnrollment"
                    >
                        {{ enrollmentOpen ? 'Zamknij zapisy' : 'Otwórz zapisy' }}
                    </button>

                    <!-- Powiadomienie klientek — osobna, świadoma decyzja, raz na miesiąc -->
                    <div v-if="enrollmentOpen && !monthEnded" class="w-full border-t border-gray-100 pt-3 text-xs">
                        <span v-if="notification.sent_at" class="text-gray-500">
                            Powiadomienie mailem wysłane {{ notification.sent_at }} do {{ notification.sent_count ?? 0 }} klientek.
                        </span>
                        <template v-else>
                            <button
                                type="button"
                                class="rounded-md border border-indigo-300 px-3 py-1.5 font-medium text-indigo-700 hover:bg-indigo-50 disabled:opacity-50"
                                :disabled="notification.recipients === 0"
                                @click="notifyClients"
                            >
                                Powiadom klientki mailem ({{ notification.recipients }})
                            </button>
                            <span class="ml-2 text-gray-400">
                                {{ notification.recipients === 0 ? 'Żadna klientka nie ma jeszcze aktywnego konta.' : 'Tylko klientki z aktywnym kontem.' }}
                            </span>
                        </template>
                    </div>
                </div>

                <!-- Warianty (np. TBC) — zachęta, nieobowiązkowa -->
                <div
                    v-if="variantsMissing.missing > 0 && !monthEnded && !bannerHidden"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-indigo-50 px-4 py-3 text-sm text-indigo-900"
                >
                    <span>
                        {{ variantsMissing.type_names.join(' / ') }} w {{ variantsMissing.month_locative }}:
                        {{ variantsMissing.missing }} z {{ variantsMissing.total }} nadchodzących zajęć bez wariantu.
                    </span>
                    <span class="flex items-center gap-3">
                        <button type="button" class="rounded-md bg-indigo-600 px-3 py-1.5 font-semibold text-white hover:bg-indigo-500" @click="openVariantModal">Uzupełnij</button>
                        <button type="button" class="text-indigo-400 hover:text-indigo-700" aria-label="Schowaj" @click="hideBanner">✕</button>
                    </span>
                </div>
                <p v-else-if="variantsMissing.total > 0" class="text-right text-xs">
                    <button type="button" class="text-indigo-700 underline" @click="openVariantModal">Warianty {{ variantsMissing.type_names.join(' / ') }}</button>
                </p>

                <!-- Kalendarz -->
                <div class="overflow-hidden rounded-lg bg-white shadow-sm">
                    <div class="grid grid-cols-7 border-b border-gray-100 bg-gray-50 text-center text-xs font-semibold uppercase tracking-wide text-gray-500">
                        <div v-for="name in dayNames" :key="name" class="px-2 py-2">{{ name }}</div>
                    </div>
                    <div class="grid grid-cols-7">
                        <div
                            v-for="(cell, i) in cells"
                            :key="i"
                            class="min-h-[7rem] border-b border-r border-gray-100 p-1.5"
                            :class="[
                                cell ? 'cursor-pointer hover:bg-gray-50' : 'bg-gray-50/50',
                                cell && cell.date === selectedDate ? 'ring-2 ring-inset ring-indigo-400' : '',
                            ]"
                            @click="cell && (selectedDate = cell.date)"
                        >
                            <template v-if="cell">
                                <div class="mb-1 text-xs font-medium text-gray-500">{{ cell.day }}</div>
                                <div class="space-y-1">
                                    <div
                                        v-for="item in cell.items.slice(0, 3)"
                                        :key="item.id"
                                        class="flex items-center gap-1 truncate rounded px-1 py-0.5 text-[11px] leading-tight"
                                        :class="item.status === 'odwolane' ? 'line-through opacity-50 ring-1 ring-inset ring-gray-400 grayscale' : ''"
                                        :style="{
                                            backgroundColor: item.type_color,
                                            color: readableTextColor(item.type_color),
                                        }"
                                    >
                                        <component :is="iconComponent(item.type_icon)" :size="11" :stroke-width="2.5" class="shrink-0" />
                                        <span class="truncate">{{ item.start_time }} {{ item.type_name }}</span>
                                    </div>
                                    <div v-if="cell.items.length > 3" class="text-[11px] text-gray-400">
                                        +{{ cell.items.length - 3 }} więcej
                                    </div>
                                </div>
                            </template>
                        </div>
                    </div>
                </div>

                <!-- Szczegóły dnia -->
                <div v-if="selectedDate" class="overflow-x-auto rounded-lg bg-white p-5 shadow-sm">
                    <h3 class="text-sm font-semibold text-gray-700">Zajęcia — {{ selectedDate }}</h3>
                    <table v-if="selectedItems.length" class="mt-3 min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="text-left text-xs font-medium uppercase tracking-wide text-gray-400">
                            <tr>
                                <th class="py-2 pr-4">Godzina</th>
                                <th class="py-2 pr-4">Zajęcia</th>
                                <th class="py-2 pr-4">Trener</th>
                                <th class="py-2 pr-4">Miejsca</th>
                                <th class="py-2 pr-4">Status</th>
                                <th class="py-2 text-right">Akcja</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <template v-for="item in selectedItems" :key="item.id">
                                <tr :class="item.status === 'odwolane' ? 'opacity-60' : ''">
                                    <td class="py-2 pr-4 text-gray-700" :class="item.status === 'odwolane' ? 'line-through' : ''">
                                        {{ item.start_time }}–{{ item.end_time }}
                                    </td>
                                    <td class="py-2 pr-4">
                                        <span class="inline-flex items-center gap-2">
                                            <ClassTypeBadge :color="item.type_color" :icon="item.type_icon" size="sm" />
                                            {{ item.type_name }}
                                        </span>
                                        <select
                                            v-if="item.has_variants && item.status !== 'odwolane'"
                                            class="mt-1 block rounded-md border-gray-300 py-1 pl-2 pr-8 text-xs"
                                            :value="item.variant_id ?? ''"
                                            @change="assignVariant(item, $event.target.value === '' || $event.target.value === NEW_VARIANT ? $event.target.value : Number($event.target.value))"
                                        >
                                            <option value="">— wariant —</option>
                                            <option v-for="v in variants" :key="v.id" :value="v.id">{{ v.name }}</option>
                                            <option :value="NEW_VARIANT">+ Dodaj nowy…</option>
                                        </select>
                                    </td>
                                    <td class="py-2 pr-4 text-gray-600">{{ item.trainer_name || '—' }}</td>
                                    <td class="py-2 pr-4 text-gray-600">
                                        <button
                                            type="button"
                                            class="font-medium text-indigo-600 hover:text-indigo-800"
                                            @click="toggleRoster(item.id)"
                                        >
                                            {{ item.confirmed_count }}/{{ item.capacity }}
                                        </button>
                                        <span v-if="item.waitlist_count" class="ml-1 text-xs text-blue-700">
                                            +{{ item.waitlist_count }} ocz.
                                        </span>
                                        <div v-if="item.gift_total" class="text-xs font-medium text-pink-700">
                                            🎁 {{ item.gift_taken }}/{{ item.gift_total }} wzięte
                                        </div>
                                    </td>
                                    <td class="py-2 pr-4 text-gray-600">
                                        <template v-if="item.status === 'odwolane'">
                                            <span class="font-medium text-red-700">Odwołane</span>
                                            <span v-if="item.cancellation_reason"> — {{ item.cancellation_reason }}</span>
                                            <span v-if="item.holiday" class="ml-1 rounded bg-gray-100 px-1.5 py-0.5 text-xs text-gray-600">święto</span>
                                        </template>
                                        <span v-else>Planowane</span>
                                    </td>
                                    <td class="py-2 text-right">
                                        <button
                                            v-if="item.status !== 'odwolane' && item.starts_in_future && (item.free_seats > 0 || item.gift_total)"
                                            type="button"
                                            class="mr-3 text-xs font-medium text-pink-700 hover:text-pink-900"
                                            @click="setGifts(item)"
                                        >
                                            🎁 Prezenty
                                        </button>
                                        <button
                                            v-if="item.status !== 'odwolane'"
                                            type="button"
                                            class="text-xs font-medium text-red-600 hover:text-red-800"
                                            @click="cancelOccurrence(item)"
                                        >
                                            Odwołaj
                                        </button>
                                        <button
                                            v-else
                                            type="button"
                                            class="text-xs font-medium text-indigo-600 hover:text-indigo-800"
                                            @click="restoreOccurrence(item)"
                                        >
                                            Przywróć
                                        </button>
                                    </td>
                                </tr>
                                <tr v-if="expandedId === item.id" class="bg-gray-50/60">
                                    <td colspan="6" class="px-3 py-3">
                                        <div class="text-xs font-semibold uppercase tracking-wide text-gray-400">
                                            Zapisani ({{ item.reservations.length }})
                                        </div>
                                        <table v-if="item.reservations.length" class="mt-2 min-w-full text-xs">
                                            <thead class="text-left text-gray-400">
                                                <tr>
                                                    <th class="py-1 pr-4">Klient</th>
                                                    <th class="py-1 pr-4">Status</th>
                                                    <th class="py-1 pr-4">Zgłoszenie</th>
                                                    <th class="py-1 pr-4">Potwierdzenie</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <tr v-for="(res, i) in item.reservations" :key="i" class="border-t border-gray-100">
                                                    <td class="py-1 pr-4">
                                                        <Link
                                                            :href="route('admin.clients.show', res.client_id)"
                                                            class="text-indigo-600 hover:text-indigo-900"
                                                        >
                                                            {{ res.client_name }}
                                                        </Link>
                                                        <span
                                                            v-if="res.kind_label"
                                                            class="ml-1 rounded bg-indigo-50 px-1.5 py-0.5 text-[11px] text-indigo-700"
                                                        >
                                                            {{ res.kind_label }}
                                                        </span>
                                                    </td>
                                                    <td class="py-1 pr-4">
                                                        <span
                                                            class="inline-flex rounded-full px-2 py-0.5 font-medium"
                                                            :class="reservationBadge[res.status] ?? 'bg-gray-100 text-gray-600'"
                                                        >
                                                            {{ res.status_label }}
                                                        </span>
                                                    </td>
                                                    <td class="py-1 pr-4 text-gray-500">{{ res.reported_at || '—' }}</td>
                                                    <td class="py-1 pr-4 text-gray-500">{{ res.confirmed_at || '—' }}</td>
                                                </tr>
                                            </tbody>
                                        </table>
                                        <p v-else class="mt-1 text-xs text-gray-400">Nikt jeszcze się nie zapisał.</p>
                                        <p v-if="item.waitlist_count" class="mt-2 text-xs text-blue-700">
                                            Lista oczekujących ({{ item.waitlist_count }}) — kolejność wg daty potwierdzenia
                                            (kto pierwszy zapłacił).
                                        </p>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p v-else class="mt-2 text-sm text-gray-400">Brak zajęć tego dnia.</p>
                </div>
            </div>
        </div>
        <Modal :show="variantModal" max-width="lg" @close="variantModal = false">
            <div class="p-6">
                <h3 class="text-lg font-semibold text-gray-900">
                    Warianty {{ variantsMissing.type_names.join(' / ') }} — <span class="capitalize">{{ month.label }}</span>
                </h3>
                <p class="mt-1 text-xs text-gray-500">Nieobowiązkowe. Dziewczyny zobaczą wariant przy zajęciach w aplikacji.</p>
                <div class="mt-4 max-h-[60vh] divide-y divide-gray-100 overflow-y-auto">
                    <div v-for="row in variantRows" :key="row.id" class="flex items-center justify-between gap-3 py-1.5 text-sm">
                        <span class="text-gray-700" :class="row.status === 'odwolane' ? 'text-gray-400 line-through' : ''">
                            <span class="inline-block w-20 whitespace-nowrap">{{ rowDate(row) }}</span> {{ row.start_time }} {{ row.type_name }}
                        </span>
                        <span v-if="row.status === 'odwolane'" class="text-xs text-gray-400">odwołane</span>
                        <select
                            v-else
                            v-model="variantDraft[row.id]"
                            class="rounded-md border-gray-300 py-1 pl-2 pr-8 text-sm"
                            @change="draftChanged(row, variantDraft[row.id])"
                        >
                            <option value="">— wybierz —</option>
                            <option v-for="v in variants" :key="v.id" :value="v.id">{{ v.name }}</option>
                            <option :value="NEW_VARIANT">+ Dodaj nowy…</option>
                        </select>
                    </div>
                </div>
                <div class="mt-5 flex justify-end gap-2">
                    <button type="button" class="rounded-md border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50" @click="variantModal = false">Anuluj</button>
                    <button type="button" class="rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500" @click="saveVariants">Zapisz</button>
                </div>
            </div>
        </Modal>
    </AuthenticatedLayout>
</template>
