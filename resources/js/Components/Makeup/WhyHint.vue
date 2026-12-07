<script setup>
// Krótkie wyjaśnienie schowane pod linkiem („Dlaczego?”) — żeby nie zaśmiecać ekranu.
import { ref } from 'vue';

defineProps({ label: { type: String, default: 'Dlaczego?' } });

const open = ref(false);
</script>

<template>
    <span class="text-xs">
        <button
            type="button"
            class="text-indigo-700 underline hover:text-indigo-900"
            :aria-expanded="open"
            @click.stop.prevent="open = !open"
        >
            {{ open ? 'Schowaj' : label }}
        </button>
        <span v-if="open" class="mt-1 block rounded-md bg-gray-50 p-2 text-left font-normal text-gray-700">
            <slot />
        </span>
    </span>
</template>
