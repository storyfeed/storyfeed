<?php

namespace Storyfeed\Diagnostics;

use Storyfeed\Contracts\DiagnosticCheck;
use Storyfeed\StoryfeedManager;
use Storyfeed\Support\SchemaState;
use Throwable;

/**
 * Runs the checks and collects a Report.
 *
 * The check list is a property rather than a hardcoded sequence so an app can
 * add its own (`Storyfeed::checks([...])`) — the same registry shape as every
 * other extension point here.
 *
 * A check that throws is reported as a finding rather than taking the run down.
 * That rule is paid for: a check once queried the column whose absence it
 * existed to report, so a real schema drift crashed the diagnosis instead of
 * naming it. A diagnostic that dies on the condition it diagnoses is worse
 * than none.
 */
class Doctor
{
    /** @var list<class-string<DiagnosticCheck>> */
    public const DEFAULT_CHECKS = [
        Checks\Tables::class,
        Checks\Columns::class,
        Checks\References::class,
        Checks\Recording::class,
        Checks\SnapshotCompile::class,
        Checks\Maintenance::class,
        Checks\Coverage::class,
        Checks\ActorlessCoverage::class,
        Checks\ReflexiveRoles::class,
        Checks\SingularTokens::class,
        Checks\AggregateCoverage::class,
        Checks\AggregateTokens::class,
        Checks\VerblessAxis::class,
        Checks\VerbDrift::class,
        Checks\FeedCoverage::class,
        Checks\HashLengths::class,
        Checks\SnapshotShapes::class,
        Checks\Backlog::class,
        Checks\Ungrouped::class,
        Checks\FeedStale::class,
        Checks\ManifestStale::class,
        Checks\UnwiredSurface::class,
        Checks\Entities::class,
        Checks\Links::class,
        Checks\GuessedLabels::class,
        Checks\RemovalVerbs::class,
        Checks\Hydration::class,
        Checks\Body::class,
        Checks\ModelGaps::class,
        Checks\MediaSlots::class,
        Checks\Parties::class,
        Checks\Participants::class,
        Checks\Ancestors::class,
        Checks\Dangling::class,
        Checks\DanglingClaims::class,
        Checks\InheritedDeletes::class,
        Checks\Retention::class,
        Checks\KeepLatest::class,
        Checks\RoleConstraints::class,
        Checks\RequestActions::class,
        Checks\Listeners::class,
        Checks\Idempotency::class,
    ];

    /**
     * The checks that read core's tables, skipped for an app that declared
     * Storyfeed::withoutStorage(): one reports the missing tables, the other
     * reads the scheduled runs' history from them. Every other check guards
     * its own reads, so grammar, stories, links and an app's own checks still
     * run.
     *
     * @var list<class-string<DiagnosticCheck>>
     */
    public const STORAGE_CHECKS = [
        Checks\Tables::class,
        Checks\Maintenance::class,
    ];

    /** @param list<DiagnosticCheck> $checks */
    public function __construct(
        protected array $checks,
    ) {}

    /** @param list<string> $only check names to run; empty runs all */
    public function run(StoryfeedManager $storyfeed, array $only = []): Report
    {
        $findings = $this->unknownNames($only);
        $completed = [];
        $failed = [];

        foreach ($this->checks as $check) {
            if ($only !== [] && ! in_array($check->name(), $only, true)) {
                continue;
            }

            if (! $storyfeed->usesStorage() && in_array($check::class, self::STORAGE_CHECKS, true)) {
                continue;
            }

            try {
                foreach ($check->run($storyfeed) as $finding) {
                    $findings[] = $finding;
                }
                $completed[] = $check->name();
            } catch (Throwable $e) {
                $failed[] = $check->name();
                $findings[] = Finding::error(
                    'doctor.check_failed',
                    "Check `{$check->name()}` threw ".$e::class.': '.$e->getMessage()
                    .' — the other checks still ran, but this one told you nothing.'
                    .($this->referencesMisshapen() ? ' Reference columns are still in the pre-0.13 shape; see `references.shape`.' : ''),
                    ['check' => $check->name(), 'exception' => $e::class],
                );
            }
        }

        return (new Acknowledgments)->apply(
            $findings,
            array_values(array_diff($completed, $failed)),
            config('storyfeed.doctor.acknowledgments', []),
        );
    }

    /**
     * A name in `--only=` that matches no registered check.
     *
     * WHY A FINDING AND NOT A THROW. `--only=grammer` used to run nothing and
     * report nothing, which reads as a clean bill of health: an app gating CI
     * on `--only=` gets a green build from a check that never ran — the same
     * vacuous pass the testing helpers refuse by design, sitting in the
     * diagnostic layer itself. But throwing is the wrong instrument here. The
     * registries this package guards are called once at boot with literals;
     * doctor() takes RUNTIME input that may already be whatever an operator
     * typed, and killing a scheduled health check is a worse bug than the one
     * being closed. That is the rule Doctor already lives by one level down: a
     * check that throws becomes a finding rather than taking the run with it.
     *
     * ERROR, and that is the whole fix. An Info leaves the build green and
     * the vacuous pass survives with a note attached — worse than before,
     * because now there is a line in the report that LOOKS like the system
     * noticed. It sits beside `doctor.check_failed` for the same reason: both
     * report doctor's own coverage going missing, and a run that did not check
     * looks exactly like a run that passed unless the exit code says so. It
     * was a Warning until 2026-09-10; `--fail-on=error` is the floor a
     * consumer adopts on day one, and a typo in `--only=` must trip it.
     *
     * The valid names are listed, the way the axis recipe error lists its known
     * tokens: a typo is most cheaply fixed by being shown the right spelling.
     *
     * @param  list<string>  $only
     * @return list<Finding>
     */
    protected function unknownNames(array $only): array
    {
        $known = $this->names();

        return array_values(array_map(
            fn (string $name) => Finding::error(
                'doctor.unknown_check',
                "No check is named `{$name}`, so `--only={$name}` ran nothing for it — a report that is "
                .'empty because nothing ran looks exactly like a clean one. Available checks: '
                .implode(', ', $known).'.',
                ['requested' => $name, 'available' => implode(', ', $known)],
            ),
            array_filter($only, fn (string $name) => ! in_array($name, $known, true)),
        ));
    }

    /**
     * Pre-0.13 reference columns make every tombstone join throw on
     * PostgreSQL, so a failed check names them rather than leaving the
     * reader to match the SQL error to its cause.
     */
    protected function referencesMisshapen(): bool
    {
        try {
            return SchemaState::misshapenReferences() !== [];
        } catch (Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    public static function storageCheckNames(): array
    {
        return array_map(fn (string $check) => app($check)->name(), self::STORAGE_CHECKS);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(fn (DiagnosticCheck $check) => $check->name(), $this->checks);
    }
}
