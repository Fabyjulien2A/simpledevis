<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            Nouvelle facture
        </h2>
    </x-slot>

    <div class="max-w-7xl mx-auto px-4 py-8">
        @if (session('error'))
            <p role="alert" class="mb-6 rounded-xl border border-red-200 bg-red-50 px-5 py-4 text-sm font-medium text-red-700">
                {{ session('error') }}
            </p>
        @endif

        <form action="{{ route('invoices.store') }}" method="POST">
            @csrf

            @include('invoices._form')
        </form>
    </div>
</x-app-layout>
