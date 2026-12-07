<?php

namespace Storyfeed\Exceptions;

use InvalidArgumentException;

/**
 * Thrown when a Feed class, or a call site entering one, is wrong.
 *
 * Every case here is a failure that would otherwise be SILENT and plausible: an
 * unscoped project feed, a subject bound to the wrong model, a call site
 * quietly rebinding the scope its class declared. None of them look like bugs
 * in a rendered feed, which is why they are exceptions rather than findings.
 */
class FeedMisconfigured extends InvalidArgumentException
{
    /**
     * A subject feed reached by NAME. There is no unscoped way to build one:
     * the subject is a constructor argument precisely so that PHP, rather than
     * this package, is what refuses.
     */
    public static function requiresArguments(string $feed, string $name): self
    {
        return new self(
            "Feed [{$feed}] takes constructor arguments, so it cannot be built from the name "
            ."'{$name}' alone — an unscoped build would render every row its allowlist admits, "
            .'which is what taking a subject exists to prevent. Enter it through its constructor: '
            .class_basename($feed).'::make($subject). Registering it by name is still worth doing: '
            .'that is what lets storyfeed:doctor check its verbs.'
        );
    }

    /**
     * The backstop for a hand-written feed. A generated one binds its subject
     * in scope(); a hand-written one that takes a project and never uses it is
     * an unscoped feed that LOOKS scoped at every call site — the failure this
     * layer exists to remove, wearing the layer's own clothes.
     */
    public static function unscoped(string $feed): self
    {
        return new self(
            "Feed [{$feed}] takes constructor arguments but its scope() binds no role, so nothing "
            .'it was given reaches the query — every call site would read as scoped while the feed '
            .'returned the whole table. Bind it: protected function scope(FeedBuilder $feed): void '
            .'{ $feed->context($this->project); }'
        );
    }

    /**
     * A declaration saying two things. The read path would apply the filter
     * and doctor would believe the word, and the person reading the feed
     * class could not tell which one the surface actually does.
     *
     * @param  list<string>  $patterns
     */
    public static function unrestrictedButFiltered(array $patterns): self
    {
        return new self(
            'unrestricted() was called on a feed that already declares only()/except() ('
            .implode(', ', $patterns).'). A feed is restricted or it is not: drop the verb '
            .'constraint if this really is the world feed, or drop unrestricted() if it is not. '
            .'Narrowing a declared-unrestricted feed at a call site is still fine — only the '
            .'declaration itself may not contradict itself.'
        );
    }

    /**
     * An audience feed with no allowlist. An external reader sees only the
     * verbs somebody chose for them; except() alone would show them every
     * verb recorded tomorrow.
     */
    public static function audienceUnrestricted(string $audience): self
    {
        return new self(
            "This feed is read by the [{$audience}] audience but declares no only() allowlist. "
            .'An audience feed shows an external reader exactly the verbs chosen for them: name them '
            .'with only([...]). except() alone is not enough, because a verb recorded tomorrow would '
            .'reach them without anyone deciding it should.'
        );
    }

    /**
     * Rebinding a Feed's scope at the call site.
     *
     * The verb allowlist is unwidenable for free — only(A) then only(B) is
     * A ∩ B — but role filters are single-slot assignments, so a second
     * involving() REPLACES the first. Scope has no narrowing property of its
     * own, so it gets a lock instead.
     */
    public static function scopeLocked(string $role, string $owner): self
    {
        return new self(
            "This feed's scope is bound by {$owner} (->{$role}()) and cannot be rebound at the "
            .'call site. Narrow it further — query(), only(), or another role — but the subject is '
            .'the feed\'s. Rebinding it would silently swap the scope a surface was built on, and '
            .'no allowlist protects you from that.'
        );
    }

    public static function notAFeed(string $class): self
    {
        return new self(
            "[{$class}] was registered as a feed but does not extend Storyfeed\\Feed."
        );
    }

    /**
     * A call only stored history can answer, on a source read in memory.
     * Ignoring it would return a feed the call was meant to narrow.
     */
    public static function unsupportedBySource(string $source, string $call): self
    {
        return new self(
            "The [{$source}] source cannot read {$call}: only the database source stores what it "
            .'reads. Filter by a role instead — actor(), object(), target(), context() — or read '
            .'the database.'
        );
    }

    /** members() on a source: its groups are formed in memory and leave nothing to page. */
    public static function membersBySource(string $source): self
    {
        return new self(
            "The [{$source}] source cannot read a group's members: only the database source stores "
            .'its groups. Read the database, or page the source in log() mode.'
        );
    }
}
