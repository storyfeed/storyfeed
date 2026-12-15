<?php

namespace Storyfeed\Diagnostics\Checks;

use Illuminate\Database\Eloquent\Model;
use Storyfeed\Diagnostics\Finding;
use Storyfeed\FeedHeadline;
use Storyfeed\StoryfeedManager;
use Storyfeed\Support\Feedables;
use Storyfeed\Support\MorphResolver;
use Throwable;

/**
 * A headline template that repeats a word of the label it names through
 * `:object`: "booked :object" over "Booking #3121" reads "booked Booking
 * #3121", and "delivered invoice :object" over "Invoice INV-0042" reads
 * "delivered invoice Invoice INV-0042". The label owns its type word, since
 * it also appears with no template around it, so the template never repeats
 * it.
 *
 * Words are compared by a simple stem: lower case, `-ies` and `-ied` read
 * as `-y`, then one trailing `-ing`, `-ed` or `-s` stripped, then a trailing
 * `-y`, and stems shorter than three letters ignored. So `book`, `booked`
 * and `Booking` are one stem, as are `delivered` and `Delivery`, `replied`
 * and `Reply`, `body` and `Bodies`, and "on" never matches.
 *
 * Read from the declared grammar, not from recorded rows. A type is checked
 * only when its label can be read without the database (a blank instance
 * whose `toFeed()` runs no query), or from its first record when one exists.
 * A type labelled neither way is skipped, as are closures and wildcard keys.
 */
class LabelEcho extends Check
{
    /** @var array<string, string|null> label by object type */
    protected array $labels = [];

    public function __construct(protected Feedables $feedables) {}

    public function name(): string
    {
        return 'echo';
    }

    public function run(StoryfeedManager $storyfeed): iterable
    {
        $grammar = [...$storyfeed->registeredGrammar(), ...array_combine(
            array_map(fn (string $key) => "actorless:{$key}", array_keys($storyfeed->registeredActorlessGrammar())),
            $storyfeed->registeredActorlessGrammar(),
        )];

        foreach ($grammar as $registryKey => $entry) {
            $key = str_replace('actorless:', '', $registryKey);
            $template = $entry instanceof FeedHeadline ? $entry->toTemplate() : $entry;
            $dot = strrpos($key, '.');

            if (! is_string($template) || $dot === false || ! str_contains($template, ':object')) {
                continue;
            }

            [$type, $verb] = [substr($key, 0, $dot), substr($key, $dot + 1)];

            if ($type === '*' || ($label = $this->label($type)) === null) {
                continue;
            }

            $labelStems = array_flip(self::stems($label));

            // Role tokens are the label's, not the template's words.
            foreach (self::words((string) preg_replace('/:[a-z]+/', ' ', $template)) as $word) {
                $stem = self::stem($word);

                if (! isset($labelStems[$stem])) {
                    continue;
                }

                yield $this->finding($registryKey !== $key, $key, $template, $word, $label, $verb !== '*' && self::stem($verb) === $stem);

                break;
            }
        }
    }

    protected function finding(bool $actorless, string $key, string $template, string $word, string $label, bool $isVerb): Finding
    {
        $fix = $isVerb
            ? "The repeated word is the verb, which can't move: use the kind-only headline instead, naming the record by its kind in place of `:object` and leading the body with its label."
            : "Remove `{$word}` from the template: the label already says it (`".trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/(?<!:)\b'.preg_quote($word, '/').'\b\s*/i', '', $template))).'`).';

        return Finding::warning(
            'echo.label',
            ($actorless ? 'Actorless headline' : 'Headline')." `{$key}` (`{$template}`) repeats `{$word}` from the label it names, "
            ."`{$label}`, so it reads twice in every row. {$fix}",
            ['key' => $key, 'template' => $template, 'word' => $word, 'label' => $label],
        );
    }

    /** A label for the type: a blank instance's when it needs no query, else its first record's. */
    protected function label(string $type): ?string
    {
        if (array_key_exists($type, $this->labels)) {
            return $this->labels[$type];
        }

        $class = MorphResolver::classFor($type);

        if ($class === null || ! is_a($class, Model::class, true) || ! $this->feedables->isFeedable($class)) {
            return $this->labels[$type] = null;
        }

        return $this->labels[$type] = $this->blankLabel($class) ?? $this->sampleLabel($class);
    }

    /** @param  class-string<Model>  $class */
    protected function blankLabel(string $class): ?string
    {
        try {
            $model = new $class;
            $label = null;
            $queries = $model->getConnection()->pretend(function () use ($model, &$label) {
                $label = $this->feedables->toFeed($model)->label;
            });
        } catch (Throwable) {
            return null;
        }

        return $queries === [] && self::stems((string) $label) !== [] ? $label : null;
    }

    /** @param  class-string<Model>  $class */
    protected function sampleLabel(string $class): ?string
    {
        try {
            $model = $class::query()->first();
            $label = $model === null ? null : $this->feedables->toFeed($model)->label;
        } catch (Throwable) {
            return null;
        }

        return $label !== null && self::stems($label) !== [] ? $label : null;
    }

    /** @return list<string> */
    protected static function words(string $text): array
    {
        preg_match_all('/[a-z]+/', strtolower($text), $matches);

        return $matches[0];
    }

    /** @return list<string> */
    protected static function stems(string $text): array
    {
        return array_values(array_filter(array_map(self::stem(...), self::words($text)), fn (string $stem) => strlen($stem) >= 3));
    }

    protected static function stem(string $word): string
    {
        $word = strtolower($word);

        // `replies` and `replied` read as `reply`, before any other suffix.
        foreach (['ies', 'ied'] as $suffix) {
            if (str_ends_with($word, $suffix) && strlen($word) > 4) {
                $word = substr($word, 0, -3).'y';
            }
        }

        foreach (['ing', 'ed', 's'] as $suffix) {
            if (str_ends_with($word, $suffix) && strlen($word) > strlen($suffix) + 2) {
                $word = substr($word, 0, -strlen($suffix));

                break;
            }
        }

        // A trailing `-y` joins `delivery` to `deliver`, and `reply` to `replied`.
        return str_ends_with($word, 'y') && strlen($word) > 3 ? substr($word, 0, -1) : $word;
    }
}
