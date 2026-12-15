@php
/** @var list<array<string, mixed>> $actions */
$actions = $actions ?? [];
$size = $size ?? 'md';
$wrapperTestId = $wrapperTestId ?? null;
@endphp
@if(!empty($actions))
<div class="flex flex-wrap gap-2"
     @if($wrapperTestId) data-testid="{{ $wrapperTestId }}" @endif>
    @foreach($actions as $action)
    @include('omnichannel.partials.order-post-fix-action', ['action' => $action, 'size' => $size])
    @endforeach
</div>
@endif