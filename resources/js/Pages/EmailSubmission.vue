<script setup>
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Checkbox from '@/Components/Checkbox.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

defineProps({
    hasAccount: { type: Boolean, default: false },
});

const page = usePage();
// formularz schowany — większość osób ma już konto i powinna się po prostu zalogować
const showForm = ref(false);
const thanks = computed(() => page.props.flash?.success);
const showThanks = ref(Boolean(thanks.value));
watch(thanks, (value) => (showThanks.value = Boolean(value)));

const form = useForm({
    full_name: '',
    email: '',
    consent: false,
});

const submit = () =>
    form.post(route('email-submission.store'), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            showForm.value = false;
        },
    });
</script>

<template>
    <Head title="Logowanie do zapisów" />

    <div class="min-h-screen bg-gray-100 py-10">
        <div class="mx-auto max-w-md space-y-4 px-4">
            <div class="flex flex-col items-center text-center">
                <ApplicationLogo class="text-4xl text-gray-700" />
            </div>

            <div v-if="hasAccount" class="rounded-lg bg-amber-50 p-4 text-sm text-amber-900">
                Ten adres e-mail ma już konto w systemie zapisów — wystarczy się zalogować.
                Jeśli nie pamiętasz hasła, kliknij „Nie pamiętasz hasła?”.
            </div>

            <div class="space-y-4 rounded-lg bg-white p-6 text-center shadow-sm">
                <h1 class="text-xl font-semibold text-gray-800">Masz już konto?</h1>
                <p class="text-sm text-gray-600">
                    Zapisy na zajęcia, zwalnianie miejsc i odrabianie znajdziesz po zalogowaniu.
                </p>
                <Link
                    :href="route('login')"
                    class="inline-flex w-full items-center justify-center rounded-md bg-gray-800 px-4 py-3 text-sm font-semibold text-white hover:bg-gray-700"
                >
                    Zaloguj się
                </Link>
                <div class="flex flex-wrap justify-center gap-x-4 gap-y-1 text-sm">
                    <Link :href="route('password.request')" class="text-gray-600 underline hover:text-gray-900">Nie pamiętasz hasła?</Link>
                    <Link :href="route('help.create')" class="text-gray-600 underline hover:text-gray-900">Coś nie działa? Napisz do nas</Link>
                </div>
            </div>

            <div v-if="showThanks" class="space-y-2 rounded-lg bg-white p-6 text-center shadow-sm">
                <p class="text-lg font-medium text-gray-800">{{ thanks }}</p>
                <p class="text-sm text-gray-600">
                    Zaproszenie do systemu zapisów przyjdzie na podany adres — sprawdź też folder Spam.
                    Jeśli nie dotrze w ciągu dnia, napisz do nas przez „Coś nie działa?”.
                </p>
            </div>

            <div v-else class="rounded-lg bg-white shadow-sm">
                <button
                    type="button"
                    class="w-full px-6 py-4 text-left text-sm text-gray-700"
                    :aria-expanded="showForm"
                    @click="showForm = !showForm"
                >
                    <span class="font-medium">Nie masz jeszcze konta?</span>
                    <span class="text-gray-500"> Podaj swój e-mail, a wyślemy Ci zaproszenie.</span>
                    <span class="float-right text-gray-400">{{ showForm ? '▲' : '▼' }}</span>
                </button>

                <form v-if="showForm" @submit.prevent="submit" class="space-y-5 border-t border-gray-100 p-6">
                    <div>
                        <InputLabel for="full_name" value="Imię i nazwisko" />
                        <TextInput
                            id="full_name"
                            v-model="form.full_name"
                            type="text"
                            class="mt-1 block w-full"
                            autocomplete="name"
                        />
                        <InputError class="mt-1" :message="form.errors.full_name" />
                    </div>

                    <div>
                        <InputLabel for="email" value="Adres e-mail" />
                        <TextInput
                            id="email"
                            v-model="form.email"
                            type="email"
                            class="mt-1 block w-full"
                            autocomplete="email"
                        />
                        <InputError class="mt-1" :message="form.errors.email" />
                    </div>

                    <div>
                        <label class="flex items-start gap-2">
                            <Checkbox v-model:checked="form.consent" class="mt-0.5" />
                            <span class="text-sm text-gray-600">
                                Wyrażam zgodę na przetwarzanie moich danych (imię, nazwisko, adres e-mail)
                                przez Studio eMCeFit w celu założenia konta w systemie zapisów na zajęcia
                                i kontaktu w sprawie zajęć. Zgodę mogę w każdej chwili wycofać.
                            </span>
                        </label>
                        <InputError class="mt-1" :message="form.errors.consent" />
                    </div>

                    <PrimaryButton class="w-full justify-center" :disabled="form.processing">
                        Wyślij
                    </PrimaryButton>
                </form>
            </div>
        </div>
    </div>
</template>
