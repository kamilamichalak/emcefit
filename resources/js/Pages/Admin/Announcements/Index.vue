<script setup>
import AnnouncementCard from '@/Components/Announcements/AnnouncementCard.vue';
import InputError from '@/Components/InputError.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { confirmDialog } from '@/Utils/dialog';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    current: { type: Object, default: null },
    history: { type: Array, default: () => [] },
    backgrounds: { type: Array, default: () => [] },
});

const SWATCHES = {
    zwykle: 'border-2 border-indigo-300 bg-indigo-50 text-indigo-900',
    wazne: 'border-2 border-amber-400 bg-amber-100 text-amber-950',
    dobra: 'border-2 border-emerald-400 bg-emerald-50 text-emerald-950',
    swiateczne: 'bg-gradient-to-br from-rose-600 to-indigo-700 text-white',
    energia: 'bg-gradient-to-br from-pink-600 to-orange-600 text-white',
    elegancko: 'bg-gray-800 text-white',
};

const tab = ref('aktualny');
const reused = ref(false);

const fromCurrent = () => ({
    title: props.current?.title ?? '',
    body: props.current?.body ?? '',
    background: props.current?.background ?? 'zwykle',
    visible_until: props.current?.visible_until ?? '',
});

const form = useForm(fromCurrent());

const resetForm = () => {
    reused.value = false;
    const values = fromCurrent();
    Object.assign(form, values);
    form.defaults(values);
    form.clearErrors();
};

const preview = computed(() => ({
    title: form.title || 'Tytuł komunikatu',
    body: form.body,
    background: form.background,
    published_label: props.current && !reused.value ? props.current.published_label : 'dziś',
}));

const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Warsaw' });

const done = { preserveScroll: true, onSuccess: () => resetForm() };

const publishNew = async () => {
    if (props.current && !(await confirmDialog(
        'Opublikować jako nowy komunikat? Zobaczą go wszystkie klientki (także te, które zamknęły poprzedni), a obecny trafi do historii.',
        { confirmText: 'Opublikuj' },
    ))) return;
    form.post(route('admin.announcements.store'), done);
};

const saveCorrection = () => form.patch(route('admin.announcements.update', props.current.id), done);

const end = async () => {
    if (!(await confirmDialog('Zakończyć komunikat? Zniknie u wszystkich klientek, zostanie w historii.', { confirmText: 'Zakończ', danger: true }))) return;
    router.patch(route('admin.announcements.end', props.current.id), {}, done);
};

const reuse = (item) => {
    Object.assign(form, { title: item.title, body: item.body ?? '', background: item.background, visible_until: '' });
    form.clearErrors();
    reused.value = true;
    tab.value = 'aktualny';
    window.scrollTo({ top: 0, behavior: 'smooth' });
};

const opened = ref(null);
const stateClass = { teraz: 'text-green-700 font-medium', zakończony: 'text-gray-500', 'minął termin': 'text-gray-500' };
</script>

<template>
    <Head title="Komunikaty" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Komunikaty dla klientek</h2>
        </template>

        <div class="py-6 sm:py-10">
            <div class="mx-auto max-w-5xl space-y-5 px-4 sm:px-6 lg:px-8">
                <div v-if="$page.props.flash?.success" class="rounded-md bg-green-50 p-4 text-sm text-green-800">
                    {{ $page.props.flash.success }}
                </div>

                <div class="flex gap-6 border-b border-gray-200 text-sm">
                    <button
                        v-for="t in [['aktualny', 'Aktualny'], ['historia', 'Historia']]"
                        :key="t[0]"
                        type="button"
                        class="-mb-px border-b-2 pb-2"
                        :class="tab === t[0] ? 'border-indigo-500 font-medium text-indigo-700' : 'border-transparent text-gray-500 hover:text-gray-700'"
                        @click="tab = t[0]"
                    >
                        {{ t[1] }}
                    </button>
                </div>

                <!-- AKTUALNY -->
                <template v-if="tab === 'aktualny'">
                    <p class="text-sm text-gray-500">
                        Komunikat pokazuje się <strong>wszystkim klientkom</strong> na górze strony Start po zalogowaniu.
                        Klientka może go zamknąć krzyżykiem. Nie wysyłamy maili.
                    </p>

                    <div class="grid gap-6 lg:grid-cols-5">
                        <div class="space-y-4 rounded-xl bg-white p-5 shadow-sm lg:col-span-3">
                            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                                <span v-if="current && !reused" class="rounded-full bg-green-100 px-3 py-1 text-xs font-semibold text-green-800">
                                    ● Widoczny od {{ current.published_at }}<template v-if="current.visible_until"> · do {{ current.visible_until }}</template>
                                </span>
                                <span v-else-if="reused" class="rounded-full bg-indigo-100 px-3 py-1 text-xs font-semibold text-indigo-800">
                                    Wklejone z historii — opublikuj jako nowy
                                </span>
                                <span v-else class="rounded-full bg-gray-100 px-3 py-1 text-xs font-semibold text-gray-600">Brak komunikatu — klientki nic nie widzą</span>
                                <span v-if="current && !reused" class="text-gray-500">zamknęło krzyżykiem: {{ current.dismissed_count }}</span>
                            </div>

                            <div>
                                <label for="a-title" class="block text-sm font-medium text-gray-700">Tytuł (krótko, duża czcionka)</label>
                                <input id="a-title" v-model="form.title" maxlength="120" class="mt-1 w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="np. Dziś HIIT 17:55 odwołany" />
                                <InputError :message="form.errors.title" class="mt-1" />
                            </div>

                            <div>
                                <label for="a-body" class="block text-sm font-medium text-gray-700">Treść (opcjonalnie)</label>
                                <textarea id="a-body" v-model="form.body" rows="4" maxlength="2000" class="mt-1 w-full rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                                <p class="mt-1 text-xs text-gray-500">Emotki działają. Wklejony link (https://…) będzie klikalny.</p>
                                <InputError :message="form.errors.body" class="mt-1" />
                            </div>

                            <div>
                                <span class="block text-sm font-medium text-gray-700">Tło</span>
                                <div class="mt-2 flex flex-wrap gap-3">
                                    <button
                                        v-for="bg in backgrounds"
                                        :key="bg.key"
                                        type="button"
                                        class="text-center"
                                        :aria-pressed="form.background === bg.key"
                                        @click="form.background = bg.key"
                                    >
                                        <span
                                            class="flex h-12 w-20 items-center justify-center rounded-lg text-xs font-semibold"
                                            :class="[SWATCHES[bg.key], form.background === bg.key ? 'ring-4 ring-indigo-500 ring-offset-2' : '']"
                                        >Aa</span>
                                        <span class="mt-1 block text-xs text-gray-600">{{ bg.label }}</span>
                                    </button>
                                </div>
                                <InputError :message="form.errors.background" class="mt-1" />
                            </div>

                            <div>
                                <label for="a-until" class="block text-sm font-medium text-gray-700">Pokazuj do (opcjonalnie)</label>
                                <div class="mt-1 flex items-center gap-3">
                                    <input id="a-until" v-model="form.visible_until" type="date" :min="today" class="rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                                    <button v-if="form.visible_until" type="button" class="text-xs text-gray-500 underline" @click="form.visible_until = ''">wyczyść</button>
                                    <span class="text-xs text-gray-500">puste = do zakończenia</span>
                                </div>
                                <InputError :message="form.errors.visible_until" class="mt-1" />
                            </div>

                            <div class="grid gap-3 pt-2 sm:grid-cols-3">
                                <div v-if="current && !reused">
                                    <button type="button" :disabled="form.processing" class="w-full rounded-md bg-gray-800 py-2.5 text-sm font-semibold text-white hover:bg-gray-700 disabled:opacity-50" @click="saveCorrection">Zapisz poprawkę</button>
                                    <p class="mt-1 text-xs text-gray-500">np. literówka — nie pokaże się ponownie tym, które zamknęły</p>
                                </div>
                                <div>
                                    <button type="button" :disabled="form.processing" class="w-full rounded-md bg-indigo-600 py-2.5 text-sm font-semibold text-white hover:bg-indigo-500 disabled:opacity-50" @click="publishNew">
                                        {{ current ? 'Opublikuj jako nowy' : 'Opublikuj' }}
                                    </button>
                                    <p class="mt-1 text-xs text-gray-500">nowa informacja — zobaczą wszystkie<template v-if="current">, obecny trafi do historii</template></p>
                                </div>
                                <div v-if="current && !reused">
                                    <button type="button" class="w-full rounded-md border border-red-300 py-2.5 text-sm font-semibold text-red-700 hover:bg-red-50" @click="end">Zakończ</button>
                                    <p class="mt-1 text-xs text-gray-500">zniknie u wszystkich, zostanie w historii</p>
                                </div>
                                <div v-if="reused">
                                    <button type="button" class="w-full rounded-md border border-gray-300 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50" @click="resetForm">Anuluj</button>
                                </div>
                            </div>
                        </div>

                        <div class="lg:col-span-2">
                            <div class="text-sm font-medium text-gray-700">Podgląd — tak to widzi klientka</div>
                            <div class="mt-2 max-w-sm rounded-2xl bg-gray-100 p-3">
                                <AnnouncementCard :announcement="preview" :dismissible="true" @dismiss="() => {}" />
                            </div>
                        </div>
                    </div>
                </template>

                <!-- HISTORIA -->
                <template v-else>
                    <div v-if="!history.length" class="rounded-xl bg-white p-6 text-center text-sm text-gray-500 shadow-sm">Jeszcze nie było żadnego komunikatu.</div>
                    <div v-else class="overflow-x-auto rounded-xl bg-white shadow-sm">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                                <tr>
                                    <th class="px-4 py-3">Opublikowany</th>
                                    <th class="px-4 py-3">Tło</th>
                                    <th class="px-4 py-3">Treść</th>
                                    <th class="px-4 py-3">Widoczny</th>
                                    <th class="px-4 py-3"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <template v-for="item in history" :key="item.id">
                                    <tr>
                                        <td class="whitespace-nowrap px-4 py-3">{{ item.published_at }}</td>
                                        <td class="px-4 py-3"><span class="block h-6 w-10 rounded" :class="SWATCHES[item.background]" /></td>
                                        <td class="px-4 py-3">
                                            <div class="font-medium text-gray-900">{{ item.title }}</div>
                                            <div v-if="item.body" class="line-clamp-1 text-gray-500">{{ item.body }}</div>
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 text-gray-600">
                                            {{ item.shown_until }}<br />
                                            <span :class="stateClass[item.state]">{{ item.state }}</span> · zamknęło: {{ item.dismissed_count }}
                                        </td>
                                        <td class="whitespace-nowrap px-4 py-3 text-indigo-700">
                                            <button type="button" class="underline" @click="opened = opened === item.id ? null : item.id">{{ opened === item.id ? 'Zwiń' : 'Otwórz' }}</button>
                                            <template v-if="item.state !== 'teraz'"> · <button type="button" class="underline" @click="reuse(item)">Użyj ponownie</button></template>
                                        </td>
                                    </tr>
                                    <tr v-if="opened === item.id">
                                        <td colspan="5" class="bg-gray-50 px-4 py-4">
                                            <div class="max-w-sm"><AnnouncementCard :announcement="item" :dismissible="false" /></div>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                    <p class="text-xs text-gray-500">„Użyj ponownie” wkleja tytuł, treść i tło do nowego komunikatu — można poprawić i opublikować.</p>
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
