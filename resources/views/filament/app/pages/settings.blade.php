<x-filament-panels::page>
    <form wire:submit="save" class="space-y-6">
        {{ $this->form }}

        <div>
            <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="save">
                Salvar configurações
            </x-filament::button>
        </div>
    </form>
</x-filament-panels::page>
