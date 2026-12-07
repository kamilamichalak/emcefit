<script setup>
// Przy zajęciach z karnetu czekającego na wpłatę.
import WhyHint from './WhyHint.vue';
</script>

<template>
    <div class="text-xs text-amber-700">
        oczekuje na płatność ·
        <WhyHint>
            Studio nie zaksięgowało jeszcze Twojej wpłaty za karnet. Jeśli nie możesz przyjść, i tak zwolnij miejsce
            (co najmniej godzinę przed) — dostaniesz odrobienie, które zacznie działać po zaksięgowaniu wpłaty.
        </WhyHint>
    </div>
</template>
