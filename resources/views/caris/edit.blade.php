<x-app-layout>
    <x-flash-messages />

    <x-page-toolbar title="Cari Düzenle">
        <x-slot name="left">
            <a href="{{ route('caris.index') }}" class="inline-flex items-center justify-center w-10 h-10 bg-white border border-gray-300 rounded-lg shadow-sm hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-slate-500 focus:ring-offset-2 touch-manipulation" aria-label="Geri">
                <span aria-hidden="true">&larr;</span>
            </a>
        </x-slot>
    </x-page-toolbar>

    <div class="bg-white rounded-xl shadow-sm p-6 max-w-xl">
        @include('caris.edit-form', ['updateParameters' => ['cari' => $cari], 'cancelUrl' => route('caris.index')])
    </div>
</x-app-layout>
