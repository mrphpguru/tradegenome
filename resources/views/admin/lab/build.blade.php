<x-app-layout>
    @livewire('lab.strategy-builder', ['strategy' => request()->integer('strategy') ?: null])
</x-app-layout>
