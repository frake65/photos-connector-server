<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Command;

use OCA\ApplePhotosConnector\Db\FileCheckRepository;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class FilesStatusCommand extends FilesCommand {
    public function __construct(private FileCheckRepository $checks) { parent::__construct('apple-photos-connector:files:status'); }

    protected function configure(): void {
        $this->setDescription('Count imported files by the result of their last check')->addFilterOptions();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $json = $this->json($input);
        $summary = $this->checks->summary($this->filter($input));
        if ($json) { $this->writeJson($output, $summary); return self::SUCCESS; }
        foreach ($summary as $status => $count) { $output->writeln("$status: $count"); }
        return self::SUCCESS;
    }
}
