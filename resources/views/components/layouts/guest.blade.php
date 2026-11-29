{{-- Auth screens: centered card. --}}
@props(['title' => null])

<x-layouts.base :title="$title">
    <main class="flex min-h-screen items-center justify-center px-4 py-12">
        <div class="w-full max-w-sm space-y-6">
            <p class="text-center font-heading text-2xl font-bold tracking-tight">BomTrato</p>
            <x-ui.card>{{ $slot }}</x-ui.card>
        </div>
    </main>
</x-layouts.base>
