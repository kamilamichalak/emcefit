<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import ClientFormFields from './Partials/ClientFormFields.vue';
import { confirmDialog } from '@/Utils/dialog';
import { Head, Link, useForm } from '@inertiajs/vue3';

const props = defineProps({ placeholderDomains: { type: Array, default: () => [] } });

const form = useForm({
    name: '',
    email: '',
    phone: '',
    birth_date: '',
    send_invitation: false,
});

const isRealEmail = (email) => {
    const domain = (email.split('@')[1] || '').trim().toLowerCase();
    return domain !== '' && !props.placeholderDomains.includes(domain);
};

// Majka 22.12: od razu pytamy, czy wysłać zaproszenie — bez niego klientka się nie zaloguje.
const submit = async () => {
    form.send_invitation = isRealEmail(form.email)
        ? await confirmDialog(
              `Wysłać od razu zaproszenie na adres ${form.email.trim()}?\nDzięki niemu klientka ustawi hasło i będzie mogła sama się zapisywać.`,
              { confirmText: 'Tak, wyślij', cancelText: 'Nie, tylko dodaj' },
          )
        : false;
    form.post(route('admin.clients.store'));
};
</script>

<template>
    <Head title="Nowy klient" />

    <AuthenticatedLayout>
        <template #header>
            <h2 class="text-xl font-semibold leading-tight text-gray-800">Nowy klient</h2>
        </template>

        <div class="py-6 sm:py-12">
            <div class="px-4 mx-auto max-w-3xl sm:px-6 lg:px-8">
                <form
                    @submit.prevent="submit"
                    class="space-y-6 bg-white p-6 shadow-sm sm:rounded-lg"
                >
                    <p class="text-sm text-gray-500">
                        Tylko dane podstawowe. Klientka sama ustawi hasło i zaakceptuje regulamin
                        przez zaproszenie — po kliknięciu „Zapisz” zapytamy, czy wysłać je od razu mailem.
                    </p>

                    <ClientFormFields :form="form" />

                    <div class="flex items-center gap-4">
                        <PrimaryButton :disabled="form.processing">Zapisz klienta</PrimaryButton>
                        <Link
                            :href="route('admin.clients.index')"
                            class="text-sm text-gray-600 hover:text-gray-900"
                        >
                            Anuluj
                        </Link>
                    </div>
                </form>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
