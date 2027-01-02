<?php

namespace App\Services\Marketplace;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-select list status filter for Omnichannel → Current orders (ops buckets + post-sell states).
 *
 * Query param: {@code status[]} with repeated keys or a comma-separated {@code status} string.
 * Legacy single {@code ops_bucket} and {@code sell_post} remain supported; when {@code status} is absent,
 * legacy params are combined with AND (prior behavior). When {@code status} is present, selections are OR union.
 */
class OmnichannelOrdersListStatusFilter
{
    public const QUERY_KEY = 'status';

    /** Sell-post list tokens (also {@see OmnichannelOrderSellPostListState}). */
    public const SELL_POSTED = 'posted';

    public const SELL_NATIVE_POSTED = 'native_posted';

    public const SELL_LINKED = 'linked';

    public const SELL_JUBELIO_QUEUE = 'jubelio_queue';

    public const SELL_ELIGIBLE = 'eligible';

    public const SELL_BLOCKED = 'blocked';

    /** @var list<string> */
    public const SELL_TOKENS = [
        self::SELL_POSTED,
        self::SELL_NATIVE_POSTED,
        self::SELL_LINKED,
        self::SELL_JUBELIO_QUEUE,
        self::SELL_ELIGIBLE,
        self::SELL_BLOCKED,
    ];

    public function __construct(
        private MarketplaceChannelOrderOpsBucket $opsBucket,
        private OmnichannelSellPostOrderFilter $sellPostOrderFilter,
    ) {}

    /**
     * @return list<array{value: string, label: string, group: string}>
     */
    public static function filterSelectOptions(): array
    {
        $ops = app(MarketplaceChannelOrderOpsBucket::class);
        $options = [];
        foreach (MarketplaceChannelOrderOpsBucket::ALLOWED as $bucket) {
            if ($bucket === MarketplaceChannelOrderOpsBucket::BUCKET_ALL) {
                continue;
            }
            $options[] = [
                'value' => $bucket,
                'label' => $ops->cardTitle($bucket),
                'group' => 'ops',
            ];
        }

        $sellLabels = [
            self::SELL_POSTED => 'Posted (aria row)',
            self::SELL_NATIVE_POSTED => 'Posted (native omnichannel)',
            self::SELL_LINKED => 'Linked invoice (belum backfill)',
            self::SELL_JUBELIO_QUEUE => 'Jubelio queue',
            self::SELL_ELIGIBLE => 'Eligible to post',
            self::SELL_BLOCKED => 'Post errors',
        ];
        foreach (self::SELL_TOKENS as $token) {
            $options[] = [
                'value' => $token,
                'label' => $sellLabels[$token],
                'group' => 'sell',
            ];
        }

        return $options;
    }

    /**
     * @return array{
     *     mode: 'default'|'legacy_and'|'union',
     *     tokens: list<string>,
     *     ops_buckets: list<string>,
     *     sell_posts: list<string>,
     * }
     */
    public function resolveFromRequest(Request $request, string $view, ?string $legacyOpsBucket, ?string $legacySellPost): array
    {
        if ($view !== 'orders') {
            return [
                'mode' => 'default',
                'tokens' => [],
                'ops_buckets' => [],
                'sell_posts' => [],
            ];
        }

        if ($this->requestHasStatusParam($request)) {
            $tokens = $this->parseStatusTokens($request);
            $split = $this->splitTokens($tokens);

            return [
                'mode' => 'union',
                'tokens' => $tokens,
                'ops_buckets' => $split['ops_buckets'],
                'sell_posts' => $split['sell_posts'],
            ];
        }

        $opsBuckets = [];
        $sellPosts = [];
        $tokens = [];
        $mode = 'default';

        $hasOpsParam = $request->query->has('ops_bucket');
        $rawOps = $hasOpsParam ? strtolower(trim((string) $request->query('ops_bucket', ''))) : '';

        if ($hasOpsParam) {
            $mode = 'legacy_and';
            if ($rawOps !== '' && $rawOps !== MarketplaceChannelOrderOpsBucket::BUCKET_ALL) {
                $normalized = MarketplaceChannelOrderOpsBucket::normalize($rawOps, $view);
                if ($normalized !== null && $normalized !== MarketplaceChannelOrderOpsBucket::BUCKET_ALL) {
                    $opsBuckets[] = $normalized;
                    $tokens[] = $normalized;
                }
            }
        }

        if (filled($legacySellPost)) {
            $mode = 'legacy_and';
            $sellPosts[] = $legacySellPost;
            $tokens[] = $legacySellPost;
        }

        return [
            'mode' => $mode,
            'tokens' => array_values(array_unique($tokens)),
            'ops_buckets' => $opsBuckets,
            'sell_posts' => $sellPosts,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function applyToOrdersQuery(Builder $query, array $filters, string $channelFilter, bool $skipOpsBucket): void
    {
        if ($skipOpsBucket) {
            return;
        }

        $resolution = $filters['list_status'] ?? null;
        if (! is_array($resolution)) {
            return;
        }

        $mode = (string) ($resolution['mode'] ?? 'default');
        $opsBuckets = $resolution['ops_buckets'] ?? [];
        $sellPosts = $resolution['sell_posts'] ?? [];

        if ($mode === 'union') {
            $tokens = $resolution['tokens'] ?? [];
            if ($tokens === []) {
                return;
            }

            $query->where(function (Builder $outer) use ($tokens, $channelFilter): void {
                $first = true;
                foreach ($tokens as $token) {
                    $token = $this->normalizeToken($token);
                    if ($token === null) {
                        continue;
                    }
                    if ($this->isOpsToken($token)) {
                        $method = $first ? 'where' : 'orWhere';
                        $first = false;
                        $outer->{$method}(function (Builder $sub) use ($token, $channelFilter): void {
                            $this->opsBucket->applyOpsBucketFilter(
                                $sub,
                                $token,
                                $channelFilter,
                                false,
                            );
                        });

                        continue;
                    }
                    if ($this->isSellToken($token)) {
                        $method = $first ? 'where' : 'orWhere';
                        $first = false;
                        $outer->{$method}(function (Builder $sub) use ($token): void {
                            $this->applySellToken($sub, $token);
                        });
                    }
                }
                if ($first) {
                    $outer->whereRaw('1 = 0');
                }
            });

            return;
        }

        foreach ($opsBuckets as $bucket) {
            $this->opsBucket->applyOpsBucketFilter(
                $query,
                $bucket,
                $channelFilter,
                $this->preferCachedOpsBucketColumn($bucket),
            );
        }

        if ($mode === 'default' && $opsBuckets === []) {
            $legacyBucket = $filters['ops_bucket'] ?? null;
            if ($legacyBucket !== null && $legacyBucket !== MarketplaceChannelOrderOpsBucket::BUCKET_ALL) {
                $this->opsBucket->applyOpsBucketFilter(
                    $query,
                    (string) $legacyBucket,
                    $channelFilter,
                    $this->preferCachedOpsBucketColumn((string) $legacyBucket),
                );
            }
        }

        $fastPath = $this->sellPostOrderFilter->usesExpectedSellInvoiceFastPath();
        foreach ($sellPosts as $sellPost) {
            $this->sellPostOrderFilter->apply($query, $sellPost, $fastPath);
        }

    }

    public function usesAllBucketSort(array $filters, bool $skipOpsBucket): bool
    {
        if ($skipOpsBucket) {
            return false;
        }

        $resolution = $filters['list_status'] ?? null;
        if (! is_array($resolution)) {
            return false;
        }

        $mode = (string) ($resolution['mode'] ?? '');
        if ($mode === 'union') {
            return false;
        }

        $ops = $filters['ops_bucket'] ?? null;
        $sellPost = $filters['sell_post'] ?? null;

        return $ops === MarketplaceChannelOrderOpsBucket::BUCKET_ALL
            && blank($sellPost);
    }

    /**
     * True for the "Perlu Scan" tab and for a Filters choice of that status alone: the list then shows the
     * longest wait first.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listsOnlyWaitingForScan(array $filters, bool $skipOpsBucket): bool
    {
        if ($skipOpsBucket) {
            return false;
        }

        $resolution = $filters['list_status'] ?? null;

        return is_array($resolution)
            && ($resolution['tokens'] ?? []) === [MarketplaceChannelOrderOpsBucket::BUCKET_NEED_AWB_PRINT];
    }

    private function requestHasStatusParam(Request $request): bool
    {
        return $request->query->has(self::QUERY_KEY);
    }

    /**
     * @return list<string>
     */
    private function parseStatusTokens(Request $request): array
    {
        $raw = $request->query(self::QUERY_KEY);
        $parts = [];
        if (is_array($raw)) {
            foreach ($raw as $item) {
                if (is_string($item) && str_contains($item, ',')) {
                    foreach (explode(',', $item) as $segment) {
                        $parts[] = $segment;
                    }
                } else {
                    $parts[] = $item;
                }
            }
        } elseif (is_string($raw) && $raw !== '') {
            $parts = explode(',', $raw);
        }

        $normalized = [];
        foreach ($parts as $part) {
            $token = $this->normalizeToken($part);
            if ($token !== null) {
                $normalized[] = $token;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @param  list<string>  $tokens
     * @return array{ops_buckets: list<string>, sell_posts: list<string>}
     */
    private function splitTokens(array $tokens): array
    {
        $ops = [];
        $sell = [];
        foreach ($tokens as $token) {
            if ($this->isOpsToken($token)) {
                $ops[] = $token;
            } elseif ($this->isSellToken($token)) {
                $sell[] = $this->sellPostFilterValue($token) ?? $token;
            }
        }

        return ['ops_buckets' => $ops, 'sell_posts' => $sell];
    }

    private function normalizeToken(mixed $value): ?string
    {
        $token = strtolower(trim((string) $value));
        if ($token === '') {
            return null;
        }

        if ($token === 'posted') {
            return self::SELL_POSTED;
        }

        if (in_array($token, MarketplaceChannelOrderOpsBucket::ALLOWED, true)) {
            if ($token === MarketplaceChannelOrderOpsBucket::BUCKET_ALL) {
                return null;
            }

            return $token;
        }

        if (in_array($token, self::SELL_TOKENS, true)) {
            return $token;
        }

        if (in_array($token, OmnichannelSellPostOrderFilter::ALLOWED, true)) {
            return $token;
        }

        return null;
    }

    private function isOpsToken(string $token): bool
    {
        return in_array($token, MarketplaceChannelOrderOpsBucket::ALLOWED, true)
            && $token !== MarketplaceChannelOrderOpsBucket::BUCKET_ALL;
    }

    private function isSellToken(string $token): bool
    {
        return in_array($token, self::SELL_TOKENS, true)
            || in_array($token, OmnichannelSellPostOrderFilter::ALLOWED, true);
    }

    private function sellPostFilterValue(string $token): ?string
    {
        return match ($token) {
            self::SELL_POSTED => self::SELL_POSTED,
            self::SELL_NATIVE_POSTED => OmnichannelSellPostOrderFilter::FILTER_NATIVE_POSTED,
            self::SELL_LINKED => OmnichannelSellPostOrderFilter::FILTER_LINKED,
            self::SELL_ELIGIBLE => OmnichannelSellPostOrderFilter::FILTER_ELIGIBLE,
            self::SELL_BLOCKED => OmnichannelSellPostOrderFilter::FILTER_BLOCKED,
            self::SELL_JUBELIO_QUEUE => self::SELL_JUBELIO_QUEUE,
            default => OmnichannelSellPostOrderFilter::normalize($token),
        };
    }

    /**
     * @param  Builder<\App\Models\MarketplaceChannelOrder>  $query
     */
    private function applySellToken(Builder $query, string $token): void
    {
        $fastPath = $this->sellPostOrderFilter->usesExpectedSellInvoiceFastPath();

        if ($token === self::SELL_POSTED) {
            $query->where('marketplace_channel_orders.posted_transaction_id', '>', 0);

            return;
        }

        if ($token === self::SELL_JUBELIO_QUEUE) {
            $this->sellPostOrderFilter->applyJubelioQueue($query, $fastPath);

            return;
        }

        $sellPost = $this->sellPostFilterValue($token);
        if ($sellPost !== null && $sellPost !== self::SELL_POSTED && $sellPost !== self::SELL_JUBELIO_QUEUE) {
            $this->sellPostOrderFilter->apply($query, $sellPost, $fastPath);
        }
    }

    private function preferCachedOpsBucketColumn(?string $opsBucket): bool
    {
        if ($opsBucket !== MarketplaceChannelOrderOpsBucket::BUCKET_UNPROCESSED) {
            return false;
        }

        return Schema::hasTable('marketplace_channel_orders')
            && Schema::hasColumn('marketplace_channel_orders', 'ops_bucket_code');
    }
}
