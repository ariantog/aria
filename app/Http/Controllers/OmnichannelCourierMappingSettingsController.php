<?php

namespace App\Http\Controllers;

use App\Models\Omnichannel;
use App\Models\OmnichannelCourierMappingEntry;
use App\Services\Marketplace\OmnichannelCourierMapping;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OmnichannelCourierMappingSettingsController extends Controller
{
    public function store(Request $request, OmnichannelCourierMapping $courierMapping): RedirectResponse
    {
        abort_unless(Omnichannel::userCanSettingsEdit($request->user()), 403);

        $validated = $this->validatePayload($request);

        OmnichannelCourierMappingEntry::query()->create([
            'slug' => $validated['slug'],
            'label' => $validated['label'],
            'aliases' => $validated['aliases'],
            'in_filter' => $validated['in_filter'],
            'sort_order' => $validated['sort_order'],
        ]);

        $courierMapping->bustCache();

        return redirect()
            ->route('omnichannel.settings.index', ['tab' => 'kurir'])
            ->with('success', 'Mapping kurir ditambahkan.');
    }

    public function update(
        Request $request,
        OmnichannelCourierMappingEntry $kurir_mapping,
        OmnichannelCourierMapping $courierMapping,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanSettingsEdit($request->user()), 403);

        $validated = $this->validatePayload($request, $kurir_mapping->id);

        $kurir_mapping->update([
            'slug' => $validated['slug'],
            'label' => $validated['label'],
            'aliases' => $validated['aliases'],
            'in_filter' => $validated['in_filter'],
            'sort_order' => $validated['sort_order'],
        ]);

        $courierMapping->bustCache();

        return redirect()
            ->route('omnichannel.settings.index', ['tab' => 'kurir'])
            ->with('success', 'Mapping kurir diperbarui.');
    }

    public function destroy(
        Request $request,
        OmnichannelCourierMappingEntry $kurir_mapping,
        OmnichannelCourierMapping $courierMapping,
    ): RedirectResponse {
        abort_unless(Omnichannel::userCanSettingsEdit($request->user()), 403);

        $kurir_mapping->delete();
        $courierMapping->bustCache();

        return redirect()
            ->route('omnichannel.settings.index', ['tab' => 'kurir'])
            ->with('success', 'Mapping kurir dihapus.');
    }

    /**
     * @return array{slug: string, label: string, aliases: list<string>, in_filter: bool, sort_order: int}
     */
    private function validatePayload(Request $request, ?int $ignoreId = null): array
    {
        $validated = $request->validate([
            'slug' => [
                'required',
                'string',
                'max:64',
                'regex:/^[a-z0-9_]+$/',
                Rule::unique('omnichannel_courier_mappings', 'slug')->ignore($ignoreId),
            ],
            'label' => ['required', 'string', 'max:255'],
            'aliases_text' => ['nullable', 'string', 'max:8000'],
            'in_filter' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:999999'],
        ]);

        $aliases = $this->parseAliasesText($validated['aliases_text'] ?? null);

        return [
            'slug' => (string) $validated['slug'],
            'label' => trim((string) $validated['label']),
            'aliases' => $aliases,
            'in_filter' => $request->boolean('in_filter'),
            'sort_order' => (int) ($validated['sort_order'] ?? 0),
        ];
    }

    /**
     * @return list<string>
     */
    private function parseAliasesText(?string $text): array
    {
        if ($text === null || trim($text) === '') {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $out = [];
        foreach ($lines as $line) {
            $line = trim((string) $line);
            if ($line !== '') {
                $out[] = $line;
            }
        }

        return array_values(array_unique($out));
    }
}