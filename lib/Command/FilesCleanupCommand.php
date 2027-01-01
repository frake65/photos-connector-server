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
        $this->setDescription('Remove database entries of files whose last check was "missing", after searching for them again')->addFilterOptions()
            ->addOption('asset', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only this asset ID, as shown by files:list (repeatable)')
            ->addOption('include-trash', null, InputOption::VALUE_NONE, 'Also remove entries of files that are in the trash')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would be removed')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Do not ask for confirmation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $json = $this->json($input);
        $dryRun = (bool)$input->getOption('dry-run');
        $filter = FileCheckFilter::from($input->getOption('user'), $input->getOption('source'), FileCheckService::MISSING, null, $input->getOption('asset'));
        $count = $this->checks->count($filter, true);
        if ($count > 0 && !$dryRun && !$input->getOption('force')) {
            if ($json || !$input->isInteractive()) { throw new \InvalidArgumentException('Use --force to remove entries without confirmation, or --dry-run'); }
            $question = new ConfirmationQuestion("Search again for $count missing files and remove the database entries of those that are gone? [y/N] ", false);
            if (!$this->getHelper('question')->ask($input, $output, $question)) { return self::SUCCESS; }
        }
        $result = $this->service->cleanup($filter, (bool)$input->getOption('include-trash'), $dryRun, onResult: function (array $row, string $outcome) use ($output, $json, $dryRun): void {
            if ($json) { return; }
            $label = $outcome === 'removed' ? ($dryRun ? 'would remove' : 'removed') : "kept: $outcome";
            $output->writeln("[$label] #{$row['id']} {$row['user_id']}: {$row['path']}", OutputInterface::OUTPUT_RAW);
        });
        unset($result['next']);
        if ($json) { $this->writeJson($output, $result + ['dryRun' => $dryRun]); return self::SUCCESS; }
        foreach ($result as $name => $value) { $output->writeln("$name: $value"); }
        return self::SUCCESS;
    }
}
