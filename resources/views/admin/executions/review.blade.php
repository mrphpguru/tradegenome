<x-app-layout>
    @livewire('executions.execution-review-form', ['execution' => $execution], key('execution-review-'.$execution->id))
</x-app-layout>
