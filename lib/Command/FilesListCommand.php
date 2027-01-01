<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Command;

use OCA\ApplePhotosConnector\Controller\FileCheckController;
use OCA\ApplePhotosConnector\Db\FileCheckRepository;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class FilesListCommand extends FilesCommand {
    public function __construct(private FileCheckRepository $checks) { parent::__construct('apple-photos-connector:files:list'); }

    protected function configure(): void {
        $this->setDescription('List imported files with the result of their last check, without checking them')->addSelectionOptions()
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum number of files', '100')
            ->addOption('offset', null, InputOption::VALUE_REQUIRED, 'Skip this many files', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $json = $this->json($input);
        foreach (['limit', 'offset'] as $name) {
            if (!ctype_digit((string)$input->getOption($name))) { throw new \InvalidArgumentException("--$name must be a number"); }
        }
        $filter = $this->filter($input);
        $files = array_map(static fn (array $row): array => [
            'asset' => (int)$row['id'], 'user' => $row['user_id'], 'source' => $row['source_id'],
            'path' => $row['path'] ?? $row['filename'], 'status' => FileCheckController::status($row), 'detail' => $row['detail'],
            'foundPath' => $row['found_path'], 'checkedAt' => $row['checked_at'], 'contentCheckedAt' => $row['content_checked_at'],
        ], $this->checks->page($filter, (int)$input->getOption('offset'), max(1, (int)$input->getOption('limit'))));
        $total = $this->checks->count($filter);
        if ($json) { $this->writeJson($output, ['total' => $total, 'files' => $files]); return self::SUCCESS; }
        foreach ($files as $file) { $output->writeln(self::describe($file), OutputInterface::OUTPUT_RAW); }
        $output->writeln(count($files) . " of $total files");
        return self::SUCCESS;
    }
}
