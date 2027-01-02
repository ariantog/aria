{{-- TikTok / Tokopedia: step 2 of Tolak pembatalan, when TikTok offers more than one reason. --}}
<form method="post"
      action="{{ route('omnichannel.orders.reject-buyer-cancellation', ['channel' => $choice['channel'], 'orderRef' => $choice['order_ref']]) }}"
      class="rounded-xl border border-amber-200 bg-amber-50 p-3 shadow-sm dark:border-amber-800 dark:bg-amber-950/30"
      data-testid="omnichannel-reject-reason-form">
    @csrf
    <p class="text-sm font-medium text-amber-900 dark:text-amber-100">Tolak pembatalan {{ $choice['order_ref'] }}: penolakan belum terkirim</p>
    <p class="mt-0.5 text-xs text-amber-900 dark:text-amber-200">{{ $choice['message'] }}</p>
    <div class="mt-2 flex flex-wrap items-end gap-2">
        @include('omnichannel.partials.form-field', [
            'name' => 'reject_reason',
            'id' => 'omnichannel-reject-reason',
            'label' => 'Alasan penolakan',
            'type' => 'select',
            'required' => true,
            'options' => ['' => 'Pilih alasan'] + array_column($choice['reasons'], 'text', 'name'),
        ])
        <button type="submit" class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800"
                data-testid="omnichannel-reject-reason-submit">
            Tolak pembatalan
        </button>
    </div>
</form>
