<?php

declare(strict_types=1);

namespace App\TrainingReports\Domain;

/**
 * A person's performance band in the reports — PROPOSED bands (see {@see PerformanceBands}), presentation only.
 * "No training" and "Insufficient data" are kept apart from the scored bands on purpose: a person who has not
 * trained, or has too few completed attempts, is never shown as a poor performer.
 */
enum PerformanceBand: string
{
    case Excellent = 'excellent';
    case Good = 'good';
    case NeedsImprovement = 'needs_improvement';
    case RequiresTraining = 'requires_training';
    case InsufficientData = 'insufficient';
    case NoTraining = 'no_training';

    public function label(): string
    {
        return match ($this) {
            self::Excellent => 'Excellent',
            self::Good => 'Good',
            self::NeedsImprovement => 'Needs Improvement',
            self::RequiresTraining => 'Requires Training',
            self::InsufficientData => 'Not enough attempts yet',
            self::NoTraining => 'No completed training',
        };
    }

    /** The badge modifier the admin stylesheet already has. */
    public function badge(): string
    {
        return match ($this) {
            self::Excellent => 'success',
            self::Good => 'info',
            self::NeedsImprovement => 'warning',
            self::RequiresTraining => 'error',
            self::InsufficientData, self::NoTraining => 'muted',
        };
    }

    public function isScored(): bool
    {
        return $this !== self::InsufficientData && $this !== self::NoTraining;
    }
}
