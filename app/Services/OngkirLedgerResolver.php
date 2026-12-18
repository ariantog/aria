<?php

namespace App\Services;

use App\Models\Addrbook;
use App\Models\Setting;

class OngkirLedgerResolver
{
    public const SETTING_SLUG = 'transactions.ongkir_ledger_id';

    public const LEGACY_SETTING_SLUG = 'ongkir';

    /** @var list<string> */
    private const NAME_CANDIDATES = [
        'Ongkos Kirim',
        'Biaya Ongkir',
    ];

    public function resolve(): ?Addrbook
    {
        return $this->resolveFromSetting(self::SETTING_SLUG)
            ?? $this->resolveFromSetting(self::LEGACY_SETTING_SLUG)
            ?? $this->resolveByCanonicalName();
    }

    private function resolveFromSetting(string $slug): ?Addrbook
    {
        $id = (int) Setting::getValue($slug, 0);
        if ($id < 1) {
            return null;
        }

        return Addrbook::query()
            ->where('id', $id)
            ->where('type', Addrbook::TYPE_ACCOUNT)
            ->first();
    }

    private function resolveByCanonicalName(): ?Addrbook
    {
        foreach (self::NAME_CANDIDATES as $name) {
            $ledger = Addrbook::query()
                ->where('type', Addrbook::TYPE_ACCOUNT)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->orderBy('id')
                ->first();

            if ($ledger) {
                return $ledger;
            }
        }

        return null;
    }
}