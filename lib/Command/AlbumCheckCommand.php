<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Command;

use OCA\ApplePhotosConnector\Service\AlbumCheckService;
use OCA\ApplePhotosConnector\Service\FileCheckFilter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class AlbumCheckCommand extends FilesCommand {
    public function __construct(private AlbumCheckService $service) { parent::__construct('apple-photos-connector:album:check'); }

    protected function configure(): void {
        $this->setDescription('Compare transferred Apple albums with Nextcloud Photos; changes nothing')->addFilterOptions()
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'List albums with this status: '
                . implode(', ', [...AlbumCheckService::STATUSES, AlbumCheckService::PROBLEMS]), AlbumCheckService::PROBLEMS)
            ->addOption('album', null, InputOption::VALUE_REQUIRED, 'Show the affected photos of this album ID (at most 100)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $json = $this->json($input);
        $id = $input->getOption('album');
        if ($id !== null) {
            if (!ctype_digit((string)$id)) { throw new \InvalidArgumentException('--album must be a number'); }
            $result = $this->service->photos((int)$id);
            if ($json) { $this->writeJson($output, $result); return self::SUCCESS; }
            $output->writeln(self::line($result['album']), OutputInterface::OUTPUT_RAW);
            foreach ($result['photos'] as $photo) {
                $output->writeln("  [{$photo['state']}] #{$photo['asset']} " . ($photo['path'] ?? $photo['filename']), OutputInterface::OUTPUT_RAW);
            }
            return self::SUCCESS;
        }
        $filter = FileCheckFilter::from($input->getOption('user'), $input->getOption('source'));
        $albums = AlbumCheckService::select($this->service->albums($filter->user), source: $filter->source);
        $selected = AlbumCheckService::select($albums, $input->getOption('status'));
        $summary = AlbumCheckService::summary($albums);
        if ($json) {
            $this->writeJson($output, ['summary' => $summary, 'albums' => $selected]);
        } else {
            foreach ($selected as $album) { $output->writeln(self::line($album), OutputInterface::OUTPUT_RAW); }
            foreach ($summary as $status => $count) { $output->writeln("$status: $count"); }
        }
        return AlbumCheckService::select($albums, AlbumCheckService::PROBLEMS) === [] ? self::SUCCESS : self::FAILURE;
    }

    private static function line(array $album): string {
        return "[{$album['status']}] #{$album['id']} {$album['user']}: {$album['name']} (photos: {$album['photos']}, missing: {$album['missing']}, "
            . "outdated: {$album['outdated']}, not uploaded: {$album['notUploaded']})";
    }
}
