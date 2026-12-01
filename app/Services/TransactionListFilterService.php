<?php

namespace App\Services;

use App\Models\Transaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class TransactionListFilterService
{
    public const SUBMIT_SOURCE_MANUAL = 'manual';

    public const SUBMIT_SOURCE_JUBELIO = 'jubelio';

    public const SUBMIT_SOURCE_MARKETPLACE = 'marketplace';

    /** @var array<string, int> */
    public const SUBMIT_SOURCE_TO_TYPE = [
        self::SUBMIT_SOURCE_MANUAL => Transaction::SUBMIT_TYPE_MANUAL,
        self::SUBMIT_SOURCE_JUBELIO => Transaction::SUBMIT_TYPE_JUBELIO,
        self::SUBMIT_SOURCE_MARKETPLACE => Transaction::SUBMIT_TYPE_MARKETPLACE,
    ];

    public static function normalizeSubmitSource(?string $value): ?string
    {
        $source = strtolower(trim((string) $value));
        if ($source === '') {
            return null;
        }

        return array_key_exists($source, self::SUBMIT_SOURCE_TO_TYPE) ? $source : null;
    }

    public static function submitSourceToType(?string $source): ?int
    {
        $normalized = self::normalizeSubmitSource($source);

        return $normalized !== null ? self::SUBMIT_SOURCE_TO_TYPE[$normalized] : null;
    }
    public function filteredTransactionsQuery(Request $request, User $user): Builder
    {
        return $this->applyCommonFilters(
            Transaction::with(['sender', 'receiver'])->visibleToUser($user),
            $request,
        );
    }

    public function applyCommonFilters(Builder $query, Request $request): Builder
    {
        return $query
            ->when($request->query('invoice'), fn ($q, $v) => $q->where('invoice', 'like', "%{$v}%"))
            ->when($request->query('type'), fn ($q, $v) => $q->where('type', $v))
            ->when($request->filled('total'), function (Builder $q) use ($request) {
                $total = (float) $request->input('total');
                $q->where(function (Builder $inner) use ($total) {
                    $inner->where('total', '=', $total)
                        ->orWhere('total', '=', -$total);
                });
            })
            ->when($request->query('from'), fn ($q, $v) => $q->whereDate('date', '>=', $v))
            ->when($request->query('to'), fn ($q, $v) => $q->whereDate('date', '<=', $v))
            ->when(
                self::submitSourceToType($request->query('submit_source')),
                fn (Builder $q, int $submitType) => $q->where('submit_type', $submitType),
            );
    }

    public function resolvePerPage(Request $request): int
    {
        $perPage = (int) $request->input('per_page', 100);

        return in_array($perPage, [100, 200, 300], true) ? $perPage : 100;
    }
}
