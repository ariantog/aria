@php
/** @var array<string, mixed> $action */
$size = $size ?? 'md';
$isSecondary = ($action['style'] ?? 'primary') === 'secondary';
$mdClass = $isSecondary
    ? 'inline-flex h-8 items-center rounded-lg border border-gray-300 bg-white px-3 text-[11px] font-medium text-gray-700 hover:bg-gray-50'
    : 'inline-flex h-8 items-center rounded-lg bg-blue-700 px-3 text-[11px] font-medium text-white hover:bg-blue-800';
$smClass = $isSecondary
    ? 'inline-flex h-7 items-center rounded-md border border-gray-300 bg-white px-2 text-[10px] font-medium text-gray-700 hover:bg-gray-50'
    : 'inline-flex h-7 items-center rounded-md bg-blue-700 px-2 text-[10px] font-medium text-white hover:bg-blue-800';
$btnClass = $size === 'sm' ? $smClass : $mdClass;
$testId = $testId ?? ('omnichannel-post-fix-'.($action['id'] ?? 'action'));
@endphp
@if(($action['method'] ?? 'get') === 'post')
<form method="POST" action="{{ $action['url'] }}" class="inline-flex">
    @csrf
    <button type="submit"
            title="{{ $action['description'] ?? '' }}"
            data-testid="{{ $testId }}"
            class="{{ $btnClass }}">
        {{ $action['label'] }}
    </button>
</form>
@else
<a href="{{ $action['url'] }}"
   title="{{ $action['description'] ?? '' }}"
   data-testid="{{ $testId }}"
   class="{{ $btnClass }}">
    {{ $action['label'] }}
</a>
@endif