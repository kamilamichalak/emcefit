<script setup>
// „Masz odliczenie 22 zł” — czeka na odjęcie przy najbliższym zapisie.
import WhyHint from '@/Components/Makeup/WhyHint.vue';

defineProps({ amount: { type: Number, required: true } });
</script>

<template>
    <p class="text-sm text-emerald-800">
        Masz odliczenie {{ amount }} zł — odejmiemy je od ceny karnetu przy najbliższym zapisie.
        <WhyHint>
            To kwota za zajęcia odwołane przez studio, które zamieniłaś na odliczenie (albo nie odrobiłaś ich w terminie).
            Jeśli nie zapiszesz się w ciągu 2 miesięcy, studio zwróci Ci tę kwotę.
        </WhyHint>
    </p>
</template>
