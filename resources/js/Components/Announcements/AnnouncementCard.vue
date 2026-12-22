<script setup>
import { computed } from 'vue';

const props = defineProps({
    announcement: { type: Object, required: true },
    dismissible: { type: Boolean, default: true },
});
defineEmits(['dismiss']);

/** Gotowe tła (spec §27) — dobrane tak, żeby tekst był zawsze czytelny. */
const BACKGROUNDS = {
    zwykle: 'border-2 border-indigo-300 bg-indigo-50 text-indigo-950',
    wazne: 'border-2 border-amber-400 bg-amber-100 text-amber-950',
    dobra: 'border-2 border-emerald-400 bg-emerald-50 text-emerald-950',
    swiateczne: 'bg-gradient-to-br from-rose-600 to-indigo-700 text-white',
    energia: 'bg-gradient-to-br from-pink-600 to-orange-600 text-white',
    elegancko: 'bg-gray-800 text-white',
};

const bgClass = computed(() => BACKGROUNDS[props.announcement.background] ?? BACKGROUNDS.zwykle);

/** Treść podzielona na tekst i linki — bez v-html. */
const parts = computed(() =>
    (props.announcement.body ?? '')
        .split(/(https?:\/\/[^\s]+)/g)
        .filter((p) => p !== '')
        .map((p) => ({ text: p, link: /^https?:\/\//.test(p) })),
);
</script>

<template>
    <section class="relative rounded-xl p-4 shadow-sm sm:p-5" :class="bgClass">
        <button
            v-if="dismissible"
            type="button"
            class="absolute right-2 top-2 z-10 flex h-10 w-10 items-center justify-center rounded-full bg-white/85 text-2xl leading-none text-gray-600 shadow hover:bg-white"
            aria-label="Zamknij komunikat"
            @click="$emit('dismiss')"
        >
            ×
        </button>
        <div class="pr-10 text-xs font-semibold uppercase tracking-wide opacity-80">
            📢 Wiadomość od studia<template v-if="announcement.published_label"> · {{ announcement.published_label }}</template>
        </div>
        <h3 class="mt-2 pr-8 text-xl font-bold leading-snug">{{ announcement.title }}</h3>
        <p v-if="parts.length" class="mt-2 whitespace-pre-line break-words text-[15px] leading-relaxed">
            <template v-for="(part, i) in parts" :key="i">
                <a v-if="part.link" :href="part.text" target="_blank" rel="noopener noreferrer" class="font-medium underline">{{ part.text }}</a>
                <template v-else>{{ part.text }}</template>
            </template>
        </p>
    </section>
</template>
