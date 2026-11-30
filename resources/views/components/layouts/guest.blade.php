{{-- Auth screens: centered card. --}}
@props(['title' => null])

<x-layouts.base :title="$title">
    <main class="flex min-h-screen items-center justify-center px-4 py-12">
        <div class="w-full max-w-sm space-y-6">
            <div class="flex justify-center"><x-brand.logo class="text-2xl" /></div>
            <x-ui.card>{{ $slot }}</x-ui.card>
        </div>
    </main>
</x-layouts.base>
