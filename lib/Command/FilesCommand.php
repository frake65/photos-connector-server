<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Command;

use OCA\ApplePhotosConnector\Service\FileCheckFilter;
use OCA\ApplePhotosConnector\Service\FileCheckService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Options and output shared by the file and album check commands. */
abstract class FilesCommand extends Command {
    protected function addFilterOptions(): static {
        return $this->addOption('user', 'u', InputOption::VALUE_REQUIRED, 'Only files of this user')
            ->addOption('source', null, InputOption::VALUE_REQUIRED, 'Only this source (UUID of the Mac or iPhone library)')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, 'Output format: plain or json', 'plain');
    }

    protected function addSelectionOptions(): static {
        return $this->addFilterOptions()
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'Only files whose last check has this status: '
                . implode(', ', [...FileCheckFilter::STATUSES, FileCheckFilter::PROBLEMS]))
            ->addOption('asset', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this asset ID, as shown by files:list (repeatable)');
    }

    protected function filter(InputInterface $input): FileCheckFilter {
        $option = static fn (string $name): mixed => $input->hasOption($name) ? $input->getOption($name) : null;
        return FileCheckFilter::from($option('user'), $option('source'), $option('status'), null, $option('asset'));
    }

    protected function json(InputInterface $input): bool {
        $format = $input->getOption('output');
        if (!in_array($format, ['plain', 'json'], true)) { throw new \InvalidArgumentException('Output format must be plain or json'); }
        return $format === 'json';
    }

    protected function writeJson(OutputInterface $output, array $data): void {
        $output->writeln(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    }

    /** Exit code 0 when every checked file is fine, 1 when problems remain. */
    protected function runChecks(InputInterface $input, OutputInterface $output, FileCheckService $service, string $mode, int $total): int {
        $json = $this->json($input);
        $progress = !$json && $output->isDecorated() ? new ProgressBar($output, $total) : null;
        $problems = [];
        $progress?->start();
        $result = $service->run($this->filter($input), $mode, onResult: function (array $row, array $result) use ($output, $json, $progress, &$problems): void {
            $line = ['asset' => (int)$row['id'], 'user' => $row['user_id'], 'path' => $row['path'], 'status' => $result['status'],
                'detail' => $result['detail'], 'foundPath' => $result['foundPath']];
            $fine = in_array($result['status'], [FileCheckService::OK, FileCheckFilter::EXCLUDED], true);
            if (!$fine && $json) { $problems[] = $line; }
            if (!$fine && !$json) {
                $progress?->clear();
                $output->writeln(self::describe($line), OutputInterface::OUTPUT_RAW);
                $progress?->display();
            }
            $progress?->advance();
        });
        $progress?->finish();
        $progress === null || $output->writeln('');
        if ($json) {
            $this->writeJson($output, ['processed' => $result['processed'], 'repaired' => $result['repaired'], 'counts' => $result['counts'], 'problems' => $problems]);
        } else {
            $output->writeln("Checked: {$result['processed']}");
            if ($mode === FileCheckService::RESCAN) { $output->writeln("References corrected: {$result['repaired']}"); }
            foreach ($result['counts'] as $status => $count) { $output->writeln("  $status: $count"); }
        }
        return $result['processed'] === $result['counts'][FileCheckService::OK] + $result['counts'][FileCheckFilter::EXCLUDED] ? self::SUCCESS : self::FAILURE;
    }

    protected static function describe(array $line): string {
        return "[{$line['status']}] #{$line['asset']} {$line['user']}: {$line['path']}"
            . ($line['foundPath'] === null ? '' : " -> {$line['foundPath']}")
            . ($line['detail'] === null ? '' : " ({$line['detail']})");
    }
}
