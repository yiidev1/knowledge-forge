<?php

declare(strict_types=1);

namespace App\Training\Console;

use App\Training\Infrastructure\DbCallRecordingRepository;
use App\Shared\Domain\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function count;
use function sprintf;

/**
 * Training call recordings retention: deletes recordings (file and row) started more than
 * AI_TRAINING_RECORDING_RETENTION_DAYS days ago. 0 (the default) = keep everything: nothing is deleted. Nothing runs
 * this on its own — the owner schedules it once a retention period is approved. `--dry-run` only lists.
 */
#[AsCommand(name: 'kf:ai-training:recordings:prune', description: 'Delete training call recordings older than AI_TRAINING_RECORDING_RETENTION_DAYS (0 = keep all).')]
final class PruneCallRecordingsCommand extends Command
{
    public function __construct(
        private readonly DbCallRecordingRepository $recordings,
        private readonly ClockInterface $clock,
        private readonly int $retentionDays = 0,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'List what would be deleted; delete nothing.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->retentionDays <= 0) {
            $output->writeln('AI_TRAINING_RECORDING_RETENTION_DAYS is 0: every recording is kept. Nothing deleted.');

            return Command::SUCCESS;
        }

        $before = $this->clock->now()->modify('-' . $this->retentionDays . ' days');
        $dry = (bool) $input->getOption('dry-run');
        $deleted = 0;

        do {
            $batch = $this->recordings->startedBefore($before, 200);

            foreach ($batch as $recording) {
                if ($dry) {
                    $output->writeln(sprintf('would delete %s (attempt %d, call %d, %s)', $recording->fileName, $recording->attemptId, $recording->call, $recording->startedAt->format('Y-m-d H:i')));
                    continue;
                }

                if ($this->recordings->delete($recording)) {
                    $deleted++;
                }
            }
        } while (!$dry && count($batch) === 200);

        $output->writeln($dry ? 'Dry run: nothing deleted.' : sprintf('%d recording(s) deleted (older than %d days).', $deleted, $this->retentionDays));

        return Command::SUCCESS;
    }
}
