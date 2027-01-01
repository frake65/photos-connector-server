<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Command;

use OCA\ApplePhotosConnector\Db\FileCheckRepository;
use OCA\ApplePhotosConnector\Service\FileCheckService;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class FilesRescanCommand extends FilesCommand {
    public function __construct(private FileCheckRepository $checks, private FileCheckService $service) {
        parent::__construct('apple-photos-connector:files:rescan');
    }

    protected function configure(): void {
        $this->setDescription('Re-read imported files from storage, verify their content and correct outdated references')->addSelectionOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        return $this->runChecks($input, $output, $this->service, FileCheckService::RESCAN, $this->checks->count($this->filter($input), true));
    }
}
