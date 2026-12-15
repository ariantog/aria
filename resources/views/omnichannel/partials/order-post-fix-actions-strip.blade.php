@php
/** @var list<array<string, mixed>> $actions */
$actions = $actions ?? [];
$stripTestId = $stripTestId ?? 'omnichannel-order-post-fix-actions-strip';
$size = $size ?? 'md';
$hint = $hint ?? null;
@endphp
@if(!empty($actions))
<div class="mt-2 rounded border border-amber-200 bg-amber-50 px-2 py-1.5 text-[11px] text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/30 dark:text-amber-100"
     data-testid="{{ $stripTestId }}">
    @if(!empty($hint))
    <p class="mb-2">{{ $hint }}</p>
    @endif
    @include('omnichannel.partials.order-post-fix-actions-buttons', [
        'actions' => $actions,
        'size' => $size,
    ])
</div>
@endif