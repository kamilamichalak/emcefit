<script setup>
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    client: { type: Object, required: true },
    needsEmail: { type: Boolean, default: false },
    regulaminHtml: { type: String, required: true },
    submitUrl: { type: String, required: true },
});

const form = useForm({
    email: '',
    password: '',
    password_confirmation: '',
    terms_accepted: false,
    health_declaration: false,
});

const showPassword = ref(false);

const submit = () =>
    form
        .transform((data) => {
            if (!props.needsEmail) {
                const { email, ...rest } = data;
                return rest;
            }
            return data;
        })
        .post(props.submitUrl);
</script>

<template>
    <Head title="Aktywacja konta" />

    <div class="min-h-screen bg-gray-100 py-10">
        <div class="mx-auto max-w-3xl px-4">
            <div class="mb-6 flex flex-col items-center">
                <ApplicationLogo class="text-4xl text-gray-700" />
                <h1 class="mt-4 text-xl font-semibold text-gray-800">Aktywacja konta</h1>
                <p class="mt-1 text-sm text-gray-600">
                    {{ client.name }}<template v-if="client.email"> · {{ client.email }}</template>
                </p>
                <p v-if="needsEmail" class="mt-3 max-w-md text-center text-sm text-gray-700">
                    Ostatni krok: zaznacz dwa pola pod regulaminem, wpisz swój adres e-mail i ustaw
                    hasło. Potem logujesz się tym adresem i tym hasłem.
                </p>
                <p v-else class="mt-3 max-w-md text-center text-sm text-gray-700">
                    Ostatni krok: zaznacz dwa pola pod regulaminem i ustaw hasło. Potem logujesz się
                    adresem <strong>{{ client.email }}</strong> i tym hasłem.
                </p>
            </div>

            <form
                @submit.prevent="submit"
                class="space-y-6 rounded-lg bg-white p-6 shadow-sm"
            >
                <div>
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">
                        Regulamin zajęć
                    </h2>
                    <div
                        class="regulamin mt-2 max-h-96 overflow-y-auto rounded-md border border-gray-200 bg-gray-50 p-4 text-sm text-gray-700"
                        v-html="regulaminHtml"
                    />
                </div>

                <div class="space-y-3 border-t border-gray-100 pt-4">
                    <label class="flex items-start gap-3">
                        <input
                            type="checkbox"
                            v-model="form.terms_accepted"
                            class="mt-1 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <span class="text-sm text-gray-700">
                            Zapoznałam się z regulaminem i akceptuję jego treść.
                        </span>
                    </label>
                    <InputError :message="form.errors.terms_accepted" />

                    <label class="flex items-start gap-3">
                        <input
                            type="checkbox"
                            v-model="form.health_declaration"
                            class="mt-1 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <span class="text-sm text-gray-700">
                            Oświadczam, że nie posiadam przeciwwskazań zdrowotnych do udziału
                            w zajęciach i biorę w nich udział na własną odpowiedzialność.
                        </span>
                    </label>
                    <InputError :message="form.errors.health_declaration" />
                </div>

                <div v-if="needsEmail" class="border-t border-gray-100 pt-4">
                    <InputLabel for="email" value="Twój adres e-mail" />
                    <TextInput
                        id="email"
                        v-model="form.email"
                        type="email"
                        class="mt-1 block w-full"
                        autocomplete="email"
                        inputmode="email"
                        required
                    />
                    <p class="mt-1 text-xs text-gray-500">
                        Tym adresem będziesz się logować. Na niego przyjdzie też link, gdy zapomnisz
                        hasła.
                    </p>
                    <InputError class="mt-1" :message="form.errors.email" />
                </div>

                <div class="grid gap-6 border-t border-gray-100 pt-4 sm:grid-cols-2">
                    <div>
                        <InputLabel for="password" value="Ustaw hasło" />
                        <TextInput
                            id="password"
                            v-model="form.password"
                            :type="showPassword ? 'text' : 'password'"
                            class="mt-1 block w-full"
                            autocomplete="new-password"
                        />
                        <p class="mt-1 text-xs text-gray-500">Co najmniej 8 znaków.</p>
                        <InputError class="mt-1" :message="form.errors.password" />
                    </div>
                    <div>
                        <InputLabel for="password_confirmation" value="Powtórz hasło" />
                        <TextInput
                            id="password_confirmation"
                            v-model="form.password_confirmation"
                            :type="showPassword ? 'text' : 'password'"
                            class="mt-1 block w-full"
                            autocomplete="new-password"
                        />
                    </div>
                </div>

                <label class="-mt-2 flex items-center gap-2 text-sm text-gray-600">
                    <input
                        v-model="showPassword"
                        type="checkbox"
                        class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
                    />
                    Pokaż hasło
                </label>

                <PrimaryButton class="w-full justify-center py-3" :disabled="form.processing">
                    Aktywuj konto
                </PrimaryButton>

                <p class="text-center text-sm text-gray-500">
                    Coś nie działa?
                    <Link :href="route('help.create')" class="underline">Napisz do nas</Link>
                </p>
            </form>
        </div>
    </div>
</template>

<style scoped>
.regulamin :deep(h1) {
    font-size: 1rem;
    font-weight: 700;
    margin: 0 0 0.5rem;
}
.regulamin :deep(h2) {
    font-size: 0.9rem;
    font-weight: 700;
    margin: 1rem 0 0.35rem;
    color: #374151;
}
.regulamin :deep(h3) {
    font-size: 0.85rem;
    font-weight: 600;
    margin: 0.75rem 0 0.25rem;
    color: #4b5563;
}
.regulamin :deep(p) {
    margin: 0 0 0.5rem;
}
.regulamin :deep(em) {
    color: #6b7280;
}
</style>
