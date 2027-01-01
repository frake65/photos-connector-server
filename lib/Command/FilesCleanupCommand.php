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

final class FilesCleanupCommand extends FilesCommand {
    public function __construct(private FileCheckRepository $checks, private FileCheckService $service) {
        parent::__construct('apple-photos-connector:files:cleanup');
    }

    protected function configure(): void {
        $this->setDescription('Remove database entries of files whose last check was "missing", after searching for them again, or of abandoned uploads')->addFilterOptions()
            ->addOption('asset', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this asset ID, as shown by files:list (repeatable)')
            ->addOption('include-trash', null, InputOption::VALUE_NONE, 'Also remove entries of files that are in the trash')
            ->addOption('not-uploaded', null, InputOption::VALUE_NONE, 'Instead remove entries that were never uploaded and in no import for ' . FileCheckService::ABANDONED_DAYS . ' days')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be removed')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $json = $this->json($input);
        $dryRun = (bool)$input->getOption('dry-run');
        $abandoned = (bool)$input->getOption('not-uploaded');
        $includeTrash = (bool)$input->getOption('include-trash');
        if ($abandoned && $includeTrash) { throw new \InvalidArgumentException('--include-trash does not apply to --not-uploaded'); }
        $filter = FileCheckFilter::from($input->getOption('user'), $input->getOption('source'),
            $abandoned ? FileCheckFilter::NOT_UPLOADED : FileCheckService::MISSING, null, $input->getOption('asset'));
        $count = $abandoned ? $this->service->countAbandoned($filter) : $this->checks->count($filter, true);
        if ($count > 0 && !$dryRun && !$input->getOption('force')) {
            if ($json || !$input->isInteractive()) { throw new \InvalidArgumentException('Use --force to remove entries without confirmation, or --dry-run'); }
            $question = new ConfirmationQuestion($abandoned
                ? "Remove the database entries of $count photos that were never uploaded? [y/N] "
                : "Search again for $count missing files and remove the database entries of those that are gone? [y/N] ", false);
            if (!$this->getHelper('question')->ask($input, $output, $question)) { return self::SUCCESS; }
        }
        $onResult = function (array $row, string $outcome) use ($output, $json, $dryRun): void {
            if ($json) { return; }
            $label = $outcome === 'removed' ? ($dryRun ? 'would remove' : 'removed') : "kept: $outcome";
            $output->writeln("[$label] #{$row['id']} {$row['user_id']}: " . ($row['path'] ?? $row['filename']), OutputInterface::OUTPUT_RAW);
        };
        $result = $abandoned ? $this->service->cleanupAbandoned($filter, $dryRun, onResult: $onResult)
            : $this->service->cleanup($filter, $includeTrash, $dryRun, onResult: $onResult);
        unset($result['next']);
        if ($json) { $this->writeJson($output, $result + ['dryRun' => $dryRun]); return self::SUCCESS; }
        foreach ($result as $name => $value) { $output->writeln("$name: $value"); }
        return self::SUCCESS;
    }
}
