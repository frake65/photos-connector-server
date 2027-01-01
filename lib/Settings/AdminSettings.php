<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Settings;

use OCA\ApplePhotosConnector\AppInfo\Application;
use OCA\ApplePhotosConnector\Db\FileCheckRepository;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;

class AdminSettings implements ISettings {
    public function __construct(private FileCheckRepository $checks, private IURLGenerator $urls) {}

    public function getForm(): TemplateResponse {
        return new TemplateResponse(Application::APP_ID, 'settings/admin', [
            'users' => $this->checks->users(),
            'listUrl' => $this->urls->linkToRoute(Application::APP_ID . '.file_check.index'),
            'checkUrl' => $this->urls->linkToRoute(Application::APP_ID . '.file_check.check'),
            'cleanupUrl' => $this->urls->linkToRoute(Application::APP_ID . '.file_check.cleanup'),
            'excludeUrl' => $this->urls->linkToRoute(Application::APP_ID . '.file_check.exclude'),
            'readmitUrl' => $this->urls->linkToRoute(Application::APP_ID . '.file_check.readmit'),
            'albumsUrl' => $this->urls->linkToRoute(Application::APP_ID . '.album_check.index'),
            'repairUrl' => $this->urls->linkToRoute(Application::APP_ID . '.album_check.repair'),
        ], '');
    }
    public function getSection(): string { return Application::APP_ID; }
    public function getPriority(): int { return 50; }
}
