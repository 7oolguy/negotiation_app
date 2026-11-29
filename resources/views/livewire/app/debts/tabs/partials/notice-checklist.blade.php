{{-- Notice document checklist (draft and checklist forms). Bound to Notices::$checked. --}}
<fieldset class="space-y-2">
    <legend class="mb-1 text-sm font-medium">Checklist de documentos</legend>
    @foreach (config('legal.notice_checklist') as $key => $label)
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" value="{{ $key }}" wire:model="checked" class="size-4 accent-primary"> {{ $label }}</label>
    @endforeach
    <p class="text-xs text-muted">O envio só é liberado com todos os documentos marcados.</p>
</fieldset>
