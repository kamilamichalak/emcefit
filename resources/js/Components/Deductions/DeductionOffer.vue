<script setup>
// „albo odliczenie 22 zł” przy zajęciach odwołanych przez studio (od 2027) — klik zamienia odrobienie na odliczenie.
import { router } from '@inertiajs/vue3';
import { confirmDialog } from '@/Utils/dialog';
import WhyHint from '@/Components/Makeup/WhyHint.vue';

const props = defineProps({ offer: { type: Object, required: true } });

const convert = async () => {
    const ok = await confirmDialog(
        `Zamienić to odrobienie na odliczenie ${props.offer.amount} zł? Kwotę odejmiemy od ceny karnetu przy Twoim najbliższym zapisie. Tej zamiany nie można cofnąć.`,
        { confirmText: 'Tak, wolę odliczenie', cancelText: 'Zostaję przy odrobieniu' },
    );
    if (ok) router.post(route('client.deductions.store', props.offer.credit_id), {}, { preserveScroll: true });
};
</script>

<template>
    <div class="text-xs text-gray-700">
        albo
        <button type="button" class="font-semibold text-indigo-700 underline hover:text-indigo-900" @click="convert">
            wolę odliczenie {{ offer.amount }} zł
        </button>
        ·
        <WhyHint>
            Studio odwołało zajęcia i w tym miesiącu masz przez to mniej niż 4 pełne tygodnie zajęć. Możesz odrobić je
            w innym terminie albo wybrać odliczenie — kwotę odejmiemy od ceny karnetu przy najbliższym zapisie. Jeśli nie
            odrobisz zajęć w terminie, zamienimy je na odliczenie automatycznie.
        </WhyHint>
    </div>
</template>
