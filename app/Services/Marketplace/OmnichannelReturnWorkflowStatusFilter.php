<?php

namespace App\Services\Marketplace;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Multi-select return workflow status filter for {@see OmnichannelReturnsController}.
 *
 * Query: repeated {@code status[]} from the filters panel (OR union), or a single {@code status} string from tab cards.
 * Empty checkbox selection on submit uses {@code status=all}. No {@code status} query → default pending verification tab.
 */
class OmnichannelReturnWorkflowStatusFilter
{
    public const QUERY_KEY = 'status';

    /** @var list<string> */
    public const SELECTABLE_STATUSES = [
        OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION,
        OmnichannelMarketplaceReturnWorkflow::STATUS_VERIFIED,
        OmnichannelMarketplaceReturnWorkflow::STATUS_POSTED,
        OmnichannelMarketplaceReturnWorkflow::STATUS_DISMISSED,
    ];

    public function __construct(
        private OmnichannelMarketplaceReturnWorkflow $workflow,
    ) {}

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function filterSelectOptions(): array
    {
        $labels = [
            OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION => 'Menunggu verifikasi',
            OmnichannelMarketplaceReturnWorkflow::STATUS_VERIFIED => 'Terverifikasi',
            OmnichannelMarketplaceReturnWorkflow::STATUS_POSTED => 'Sudah diposting',
            OmnichannelMarketplaceReturnWorkflow::STATUS_DISMISSED => 'Di-skip',
        ];

        $options = [];
        foreach (self::SELECTABLE_STATUSES as $value) {
            $options[] = [
                'value' => $value,
                'label' => $labels[$value],
            ];
        }

        return $options;
    }

    /**
     * @return array{
     *     mode: 'default'|'legacy'|'union',
     *     status: string,
     *     tokens: list<string>,
     * }
     */
    public function resolveFromRequest(Request $request): array
    {
        if (! $request->query->has(self::QUERY_KEY)) {
            return [
                'mode' => 'default',
                'status' => OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION,
                'tokens' => [],
            ];
        }

        $raw = $request->query(self::QUERY_KEY);

        if (is_array($raw)) {
            $tokens = $this->parseTokens($raw);

            return [
                'mode' => 'union',
                'status' => $tokens === []
                    ? OmnichannelMarketplaceReturnWorkflow::STATUS_ALL
                    : $tokens[0],
                'tokens' => $tokens,
            ];
        }

        $status = strtolower(trim((string) $raw));
        if (! in_array($status, OmnichannelMarketplaceReturnWorkflow::WORKFLOW_STATUSES, true)) {
            $status = OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION;
        }

        return [
            'mode' => 'legacy',
            'status' => $status,
            'tokens' => $status === OmnichannelMarketplaceReturnWorkflow::STATUS_ALL ? [] : [$status],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function applyToListQuery(Builder $query, array $filters): void
    {
        $resolution = $filters['workflow_status'] ?? null;
        if (! is_array($resolution)) {
            $this->workflow->applyWorkflowStatusFilter(
                $query,
                (string) ($filters['status'] ?? OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION),
            );

            return;
        }

        $this->workflow->applyListWorkflowStatusResolution($query, $resolution);
    }

    /**
     * The tabs the list shows, for the stored `return_queue_status` column. Empty = every tab.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    public function statusesForList(array $filters): array
    {
        $resolution = $filters['workflow_status'] ?? null;

        if (! is_array($resolution)) {
            $statuses = [(string) ($filters['status'] ?? OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION)];
        } else {
            $statuses = match ((string) ($resolution['mode'] ?? 'default')) {
                'default' => [OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION],
                'legacy' => [(string) ($resolution['status'] ?? OmnichannelMarketplaceReturnWorkflow::STATUS_PENDING_VERIFICATION)],
                default => $resolution['tokens'] ?? [],
            };
        }

        $statuses = array_map(static fn ($status): string => strtolower(trim((string) $status)), $statuses);
        if (in_array('', $statuses, true) || in_array(OmnichannelMarketplaceReturnWorkflow::STATUS_ALL, $statuses, true)) {
            return [];
        }

        return array_values(array_unique($statuses));
    }

    /**
     * @param  list<mixed>  $raw
     * @return list<string>
     */
    private function parseTokens(array $raw): array
    {
        $parts = [];
        foreach ($raw as $item) {
            if (is_string($item) && str_contains($item, ',')) {
                foreach (explode(',', $item) as $segment) {
                    $parts[] = $segment;
                }
            } else {
                $parts[] = $item;
            }
        }

        $normalized = [];
        foreach ($parts as $part) {
            $token = strtolower(trim((string) $part));
            if ($token === '' || $token === OmnichannelMarketplaceReturnWorkflow::STATUS_ALL) {
                continue;
            }
            if (in_array($token, self::SELECTABLE_STATUSES, true)) {
                $normalized[] = $token;
            }
        }

        return array_values(array_unique($normalized));
    }
}
