<script setup>
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Checkbox from '@/Components/Checkbox.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';

// result: null (formularz) | 'created' | 'existing' | 'manual'
defineProps({
    result: { type: String, default: null },
});

const form = useForm({
    full_name: '',
    email: '',
    phone: '',
    consent: false,
    website: '', // pułapka na boty — pole ukryte
});

const submit = () => form.post(route('join.store'), { preserveScroll: true, onSuccess: () => form.reset() });
</script>

<template>
    <Head title="Dołącz do Studia eMCeFit" />

    <div class="min-h-screen bg-gray-100 py-10">
        <div class="mx-auto max-w-md space-y-4 px-4">
            <div class="flex flex-col items-center text-center">
                <ApplicationLogo class="text-4xl text-gray-700" />
            </div>

            <div v-if="result === 'created'" class="space-y-3 rounded-lg bg-white p-6 text-center shadow-sm">
                <h1 class="text-xl font-semibold text-gray-800">Sprawdź skrzynkę ✉️</h1>
                <p class="text-sm text-gray-600">
                    Wysłałyśmy Ci maila z linkiem „Aktywuj konto”. Kliknij go, ustaw hasło i wybierz zajęcia.
                    Nie widzisz maila? Zajrzyj do folderu Spam lub „Oferty”.
                </p>
                <p class="text-sm text-gray-600">
                    Mail nie dotarł w ciągu godziny?
                    <Link :href="route('help.create')" class="underline">Napisz do nas</Link>.
                </p>
            </div>

            <div v-else-if="result === 'existing'" class="space-y-4 rounded-lg bg-white p-6 text-center shadow-sm">
                <h1 class="text-xl font-semibold text-gray-800">Masz już u nas konto</h1>
                <p class="text-sm text-gray-600">Ten adres e-mail jest już w systemie zapisów — wystarczy się zalogować.</p>
                <Link
                    :href="route('login')"
                    class="inline-flex w-full items-center justify-center rounded-md bg-gray-800 px-4 py-3 text-sm font-semibold text-white hover:bg-gray-700"
                >
                    Zaloguj się
                </Link>
                <Link :href="route('password.request')" class="block text-sm text-gray-600 underline">Nie pamiętasz hasła?</Link>
            </div>

            <div v-else-if="result === 'manual'" class="space-y-3 rounded-lg bg-white p-6 text-center shadow-sm">
                <h1 class="text-xl font-semibold text-gray-800">Dziękujemy!</h1>
                <p class="text-sm text-gray-600">
                    Twoje zgłoszenie do nas dotarło. Studio musi je jeszcze potwierdzić — zaproszenie do systemu
                    zapisów przyjdzie mailem, zwykle w ciągu dnia.
                </p>
            </div>

            <template v-else>
                <div class="space-y-2 rounded-lg bg-white p-6 shadow-sm">
                    <h1 class="text-xl font-semibold text-gray-800">Dołącz do Studia eMCeFit</h1>
                    <p class="text-sm text-gray-600">
                        Podaj swoje dane — wyślemy Ci maila z linkiem do aktywacji konta. Potem wybierzesz zajęcia
                        i karnet, a numer konta do wpłaty dostaniesz mailem.
                    </p>
                    <p class="text-sm text-gray-600">
                        Masz już konto? <Link :href="route('login')" class="underline">Zaloguj się</Link>
                    </p>
                </div>

                <form @submit.prevent="submit" class="space-y-5 rounded-lg bg-white p-6 shadow-sm">
                    <div>
                        <InputLabel for="full_name" value="Imię i nazwisko" />
                        <TextInput id="full_name" v-model="form.full_name" type="text" class="mt-1 block w-full" autocomplete="name" required />
                        <InputError class="mt-1" :message="form.errors.full_name" />
                    </div>

                    <div>
                        <InputLabel for="email" value="Adres e-mail" />
                        <TextInput id="email" v-model="form.email" type="email" class="mt-1 block w-full" autocomplete="email" required />
                        <InputError class="mt-1" :message="form.errors.email" />
                    </div>

                    <div>
                        <InputLabel for="phone" value="Telefon (nieobowiązkowo)" />
                        <TextInput id="phone" v-model="form.phone" type="tel" class="mt-1 block w-full" autocomplete="tel" />
                        <InputError class="mt-1" :message="form.errors.phone" />
                    </div>

                    <div class="hidden" aria-hidden="true">
                        <label for="website">Strona www</label>
                        <input id="website" v-model="form.website" type="text" tabindex="-1" autocomplete="off" />
                    </div>

                    <div>
                        <label class="flex items-start gap-2">
                            <Checkbox v-model:checked="form.consent" class="mt-0.5" />
                            <span class="text-sm text-gray-600">
                                Wyrażam zgodę na przetwarzanie moich danych (imię, nazwisko, adres e-mail, telefon)
                                przez Studio eMCeFit w celu założenia konta w systemie zapisów na zajęcia
                                i kontaktu w sprawie zajęć. Zgodę mogę w każdej chwili wycofać.
                            </span>
                        </label>
                        <InputError class="mt-1" :message="form.errors.consent" />
                    </div>

                    <PrimaryButton class="w-full justify-center" :disabled="form.processing">Załóż konto</PrimaryButton>
                </form>

                <p class="text-center text-sm text-gray-600">
                    <Link :href="route('how-it-works')" class="underline">Zobacz, jak działają zapisy</Link>
                </p>
            </template>
        </div>
    </div>
</template>
