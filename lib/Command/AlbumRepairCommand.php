<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Command;

use OCA\ApplePhotosConnector\Service\AlbumCheckService;
use OCA\ApplePhotosConnector\Service\FileCheckFilter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

final class AlbumRepairCommand extends FilesCommand {
    public function __construct(private AlbumCheckService $service) { parent::__construct('apple-photos-connector:album:repair'); }

    protected function configure(): void {
        $this->setDescription('Recreate missing albums and add missing photos, also those removed on purpose in Nextcloud')->addFilterOptions()
            ->addOption('album', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Album ID, as shown by album:check (repeatable)')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'Repair all albums with this status: '
                . implode(', ', [...AlbumCheckService::REPAIRABLE, AlbumCheckService::PROBLEMS]));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $json = $this->json($input);
        $filter = FileCheckFilter::from($input->getOption('user'), $input->getOption('source'));
        if ($input->getOption('status') === null && $input->getOption('album') === []) {
            throw new \InvalidArgumentException('Select albums with --album or --status');
        }
        $ids = array_map(static function (string $id): int {
            if (!ctype_digit($id)) { throw new \InvalidArgumentException('--album must be a number'); }
            return (int)$id;
        }, $input->getOption('album'));
        $albums = AlbumCheckService::select($this->service->albums($filter->user), $input->getOption('status'), source: $filter->source, ids: $ids);
        $total = ['albums' => 0, 'created' => 0, 'added' => 0, 'failed' => 0];
        foreach (array_chunk(array_column($albums, 'id'), AlbumCheckService::MAX_ALBUMS) as $chunk) {
            $result = $this->service->repair($chunk);
            foreach ($total as $key => $value) { $total[$key] = $value + $result[$key]; }
        }
        if ($json) { $this->writeJson($output, $total); }
        else {
            $output->writeln(["Albums repaired: {$total['albums']}", "Albums created: {$total['created']}", "Photos added or corrected: {$total['added']}", "Failed: {$total['failed']}"]);
            if ($total['failed'] > 0) { $output->writeln('Run apple-photos-connector:files:rescan first if files were moved or restored.'); }
        }
        return $total['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
