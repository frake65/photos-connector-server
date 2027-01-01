<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Command;

use OCA\ApplePhotosConnector\Db\FileCheckRepository;
use OCA\ApplePhotosConnector\Service\FileCheckFilter;
use OCA\ApplePhotosConnector\Service\FileCheckService;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

final class FilesExcludeCommand extends FilesCommand {
    public function __construct(private FileCheckRepository $checks, private FileCheckService $service) {
        parent::__construct('apple-photos-connector:files:exclude');
    }

    protected function configure(): void {
        $this->setDescription('Keep imports from uploading photos again whose last check was "missing", or allow it again')->addFilterOptions()
            ->addOption('asset', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this asset ID, as shown by files:list (repeatable)')
            ->addOption('undo', null, InputOption::VALUE_NONE, 'Allow the import of excluded photos again')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be changed')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $json = $this->json($input);
        $undo = (bool)$input->getOption('undo');
        $dryRun = (bool)$input->getOption('dry-run');
        $filter = FileCheckFilter::from($input->getOption('user'), $input->getOption('source'),
            $undo ? FileCheckFilter::EXCLUDED : FileCheckService::MISSING, null, $input->getOption('asset'));
        $count = $this->checks->count($filter);
        if ($count > 0 && !$dryRun && !$input->getOption('force')) {
            if ($json || !$input->isInteractive()) { throw new \InvalidArgumentException('Use --force to proceed without confirmation, or --dry-run'); }
            $question = new ConfirmationQuestion($undo
                ? "Allow the import of $count excluded photos again? [y/N] "
                : "Search again for $count missing files and exclude those that are gone from future imports? [y/N] ", false);
            if (!$this->getHelper('question')->ask($input, $output, $question)) { return self::SUCCESS; }
        }
        $onResult = static function (array $row, string $outcome) use ($output, $json, $dryRun): void {
            if ($json) { return; }
            $label = match ($outcome) {
                'excluded' => $dryRun ? 'would exclude' : 'excluded',
                'readmitted' => $dryRun ? 'would allow' : 'allowed',
                default => "unchanged: $outcome",
            };
            $output->writeln("[$label] #{$row['id']} {$row['user_id']}: " . ($row['path'] ?? $row['filename']), OutputInterface::OUTPUT_RAW);
        };
        $result = $undo ? $this->service->readmit($filter, $dryRun, onResult: $onResult) : $this->service->exclude($filter, $dryRun, onResult: $onResult);
        unset($result['next']);
        if ($json) { $this->writeJson($output, $result + ['dryRun' => $dryRun]); return self::SUCCESS; }
        foreach ($result as $name => $value) { $output->writeln("$name: $value"); }
        return self::SUCCESS;
    }
}
