@php
    $formIdPrefix = $formIdPrefix ?? '';
    $slugValue = old('slug', $entry->slug ?? '');
    $labelValue = old('label', $entry->label ?? '');
    $sortValue = old('sort_order', $entry->sort_order ?? 0);
    $inFilter = (bool) old('in_filter', $entry->in_filter ?? true);
    $aliasesText = old('aliases_text');
    if ($aliasesText === null && $entry !== null && is_array($entry->aliases)) {
        $aliasesText = implode("\n", $entry->aliases);
    }
    $aliasesText = (string) ($aliasesText ?? '');
@endphp

<div class="flex flex-wrap items-end gap-2">
    <div class="min-w-[8rem] flex-1">
        <label for="{{ $formIdPrefix }}slug" class="mb-1 block text-xs font-medium uppercase text-gray-500">Slug (key)</label>
        @if($entry !== null)
        <input type="hidden" name="slug" value="{{ $entry->slug }}">
        <p id="{{ $formIdPrefix }}slug" class="flex h-9 items-center font-mono text-sm text-gray-800 dark:text-gray-200">{{ $entry->slug }}</p>
        @else
        <input type="text" name="slug" id="{{ $formIdPrefix }}slug" value="{{ $slugValue }}" required
               pattern="[a-z0-9_]+" maxlength="64"
               class="w-full {{ $formControlClassSm }}">
        @endif
        @error('slug')
        <p class="mt-1 text-[10px] text-red-600">{{ $message }}</p>
        @enderror
    </div>
    <div class="min-w-[10rem] flex-[2]">
        <label for="{{ $formIdPrefix }}label" class="mb-1 block text-xs font-medium uppercase text-gray-500">Label</label>
        <input type="text" name="label" id="{{ $formIdPrefix }}label" value="{{ $labelValue }}" required maxlength="255"
               class="w-full {{ $formControlClassSm }}">
        @error('label')
        <p class="mt-1 text-[10px] text-red-600">{{ $message }}</p>
        @enderror
    </div>
    <div class="w-24">
        <label for="{{ $formIdPrefix }}sort_order" class="mb-1 block text-xs font-medium uppercase text-gray-500">Urutan</label>
        <input type="number" name="sort_order" id="{{ $formIdPrefix }}sort_order" value="{{ $sortValue }}" min="0" max="999999"
               class="w-full {{ $formControlClassSm }}">
        @error('sort_order')
        <p class="mt-1 text-[10px] text-red-600">{{ $message }}</p>
        @enderror
    </div>
    <div class="flex items-center gap-2 pb-1">
        <input type="hidden" name="in_filter" value="0">
        <input type="checkbox" name="in_filter" id="{{ $formIdPrefix }}in_filter" value="1"
               class="h-4 w-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500"
               @checked($inFilter)>
        <label for="{{ $formIdPrefix }}in_filter" class="text-xs text-gray-600">Tampil di filter Kurir</label>
    </div>
</div>
<div>
    <label for="{{ $formIdPrefix }}aliases_text" class="mb-1 block text-xs font-medium uppercase text-gray-500">Alias (satu per baris)</label>
    <textarea name="aliases_text" id="{{ $formIdPrefix }}aliases_text" rows="3"
              class="w-full {{ $formControlClassSm }} font-mono text-xs"
              placeholder="JNE Expres&#10;JNT Reguler">{{ $aliasesText }}</textarea>
    @error('aliases_text')
    <p class="mt-1 text-[10px] text-red-600">{{ $message }}</p>
    @enderror
</div>