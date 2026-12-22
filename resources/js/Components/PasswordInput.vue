<script setup>
import { onMounted, ref } from 'vue';

/** Pole hasła z ikonką „oko” — pokaż / ukryj (prośba Mai 21.12). Klasy (np. mt-1 w-full) trafiają na opakowanie. */
defineOptions({ inheritAttrs: false });

const model = defineModel({ type: String, required: true });
const visible = ref(false);
const input = ref(null);

onMounted(() => {
    if (input.value.hasAttribute('autofocus')) input.value.focus();
});

defineExpose({ focus: () => input.value.focus() });
</script>

<template>
    <div class="relative" :class="$attrs.class">
        <input
            v-bind="{ ...$attrs, class: undefined }"
            ref="input"
            v-model="model"
            :type="visible ? 'text' : 'password'"
            class="block w-full rounded-md border-gray-300 pr-12 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
        />
        <button
            type="button"
            class="absolute inset-y-0 right-0 flex w-12 items-center justify-center text-gray-500 hover:text-gray-800"
            :aria-label="visible ? 'Ukryj hasło' : 'Pokaż hasło'"
            :title="visible ? 'Ukryj hasło' : 'Pokaż hasło'"
            @click="visible = !visible"
        >
            <svg v-if="!visible" class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.04 12.32a1 1 0 0 1 0-.64C3.42 7.51 7.36 4.5 12 4.5c4.64 0 8.57 3.01 9.96 7.18.07.2.07.43 0 .64C20.58 16.49 16.64 19.5 12 19.5c-4.64 0-8.57-3.01-9.96-7.18Z" />
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z" />
            </svg>
            <svg v-else class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M3.98 8.22A10.48 10.48 0 0 0 1.93 12c1.3 4.34 5.31 7.5 10.07 7.5.99 0 1.95-.14 2.86-.4M6.23 6.23A10.45 10.45 0 0 1 12 4.5c4.76 0 8.77 3.16 10.07 7.5a10.52 10.52 0 0 1-4.29 5.77M6.23 6.23 3 3m3.23 3.23 3.65 3.65m7.89 7.89L21 21m-3.23-3.23-3.65-3.65m0 0a3 3 0 1 0-4.24-4.24m4.24 4.24L9.88 9.88" />
            </svg>
        </button>
    </div>
</template>
