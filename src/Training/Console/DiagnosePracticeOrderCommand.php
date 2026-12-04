<?php

declare(strict_types=1);

namespace App\Training\Console;

use App\OrderTesting\Application\Comparison\OrderNormalizer;
use App\OrderTesting\Application\DemoOrderDirectory;
use App\OrderTesting\Application\DemoOrderDocument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;
use Yiisoft\Yii\Console\ExitCode;

use function count;
use function filemtime;
use function file_get_contents;
use function gmdate;
use function is_array;
use function is_readable;
use function sprintf;

/**
 * READ-ONLY diagnosis of "Awaiting Practice Order" for one AI training attempt.
 *
 * Prints what Finish Training relies on — the training attempt, the practice attempt the Practice Order
 * link opened and its time window, every other practice attempt open on the same order, the demo-order
 * folder and the files in it for this order (each parsed as the import would), and the demo orders
 * already stored. Imports nothing and writes nothing; no customer or payment detail is printed.
 *
 *   ./yii kf:ai-training:diagnose-practice <attempt id from the session URL>
 */
#[AsCommand(name: 'kf:ai-training:diagnose-practice', description: 'Read-only: why an AI training attempt is still awaiting its Practice Order.')]
final class DiagnosePracticeOrderCommand extends Command
{
    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly DemoOrderDirectory $directory,
        private readonly OrderNormalizer $normalizer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('attempt', InputArgument::REQUIRED, 'The 32-character id at the end of the training session URL.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = (string) $input->getArgument('attempt');
        $t = (new Query($this->connection))->from('{{%ai_training_attempts}}')->where(['public_id' => $id])->one();

        if (!is_array($t)) {
            $output->writeln('<error>No training attempt with that id.</error>');

            return ExitCode::DATAERR;
        }

        $store = (int) $t['account_id'];
        $order = (int) $t['source_order_id'];
        $output->writeln(sprintf('Server time (UTC): %s', gmdate('Y-m-d H:i:s')));
        $output->writeln(sprintf('Training attempt: store %d, order #%d, status %s, call %s, practice attempt %s', $store, $order, $t['status'], $t['call_status'], $t['practice_attempt_id'] ?? 'NONE (Practice Order never opened from the session)'));

        $output->writeln("\nPractice attempts on this order (newest first):");
        foreach ((new Query($this->connection))->from('{{%order_testing_attempts}}')->where(['store_source_id' => $store, 'source_order_id' => $order])->orderBy(['id' => SORT_DESC])->limit(10)->all() as $a) {
            if (is_array($a)) {
                $output->writeln(sprintf('  #%d %s %s/%s  open %s → %s UTC  matched demo %s%s', $a['id'], $a['status'], $a['initiated_by_type'], $a['initiated_by_id'], $a['started_at'], $a['expires_at'], $a['matched_demo_order_id'] ?? '-', (string) $a['id'] === (string) ($t['practice_attempt_id'] ?? '') ? '   ← this training' : ''));
            }
        }

        $status = $this->directory->resolve();
        $output->writeln("\nDemo-order folder: " . ($status->isUsable() ? (string) $status->path : '<error>NOT USABLE: ' . $status->problem . '</error>'));

        if ($status->isUsable()) {
            $files = $this->directory->filesIn((string) $status->path);
            $mine = 0;
            $output->writeln(sprintf('  %d file(s) in total; for order #%d:', count($files), $order));

            foreach ($files as $file) {
                if ($file->sourceOrderId !== $order) {
                    continue;
                }

                ++$mine;
                $path = (string) $status->path . '/' . $file->basename;
                $contents = is_readable($path) ? (string) file_get_contents($path) : '';
                $mtime = @filemtime($path);
                $doc = DemoOrderDocument::parse($file, $contents, $mtime === false ? null : $mtime, $this->normalizer);
                $output->writeln(sprintf(
                    '  %s  written %s UTC  %s',
                    $file->basename,
                    $mtime === false ? '?' : gmdate('Y-m-d H:i:s', $mtime),
                    $doc->order === null
                        ? 'REFUSED: ' . $doc->refusal
                        : sprintf('store %d, created %s UTC', $doc->order->storeSourceId, $doc->order->orderCreatedAt === null ? '?' : gmdate('Y-m-d H:i:s', $doc->order->orderCreatedAt)),
                ));
            }

            if ($mine === 0) {
                $output->writeln('  NONE — no submitted Practice Order for this order has reached the folder.');
            }
        }

        $output->writeln("\nDemo orders stored for this order:");
        $rows = (new Query($this->connection))->from('{{%order_testing_demo_orders}}')->where(['store_source_id' => $store, 'source_order_id' => $order])->orderBy(['id' => SORT_DESC])->limit(10)->all();

        foreach ($rows as $d) {
            if (is_array($d)) {
                $output->writeln(sprintf('  demo %s  created %s UTC  imported %s  linked to practice attempt %s', $d['demo_order_id'], $d['order_created_at'] === null ? '?' : gmdate('Y-m-d H:i:s', (int) $d['order_created_at']), $d['imported_at'] ?? '?', $d['matched_attempt_id'] ?? 'NONE'));
            }
        }

        if ($rows === []) {
            $output->writeln('  NONE');
        }

        return ExitCode::OK;
    }
}
