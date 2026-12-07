<script setup>
// „N odrobień czeka na zaksięgowanie wpłaty” + wyjaśnienie.
import { computed } from 'vue';
import WhyHint from './WhyHint.vue';

const props = defineProps({ count: { type: Number, required: true } });

const text = computed(() => {
    const n = props.count;
    if (n === 1) return '1 odrobienie czeka na zaksięgowanie wpłaty.';
    const few = n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 10 || n % 100 >= 20);
    return `${n} ${few ? 'odrobienia czekają' : 'odrobień czeka'} na zaksięgowanie wpłaty.`;
});
</script>

<template>
    <p class="text-sm text-amber-800">
        {{ text }}
        <WhyHint>
            Zwolniłaś zajęcia, zanim studio zaksięgowało Twoją wpłatę za karnet. Odrobienie zacznie działać samo, gdy wpłata
            zostanie zaksięgowana. Wpłaciłaś, a nadal czeka? Napisz przez „Pomoc”.
        </WhyHint>
    </p>
</template>
