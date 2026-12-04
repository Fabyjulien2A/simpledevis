<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 dark:text-gray-200 leading-tight">
            {{ __('Mon profil') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-profile-information-form')
                </div>
            </div>

            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.update-password-form')
                </div>
            </div>

            @unless(app()->environment('sandbox'))
                <section class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg" aria-labelledby="export-title">
                    <h3 id="export-title" class="text-lg font-medium text-gray-900 dark:text-gray-100">Mes données</h3>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">Téléchargez vos contacts et les données de vos documents et paiements au format JSON. Les PDF et originaux restent disponibles depuis leurs fiches.</p>
                    <a href="{{ route('profile.export') }}" class="mt-4 inline-block font-medium text-indigo-800 underline dark:text-indigo-300">Télécharger mes données</a>
                </section>
            @endunless
            <div class="p-4 sm:p-8 bg-white dark:bg-gray-800 shadow sm:rounded-lg">
                <div class="max-w-xl">
                    @include('profile.partials.delete-user-form')
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
