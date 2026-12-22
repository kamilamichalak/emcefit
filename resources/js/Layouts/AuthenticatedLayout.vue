<script setup>
import { computed, ref } from 'vue';
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import NavLink from '@/Components/NavLink.vue';
import ResponsiveNavLink from '@/Components/ResponsiveNavLink.vue';
import { Link, usePage } from '@inertiajs/vue3';
import { CalendarDays, House, LifeBuoy, NotebookPen, UserRound } from 'lucide-vue-next';

const showingNavigationDropdown = ref(false);

const page = usePage();
const roles = computed(() => page.props.auth?.roles ?? []);
const isAdmin = computed(() => roles.value.includes('admin'));
const isClient = computed(() => roles.value.includes('client'));

const clientTabs = [
    { route: 'client.dashboard', match: 'client.dashboard', label: 'Start', icon: House },
    { route: 'client.enrollment.create', match: 'client.enrollment.*', label: 'Zapisy', icon: NotebookPen },
    { route: 'client.classes.index', match: 'client.classes.*', label: 'Moje zajęcia', icon: CalendarDays },
    { route: 'help.create', match: 'help.*', label: 'Pomoc', icon: LifeBuoy },
    { route: 'profile.edit', match: 'profile.*', label: 'Profil', icon: UserRound },
];
</script>

<template>
    <div>
        <div class="min-h-screen bg-gray-100">
            <nav
                class="border-b border-gray-100 bg-white"
            >
                <!-- Primary Navigation Menu -->
                <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                    <div class="flex h-16 justify-between">
                        <div class="flex">
                            <!-- Logo -->
                            <div class="flex shrink-0 items-center">
                                <Link :href="route('dashboard')">
                                    <ApplicationLogo
                                        class="block text-2xl text-gray-900"
                                    />
                                </Link>
                            </div>

                            <!-- Navigation Links -->
                            <div
                                class="hidden space-x-8 sm:-my-px sm:ms-10 sm:flex"
                            >
                                <NavLink
                                    v-if="!isAdmin && !isClient"
                                    :href="route('dashboard')"
                                    :active="route().current('dashboard')"
                                >
                                    Dashboard
                                </NavLink>
                                <NavLink
                                    v-if="isClient"
                                    :href="route('client.dashboard')"
                                    :active="route().current('client.dashboard')"
                                >
                                    Panel
                                </NavLink>
                                <NavLink
                                    v-if="isClient"
                                    :href="route('client.enrollment.create')"
                                    :active="route().current('client.enrollment.*')"
                                >
                                    Zapisy
                                </NavLink>
                                <NavLink
                                    v-if="isClient"
                                    :href="route('client.classes.index')"
                                    :active="route().current('client.classes.*')"
                                >
                                    Moje zajęcia
                                </NavLink>
                                <NavLink
                                    v-if="isClient"
                                    :href="route('help.create')"
                                    :active="route().current('help.*')"
                                >
                                    Pomoc
                                </NavLink>
                                <NavLink
                                    v-if="isAdmin"
                                    :href="route('admin.dashboard')"
                                    :active="route().current('admin.dashboard')"
                                >
                                    Pulpit
                                </NavLink>
                                <NavLink
                                    v-if="isAdmin"
                                    :href="route('admin.clients.index')"
                                    :active="route().current('admin.clients.*')"
                                >
                                    Klienci
                                </NavLink>
                                <NavLink
                                    v-if="isAdmin"
                                    :href="route('admin.membership-types.index')"
                                    :active="route().current('admin.membership-types.*')"
                                >
                                    Cennik
                                </NavLink>
                                <NavLink
                                    v-if="isAdmin"
                                    :href="route('admin.class-types.index')"
                                    :active="route().current('admin.class-types.*')"
                                >
                                    Typy zajęć
                                </NavLink>
                                <NavLink
                                    v-if="isAdmin"
                                    :href="route('admin.class-groups.index')"
                                    :active="route().current('admin.class-groups.*')"
                                >
                                    Grafik
                                </NavLink>
                                <NavLink
                                    v-if="isAdmin"
                                    :href="route('admin.schedule.index')"
                                    :active="route().current('admin.schedule.*')"
                                >
                                    Harmonogram
                                </NavLink>
                                <NavLink
                                    v-if="isAdmin"
                                    :href="route('admin.announcements.index')"
                                    :active="route().current('admin.announcements.*')"
                                >
                                    Komunikaty
                                </NavLink>
                            </div>
                        </div>

                        <div class="hidden sm:ms-6 sm:flex sm:items-center">
                            <!-- Settings Dropdown -->
                            <div class="relative ms-3">
                                <Dropdown align="right" width="48">
                                    <template #trigger>
                                        <span class="inline-flex rounded-md">
                                            <button
                                                type="button"
                                                class="inline-flex items-center rounded-md border border-transparent bg-white px-3 py-2 text-sm font-medium leading-4 text-gray-500 transition duration-150 ease-in-out hover:text-gray-700 focus:outline-none"
                                            >
                                                {{ $page.props.auth.user.name }}

                                                <svg
                                                    class="-me-0.5 ms-2 h-4 w-4"
                                                    xmlns="http://www.w3.org/2000/svg"
                                                    viewBox="0 0 20 20"
                                                    fill="currentColor"
                                                >
                                                    <path
                                                        fill-rule="evenodd"
                                                        d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z"
                                                        clip-rule="evenodd"
                                                    />
                                                </svg>
                                            </button>
                                        </span>
                                    </template>

                                    <template #content>
                                        <DropdownLink
                                            :href="route('profile.edit')"
                                        >
                                            Profil
                                        </DropdownLink>
                                        <DropdownLink
                                            v-if="isClient"
                                            :href="route('client.mail-preferences.edit')"
                                        >
                                            Powiadomienia
                                        </DropdownLink>
                                        <DropdownLink
                                            :href="route('logout')"
                                            method="post"
                                            as="button"
                                        >
                                            Wyloguj się
                                        </DropdownLink>
                                    </template>
                                </Dropdown>
                            </div>
                        </div>

                        <!-- Hamburger -->
                        <div class="-me-2 flex items-center sm:hidden">
                            <button
                                @click="
                                    showingNavigationDropdown =
                                        !showingNavigationDropdown
                                "
                                class="inline-flex items-center justify-center rounded-md p-2 text-gray-400 transition duration-150 ease-in-out hover:bg-gray-100 hover:text-gray-500 focus:bg-gray-100 focus:text-gray-500 focus:outline-none"
                            >
                                <svg
                                    class="h-6 w-6"
                                    stroke="currentColor"
                                    fill="none"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        :class="{
                                            hidden: showingNavigationDropdown,
                                            'inline-flex':
                                                !showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M4 6h16M4 12h16M4 18h16"
                                    />
                                    <path
                                        :class="{
                                            hidden: !showingNavigationDropdown,
                                            'inline-flex':
                                                showingNavigationDropdown,
                                        }"
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M6 18L18 6M6 6l12 12"
                                    />
                                </svg>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Responsive Navigation Menu -->
                <div
                    :class="{
                        block: showingNavigationDropdown,
                        hidden: !showingNavigationDropdown,
                    }"
                    class="sm:hidden"
                >
                    <div class="space-y-1 pb-3 pt-2">
                        <ResponsiveNavLink
                            v-if="!isAdmin && !isClient"
                            :href="route('dashboard')"
                            :active="route().current('dashboard')"
                        >
                            Dashboard
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isClient"
                            :href="route('client.dashboard')"
                            :active="route().current('client.dashboard')"
                        >
                            Panel
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isClient"
                            :href="route('client.enrollment.create')"
                            :active="route().current('client.enrollment.*')"
                        >
                            Zapisy
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isClient"
                            :href="route('client.classes.index')"
                            :active="route().current('client.classes.*')"
                        >
                            Moje zajęcia
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isClient"
                            :href="route('help.create')"
                            :active="route().current('help.*')"
                        >
                            Pomoc
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isAdmin"
                            :href="route('admin.dashboard')"
                            :active="route().current('admin.dashboard')"
                        >
                            Pulpit
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isAdmin"
                            :href="route('admin.clients.index')"
                            :active="route().current('admin.clients.*')"
                        >
                            Klienci
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isAdmin"
                            :href="route('admin.membership-types.index')"
                            :active="route().current('admin.membership-types.*')"
                        >
                            Cennik
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isAdmin"
                            :href="route('admin.class-types.index')"
                            :active="route().current('admin.class-types.*')"
                        >
                            Typy zajęć
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isAdmin"
                            :href="route('admin.class-groups.index')"
                            :active="route().current('admin.class-groups.*')"
                        >
                            Grafik
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isAdmin"
                            :href="route('admin.schedule.index')"
                            :active="route().current('admin.schedule.*')"
                        >
                            Harmonogram
                        </ResponsiveNavLink>
                        <ResponsiveNavLink
                            v-if="isAdmin"
                            :href="route('admin.announcements.index')"
                            :active="route().current('admin.announcements.*')"
                        >
                            Komunikaty
                        </ResponsiveNavLink>
                    </div>

                    <!-- Responsive Settings Options -->
                    <div
                        class="border-t border-gray-200 pb-1 pt-4"
                    >
                        <div class="px-4">
                            <div
                                class="text-base font-medium text-gray-800"
                            >
                                {{ $page.props.auth.user.name }}
                            </div>
                            <div class="text-sm font-medium text-gray-500">
                                {{ $page.props.auth.user.email }}
                            </div>
                        </div>

                        <div class="mt-3 space-y-1">
                            <ResponsiveNavLink :href="route('profile.edit')">
                                Profil
                            </ResponsiveNavLink>
                            <ResponsiveNavLink v-if="isClient" :href="route('client.mail-preferences.edit')">
                                Powiadomienia mailowe
                            </ResponsiveNavLink>
                            <ResponsiveNavLink
                                :href="route('logout')"
                                method="post"
                                as="button"
                            >
                                Wyloguj się
                            </ResponsiveNavLink>
                        </div>
                    </div>
                </div>
            </nav>

            <!-- Page Heading -->
            <header
                class="bg-white shadow"
                v-if="$slots.header"
            >
                <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
                    <slot name="header" />
                </div>
            </header>

            <!-- Page Content -->
            <main :class="isClient ? 'pb-20 sm:pb-0' : ''">
                <slot />
            </main>

            <!-- Klientki na telefonie: stały pasek na dole zamiast ukrytego menu ☰ -->
            <nav
                v-if="isClient"
                class="fixed inset-x-0 bottom-0 z-40 grid grid-cols-5 border-t border-gray-200 bg-white pb-[env(safe-area-inset-bottom)] sm:hidden"
                aria-label="Menu klientki"
            >
                <Link
                    v-for="item in clientTabs"
                    :key="item.route"
                    :href="route(item.route)"
                    class="flex flex-col items-center gap-0.5 py-2.5 text-xs font-medium"
                    :class="route().current(item.match) ? 'text-indigo-700' : 'text-gray-600'"
                >
                    <component :is="item.icon" :size="22" :stroke-width="2" aria-hidden="true" />
                    {{ item.label }}
                </Link>
            </nav>
        </div>
    </div>
</template>
