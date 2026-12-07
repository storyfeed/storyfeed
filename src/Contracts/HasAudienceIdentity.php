<?php

namespace Storyfeed\Contracts;

/**
 * A model that shows an audience feed (`FeedBuilder::audience()`) only what
 * it opts into. Wherever such a model appears on an audience feed (a role,
 * a group sample, the page's entity map), its type, id, label, link and data
 * are replaced by the identity returned here: `['label' => 'Your technician',
 * 'id' => 'tech-1', 'media' => [...]]`, every key optional. Returning null
 * replaces it with the audience's fallback, or with no entity at all.
 *
 * Models that do not implement this pass through an audience feed unchanged.
 */
interface HasAudienceIdentity
{
    /**
     * @return array{label?: string|null, id?: int|string|null, media?: array<string, mixed>|null}|null
     */
    public function feedIdentityFor(string $audience): ?array;
}
