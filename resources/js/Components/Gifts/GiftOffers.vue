<script setup>
import ClassTypeBadge from '@/Components/ClassTypeBadge.vue';
import { confirmDialog } from '@/Utils/dialog';
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';

/** Wejścia prezentowe od studia (spec §28) — widoczne tylko, gdy klientka może coś wziąć. */
defineProps({ gifts: { type: Array, default: () => [] } });

const busy = ref(null);

const take = async (gift) => {
    const ok = await confirmDialog(
        `Wziąć prezent: ${gift.type_name}, ${gift.date.toLowerCase()}, ${gift.start_time}? Wejście jest darmowe. Prezent możesz wziąć raz w miesiącu.`,
        { confirmText: 'Biorę 🎁', cancelText: 'Nie teraz' },
    );
    if (!ok) return;
    busy.value = gift.id;
    router.post(route('client.gifts.store', gift.id), {}, { preserveScroll: true, onFinish: () => (busy.value = null) });
};

const left = (n) => (n === 1 ? 'zostało 1 wejście' : n < 5 ? `zostały ${n} wejścia` : `zostało ${n} wejść`);
</script>

<template>
    <section v-if="gifts.length" class="rounded-xl border-2 border-pink-300 bg-pink-50 p-4 shadow-sm sm:p-5">
        <h3 class="text-lg font-bold text-pink-900">🎁 Prezent od studia</h3>
        <p class="mt-1 text-sm text-pink-900/80">Darmowe wejście na wybrane zajęcia — kto pierwszy, ten lepszy. Jeden prezent w miesiącu.</p>
        <ul class="mt-3 divide-y divide-pink-200">
            <li v-for="gift in gifts" :key="gift.id" class="flex items-center gap-3 py-3">
                <ClassTypeBadge :color="gift.type_color" :icon="gift.type_icon" />
                <div class="min-w-0 flex-1">
                    <div class="font-medium text-gray-900">{{ gift.is_today ? 'Dziś' : gift.date }}, {{ gift.start_time }}</div>
                    <div class="text-sm text-gray-700">{{ gift.type_name }}<template v-if="gift.variant"> · {{ gift.variant }}</template></div>
                    <div class="text-xs font-semibold text-pink-700">{{ left(gift.available) }}</div>
                </div>
                <button
                    type="button"
                    :disabled="busy === gift.id"
                    class="shrink-0 rounded-lg bg-pink-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-pink-500 disabled:opacity-50"
                    @click="take(gift)"
                >
                    Biorę
                </button>
            </li>
        </ul>
    </section>
</template>
