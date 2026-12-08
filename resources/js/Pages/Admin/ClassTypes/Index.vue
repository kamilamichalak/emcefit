<script setup>
import { confirmDialog, promptDialog } from '@/Utils/dialog';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ClassTypeBadge from '@/Components/ClassTypeBadge.vue';
import { Head, Link, router } from '@inertiajs/vue3';

defineProps({
    classTypes: { type: Array, default: () => [] },
    variants: { type: Array, default: () => [] },
});

const addVariant = async () => {
    const name = (await promptDialog('Nazwa nowego wariantu (np. Małe piłki):', { confirmText: 'Dodaj' }))?.trim();
    if (name) router.post(route('admin.class-variants.store'), { name }, { preserveScroll: true });
};

const renameVariant = async (variant) => {
    const name = (await promptDialog('Nowa nazwa wariantu:', { confirmText: 'Zapisz', value: variant.name }))?.trim();
    if (name && name !== variant.name) {
        router.patch(route('admin.class-variants.update', variant.id), { name }, { preserveScroll: true });
    }
};

const toggleVariant = (variant) => {
    router.patch(route('admin.class-variants.update', variant.id), { hidden: !variant.hidden }, { preserveScroll: true });
};

const remove = async (classType) => {
    if (await confirmDialog(`Usunąć typ zajęć „${classType.name}”?`, { confirmText: 'Usuń', danger: true })) {
        router.delete(route('admin.class-types.destroy', classType.id), { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Typy zajęć" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-xl font-semibold leading-tight text-gray-800">Typy zajęć</h2>
                <Link
                    :href="route('admin.class-types.create')"
                    class="inline-flex items-center rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white transition hover:bg-indigo-500"
                >
                    Dodaj typ zajęć
                </Link>
            </div>
        </template>

        <div class="py-6 sm:py-12">
            <div class="px-4 mx-auto max-w-5xl space-y-4 sm:px-6 lg:px-8">
                <div
                    v-if="$page.props.flash?.success"
                    class="rounded-md bg-green-50 p-4 text-sm text-green-800"
                >
                    {{ $page.props.flash.success }}
                </div>

                <p class="text-sm text-gray-500">
                    Słownik typów zajęć. Buduje się go niezależnie od grafiku — z tej listy
                    admin wybiera przy układaniu wzorca tygodniowego.
                </p>

                <div class="overflow-x-auto bg-white shadow-sm sm:rounded-lg">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                            <tr>
                                <th class="px-4 py-3">Nazwa</th>
                                <th class="px-4 py-3">Domyślny limit</th>
                                <th class="px-4 py-3">Wymagany sprzęt</th>
                                <th class="px-4 py-3">Opis</th>
                                <th class="px-4 py-3 text-right">Akcje</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <tr v-for="classType in classTypes" :key="classType.id">
                                <td class="px-4 py-3 font-medium text-gray-900">
                                    <span class="flex items-center gap-2">
                                        <ClassTypeBadge :color="classType.color" :icon="classType.icon" />
                                        {{ classType.name }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-gray-600">{{ classType.default_capacity }}</td>
                                <td class="px-4 py-3 text-gray-600">{{ classType.required_equipment || '—' }}</td>
                                <td class="px-4 py-3 text-gray-600">{{ classType.description || '—' }}</td>
                                <td class="px-4 py-3">
                                    <div class="flex justify-end gap-3">
                                        <Link
                                            :href="route('admin.class-types.edit', classType.id)"
                                            class="text-indigo-600 hover:text-indigo-900"
                                        >
                                            Edytuj
                                        </Link>
                                        <button
                                            type="button"
                                            class="text-red-600 hover:text-red-900"
                                            @click="remove(classType)"
                                        >
                                            Usuń
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="classTypes.length === 0">
                                <td colspan="5" class="px-4 py-8 text-center text-gray-500">
                                    Brak typów zajęć. Dodaj pierwszy.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <details v-if="classTypes.some((t) => t.has_variants)" class="bg-white p-4 shadow-sm sm:rounded-lg">
                    <summary class="cursor-pointer text-sm font-medium text-gray-700">
                        Warianty zajęć ({{ classTypes.filter((t) => t.has_variants).map((t) => t.name).join(', ') }})
                    </summary>
                    <p class="mt-2 text-xs text-gray-500">
                        Wybiera się je przy konkretnych zajęciach w grafiku. Ukryte nie pojawiają się na liście wyboru, ale zostają przy zajęciach, którym już je przypisano.
                    </p>
                    <ul class="mt-3 divide-y divide-gray-100 text-sm">
                        <li v-for="variant in variants" :key="variant.id" class="flex items-center justify-between py-2">
                            <span :class="variant.hidden ? 'text-gray-400 line-through' : 'text-gray-800'">{{ variant.name }}</span>
                            <span class="flex gap-3">
                                <button type="button" class="text-indigo-600 hover:text-indigo-900" @click="renameVariant(variant)">Zmień nazwę</button>
                                <button type="button" class="text-gray-500 hover:text-gray-800" @click="toggleVariant(variant)">
                                    {{ variant.hidden ? 'Przywróć' : 'Ukryj' }}
                                </button>
                            </span>
                        </li>
                    </ul>
                    <button type="button" class="mt-3 text-sm font-medium text-indigo-600 hover:text-indigo-900" @click="addVariant">+ Dodaj wariant</button>
                </details>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
