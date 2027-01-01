<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Command;

use OCA\ApplePhotosConnector\Db\FileCheckRepository;
use OCA\ApplePhotosConnector\Service\FileCheckService;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class FilesCheckCommand extends FilesCommand {
    public function __construct(private FileCheckRepository $checks, private FileCheckService $service) {
        parent::__construct('apple-photos-connector:files:check');
    }

    protected function configure(): void {
        $this->setDescription('Compare imported files with Nextcloud (presence and size); changes no files or references')->addSelectionOptions()
            ->addOption('full', null, InputOption::VALUE_NONE, 'Also read every file and compare its SHA-256 checksum');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        return $this->runChecks($input, $output, $this->service,
            $input->getOption('full') ? FileCheckService::FULL : FileCheckService::QUICK, $this->checks->count($this->filter($input), true));
    }
}
