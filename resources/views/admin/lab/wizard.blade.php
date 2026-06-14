<x-app-layout>
    @livewire('lab.strategy-wizard', ['draft' => request()->integer('draft') ?: null])
</x-app-layout>
