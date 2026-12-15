<?php

namespace Storyfeed\Payload;

use Illuminate\Support\Collection;
use Storyfeed\Support\FeedItem;

/**
 * One page of the feed on its way out: the nodes, the cursor that follows
 * them and the sync token they were read under. `get()` hands back its
 * nodes as a collection; the paginators carry all three.
 *
 * The cursor is opaque to consumers; its internals may change freely.
 *
 * @internal
 */
final class FeedPage
{
    /** @var array<int, array<string, mixed>>|null */
    protected ?array $presentedItems = null;

    /** @var array<string, array{link: array<string, mixed>|null, media: array<string, mixed>}> */
    protected array $mediaMap = [];

    /** @var array<string, array<string, mixed>> */
    protected array $entityMap = [];

    /** Whether entities travel whole (#253), or null for `storyfeed.payload.inline_entities`. */
    protected ?bool $inlineEntities = null;

    /** Whether entities carry `link` and `media` (#253), or null for `storyfeed.payload.inline_media`. */
    protected ?bool $inlineMedia = null;

    /**
     * @param  Collection<int, GroupSlice>  $slices  page items, already ordered
     */
    public function __construct(
        protected Collection $slices,
        protected ?string $nextCursor,
        protected NodePresenter $presenter,
        protected ?string $syncToken = null,
        protected ?string $prevCursor = null,
    ) {}

    /**
     * The page's items before they are presented.
     *
     * @return Collection<int, GroupSlice>
     */
    public function slices(): Collection
    {
        return $this->slices;
    }

    /**
     * This page with other items, its cursors and sync token kept.
     *
     * @param  Collection<int, GroupSlice>  $slices
     */
    public function withSlices(Collection $slices): self
    {
        return new self($slices, $this->nextCursor, $this->presenter, $this->syncToken, $this->prevCursor);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function items(): array
    {
        if ($this->presentedItems !== null) {
            return $this->presentedItems;
        }

        // One identity map per build, seeded with everything this page holds,
        // so a resolver's first $context->model() loads its whole class at
        // once. Each page builds once; distinct pages never share models.
        $presenter = $this->presenter->forPage($this->slices);

        $this->presentedItems = $this->slices
            ->map(fn (GroupSlice $slice) => $presenter->node($slice))
            ->values()
            ->all();
        $this->mediaMap = $presenter->mediaMap();
        $this->entityMap = $presenter->entityMap();

        return $this->presentedItems;
    }

    /**
     * The page's media map (#242): each distinct `{link, media}` pair its
     * entities carry, keyed by the `media_ref` they name it by.
     *
     * @return array<string, array{link: array<string, mixed>|null, media: array<string, mixed>}>
     */
    public function media(): array
    {
        $this->items();

        return $this->mediaMap;
    }

    /**
     * The page's entity map (#246): each distinct entity, whole, keyed by
     * the `entity_ref` its inline copies carry.
     *
     * @return array<string, array<string, mixed>>
     */
    public function entities(): array
    {
        $this->items();

        return $this->entityMap;
    }

    /**
     * How this page travels (#253): a read's own inlineEntities() and
     * inlineMedia(), with null leaving each to its config key.
     */
    public function transport(?bool $entities, ?bool $media): static
    {
        $this->inlineEntities = $entities;
        $this->inlineMedia = $media;

        return $this;
    }

    /** Whether this page's entities travel whole: the read's choice, else the config. */
    public function inlinesEntities(): bool
    {
        return $this->inlineEntities ?? self::inlineEntities();
    }

    /** Whether this page's entities carry `link` and `media`: the read's choice, else the config. */
    public function inlinesMedia(): bool
    {
        return $this->inlineMedia ?? self::inlineMedia();
    }

    /**
     * The page's items as they travel in a paginator or page(). By default
     * every entity is inline and whole. With inline entities off, each is a
     * `{type, id, entity_ref}` stub and the page's `entities` map holds it
     * whole, its `link` and `media` included, so the media map has nothing
     * left to carry. Otherwise, with inline media off, each entity leaves
     * out the `link` and `media` its `media_ref` names.
     *
     * @return array<int, array<string, mixed>>
     */
    public function transported(): array
    {
        $items = $this->items();

        if (! $this->inlinesEntities()) {
            return array_map(self::stub(...), $items);
        }

        return $this->inlinesMedia()
            ? $items
            : array_map(self::strip(...), $items);
    }

    /**
     * The media map as it travels: filled only when entities travel whole
     * without their `link` and `media`. With them inline it would repeat
     * them, and with entities stubbed the entity map carries them.
     *
     * @return array<string, array{link: array<string, mixed>|null, media: array<string, mixed>}>
     */
    public function transportedMedia(): array
    {
        return $this->inlinesEntities() && ! $this->inlinesMedia() ? $this->media() : [];
    }

    /**
     * The entity map as it travels: filled only when entities are stubbed.
     *
     * @return array<string, array<string, mixed>>
     */
    public function transportedEntities(): array
    {
        return $this->inlinesEntities() ? [] : $this->entities();
    }

    /** @internal whether a paginator's entities travel whole by default (#246) */
    public static function inlineEntities(): bool
    {
        return config('storyfeed.payload.inline_entities', true) !== false;
    }

    /** @internal whether a paginator's entities carry `link` and `media` by default (#242) */
    public static function inlineMedia(): bool
    {
        return config('storyfeed.payload.inline_media', true) !== false;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function stub(array $value): array
    {
        if (is_string($value['entity_ref'] ?? null) && array_key_exists('type', $value)) {
            return ['type' => $value['type'], 'id' => $value['id'] ?? null, 'entity_ref' => $value['entity_ref']];
        }

        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = self::stub($child);
            }
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function strip(array $value): array
    {
        if (is_string($value['media_ref'] ?? null) && array_key_exists('media', $value) && array_key_exists('type', $value)) {
            unset($value['link'], $value['media']);
        }

        foreach ($value as $key => $child) {
            if (is_array($child)) {
                $value[$key] = self::strip($child);
            }
        }

        return $value;
    }

    /**
     * The page's items as FeedItem readers.
     *
     * @return Collection<int, FeedItem>
     */
    public function collect(): Collection
    {
        return collect($this->items())->map(FeedItem::of(...));
    }

    public function nextCursor(): ?string
    {
        return $this->nextCursor;
    }

    /** The cursor that pages backward from the first item, or null on a feed's first page. */
    public function prevCursor(): ?string
    {
        return $this->prevCursor;
    }

    /**
     * Opaque, cursor-grained: store it; when a later page's token differs,
     * settled history was rewritten — drop ALL accumulated nodes and
     * refetch. Null until the first rewrite ever.
     */
    public function syncToken(): ?string
    {
        return $this->syncToken;
    }
}
