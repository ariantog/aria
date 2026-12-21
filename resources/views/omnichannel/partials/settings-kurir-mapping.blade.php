@php
    /** @var \Illuminate\Support\Collection<int, \App\Models\OmnichannelCourierMappingEntry> $courierMappingRows */
    /** @var \App\Models\OmnichannelCourierMappingEntry|null $editingCourierMapping */
@endphp

<div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800/50" data-testid="omnichannel-settings-kurir-mapping">
    <div class="border-b border-gray-100 px-3 py-2.5 dark:border-gray-700">
        <h2 class="text-sm font-medium text-gray-700 dark:text-gray-300">Mapping Kurir (shipping_agent)</h2>
        <p class="mt-1 text-xs text-gray-500">
            Sumber data untuk filter Kurir, normalisasi tulisan marketplace, dan perluasan <code>whereIn</code> pada Current orders.
            Slug (<code>key</code>) stabil untuk referensi; <strong>label</strong> ditampilkan di dropdown dan dipakai penulisan baru.
        </p>
    </div>

    <div class="p-3 sm:p-4">
        @if(! $courierMappingTableExists)
        <p class="text-sm text-amber-800">
            Tabel <code>omnichannel_courier_mappings</code> belum ada. Jalankan migrasi:
            <code class="mt-1 block text-xs">php artisan migrate --path=database/migrations/2026_12_22_100000_install_omnichannel_courier_mappings_table.php --force</code>
        </p>
        @else
        @if($canEditKurirMapping && $editingCourierMapping)
        <div class="mb-4 rounded-lg border border-blue-200 bg-blue-50/50 p-3 dark:border-blue-900 dark:bg-blue-950/30">
            <p class="text-xs font-medium uppercase text-gray-500">Edit kurir</p>
            <form method="post"
                  action="{{ route('omnichannel.settings.kurir-mappings.update', $editingCourierMapping) }}"
                  class="mt-2 space-y-2"
                  data-testid="omnichannel-kurir-mapping-edit-form">
                @csrf
                @method('PUT')
                @include('omnichannel.partials.kurir-mapping-form-fields', [
                    'entry' => $editingCourierMapping,
                    'formIdPrefix' => 'edit-',
                ])
                <div class="flex flex-wrap gap-2">
                    <button type="submit" class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800" data-testid="omnichannel-kurir-mapping-save">
                        Simpan perubahan
                    </button>
                    <a href="{{ route('omnichannel.settings.index', ['tab' => 'kurir']) }}"
                       class="inline-flex h-9 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200">
                        Batal
                    </a>
                </div>
            </form>
        </div>
        @endif

        <div class="overflow-x-auto">
            <table class="min-w-full text-left text-sm" data-testid="omnichannel-kurir-mapping-table">
                <thead class="text-xs uppercase text-gray-500">
                    <tr>
                        <th class="px-2 py-2">Urutan</th>
                        <th class="px-2 py-2">Slug</th>
                        <th class="px-2 py-2">Label</th>
                        <th class="px-2 py-2">Alias</th>
                        <th class="px-2 py-2">Filter</th>
                        @if($canEditKurirMapping)
                        <th class="px-2 py-2"></th>
                        @endif
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse($courierMappingRows as $row)
                    <tr data-testid="omnichannel-kurir-row-{{ $row->slug }}">
                        <td class="px-2 py-2 font-mono text-xs text-gray-600">{{ $row->sort_order }}</td>
                        <td class="px-2 py-2 font-mono text-xs">{{ $row->slug }}</td>
                        <td class="px-2 py-2 font-medium text-gray-900 dark:text-gray-100">{{ $row->label }}</td>
                        <td class="px-2 py-2 text-xs text-gray-600">
                            @if(is_array($row->aliases) && $row->aliases !== [])
                            {{ implode(', ', $row->aliases) }}
                            @else
                            <span class="text-gray-400">—</span>
                            @endif
                        </td>
                        <td class="px-2 py-2 text-xs">{{ $row->in_filter ? 'Ya' : 'Tidak' }}</td>
                        @if($canEditKurirMapping)
                        <td class="px-2 py-2 text-right">
                            <a href="{{ route('omnichannel.settings.index', ['tab' => 'kurir', 'edit' => $row->id]) }}"
                               class="text-xs font-medium text-blue-700 hover:underline">Edit</a>
                            <form method="post"
                                  action="{{ route('omnichannel.settings.kurir-mappings.destroy', $row) }}"
                                  class="mt-1 inline"
                                  onsubmit="return confirm('Hapus mapping {{ $row->label }}?');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="text-xs font-medium text-red-700 hover:underline" data-testid="omnichannel-kurir-mapping-delete-{{ $row->slug }}">
                                    Hapus
                                </button>
                            </form>
                        </td>
                        @endif
                    </tr>
                    @empty
                    <tr>
                        <td colspan="{{ $canEditKurirMapping ? 6 : 5 }}" class="px-2 py-4 text-sm text-gray-500">
                            Belum ada baris. Tambah di bawah atau jalankan seeder dari config lama.
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($canEditKurirMapping)
        <div class="mt-6 border-t border-gray-100 pt-4 dark:border-gray-700">
            <p class="text-xs font-medium uppercase text-gray-500">Tambah kurir</p>
            <form method="post"
                  action="{{ route('omnichannel.settings.kurir-mappings.store') }}"
                  class="mt-2 space-y-2"
                  data-testid="omnichannel-kurir-mapping-create-form">
                @csrf
                @include('omnichannel.partials.kurir-mapping-form-fields', [
                    'entry' => null,
                    'formIdPrefix' => 'create-',
                ])
                <button type="submit" class="h-9 rounded-lg bg-blue-700 px-4 text-sm font-medium text-white hover:bg-blue-800" data-testid="omnichannel-kurir-mapping-create">
                    Tambah
                </button>
            </form>
        </div>
        @else
        <p class="mt-4 text-xs text-gray-500">Perlu permission <code>omnichannel-settings-edit</code> atau superadmin untuk mengubah mapping.</p>
        @endif
        @endif
    </div>
</div>