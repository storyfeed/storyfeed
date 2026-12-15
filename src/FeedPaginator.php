<?php

namespace Storyfeed;

use Closure;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Pagination\Paginator;
use Storyfeed\Concerns\CarriesFeedKeys;
use Storyfeed\Payload\FeedPage;
use Storyfeed\Support\FeedCursor;
use Storyfeed\Support\FeedItem;

/**
 * Laravel cursor pagination in both directions: the nodes in `data`,
 * plus `payload_version` and `sync_token`.
 *
 * @extends CursorPaginator<int, FeedItem>
 */
class FeedPaginator extends CursorPaginator
{
    use CarriesFeedKeys;

    /**
     * The page as the read built it: already in reading order and never cut
     * to the page size, since a page also carries its moments.
     *
     * @param  iterable<int, FeedItem>  $items
     */
    protected function setItems($items)
    {
        $this->items = collect($items)->values();
    }

    protected ?FeedCursor $nextFeedCursor;

    protected ?FeedCursor $prevFeedCursor;

    // Keep feed resolution separate from Eloquent's parameter-decoding resolver.
    protected static ?Closure $feedCursorResolver = null;

    /** @internal */
    public function __construct(FeedPage $page, int $perPage, ?Cursor $cursor = null, string $cursorName = 'cursor')
    {
        $this->nextFeedCursor = FeedCursor::fromEncoded($page->nextCursor());
        $this->prevFeedCursor = FeedCursor::fromEncoded($page->prevCursor());
        $this->carryFeedKeys($page);

        // The page is already in reading order; a backward cursor would make Laravel turn it round again.
        if ($cursor?->pointsToPreviousItems()) {
            $cursor = new FeedCursor($cursor->encode());
        }

        parent::__construct(collect($page->transported())->map(FeedItem::of(...)), $perPage, $cursor, [
            'path' => Paginator::resolveCurrentPath(),
            'cursorName' => $cursorName,
        ]);

        $this->hasMore = $this->nextFeedCursor !== null;
    }

    public static function resolveCurrentCursor($cursorName = 'cursor', $default = null)
    {
        if (static::$feedCursorResolver !== null) {
            return (static::$feedCursorResolver)($cursorName);
        }

        return FeedCursor::fromEncoded(request()->input($cursorName)) ?? $default;
    }

    public static function currentCursorResolver(Closure $resolver): void
    {
        static::$feedCursorResolver = $resolver;
    }

    public function nextCursor(): ?Cursor
    {
        return $this->nextFeedCursor;
    }

    /** Null on the first page; from the second on, the cursor that pages back towards newer items. */
    public function previousCursor(): ?Cursor
    {
        return $this->prevFeedCursor;
    }

    public function hasMorePages(): bool
    {
        return $this->hasMore;
    }

    public function onFirstPage(): bool
    {
        // Laravel's simple views use this to disable the previous-page link.
        return $this->previousCursor() === null;
    }
}
