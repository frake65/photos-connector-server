<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Controller;

use OCA\ApplePhotosConnector\AppInfo\Application;
use OCA\ApplePhotosConnector\Db\FileCheckRepository;
use OCA\ApplePhotosConnector\Service\FileCheckFilter;
use OCA\ApplePhotosConnector\Service\FileCheckService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Backend of the administration page. Deliberately without NoAdminRequired and
 * NoCSRFRequired: Nextcloud then admits administrators with a valid request
 * token only.
 */
class FileCheckController extends Controller {
    /** One request stays short; the page continues with the returned cursor. */
    private const SECONDS = 5.0;
    private const PAGE = 50;

    public function __construct(IRequest $request, private FileCheckRepository $checks, private FileCheckService $service) {
        parent::__construct(Application::APP_ID, $request);
    }

    public function index(): JSONResponse {
        try { $filter = $this->filter(); }
        catch (\InvalidArgumentException $error) { return new JSONResponse(['error' => $error->getMessage()], 400); }
        $offset = max(0, (int)$this->request->getParam('offset'));
        $scope = new FileCheckFilter($filter->user, null, null, $filter->search);
        return new JSONResponse([
            'summary' => $this->checks->summary($scope),
            'total' => $this->checks->count($filter),
            'checkable' => $this->checks->count($filter, true),
            'abandoned' => $filter->status === FileCheckFilter::NOT_UPLOADED ? $this->service->countAbandoned($filter) : 0,
            'offset' => $offset,
            'limit' => self::PAGE,
            'files' => array_map(self::file(...), $this->checks->page($filter, $offset, self::PAGE)),
        ]);
    }

    public function check(): JSONResponse {
        try {
            $filter = $this->filter();
            $mode = $this->request->getParam('mode');
            if (!is_string($mode)) { throw new \InvalidArgumentException('Unknown check mode'); }
            // Hashing one large video may outlast the browser or a proxy; its result is stored anyway.
            set_time_limit(0);
            ignore_user_abort(true);
            return new JSONResponse($this->service->run($filter, $mode, max(0, (int)$this->request->getParam('after')), null, self::SECONDS));
        } catch (\InvalidArgumentException $error) {
            return new JSONResponse(['error' => $error->getMessage()], 400);
        }
    }

    /**
     * Remove entries of missing files, or with status "not_uploaded" those of
     * abandoned uploads. The service verifies each entry again.
     */
    public function cleanup(): JSONResponse {
        try {
            $filter = $this->filter();
            $includeTrash = $this->request->getParam('includeTrash') ?? false;
            if (!is_bool($includeTrash)) { throw new \InvalidArgumentException('includeTrash must be a boolean'); }
            $after = max(0, (int)$this->request->getParam('after'));
            set_time_limit(0);
            return new JSONResponse($filter->status === FileCheckFilter::NOT_UPLOADED
                ? $this->service->cleanupAbandoned($filter, false, $after, self::SECONDS)
                : $this->service->cleanup($filter, $includeTrash, false, $after, self::SECONDS));
        } catch (\InvalidArgumentException $error) {
            return new JSONResponse(['error' => $error->getMessage()], 400);
        }
    }

    /** Keep imports from uploading missing files again; reversible with readmit(). */
    public function exclude(): JSONResponse {
        try {
            set_time_limit(0);
            return new JSONResponse($this->service->exclude($this->filter(), false, max(0, (int)$this->request->getParam('after')), self::SECONDS));
        } catch (\InvalidArgumentException $error) {
            return new JSONResponse(['error' => $error->getMessage()], 400);
        }
    }

    public function readmit(): JSONResponse {
        try {
            return new JSONResponse($this->service->readmit($this->filter(), false, max(0, (int)$this->request->getParam('after')), self::SECONDS));
        } catch (\InvalidArgumentException $error) {
            return new JSONResponse(['error' => $error->getMessage()], 400);
        }
    }

    private function filter(): FileCheckFilter {
        return FileCheckFilter::from($this->request->getParam('user'), null, $this->request->getParam('status'),
            $this->request->getParam('search'), $this->request->getParam('ids'));
    }

    private static function file(array $row): array {
        return [
            'id' => (int)$row['id'], 'user' => $row['user_id'], 'source' => $row['source_name'],
            'filename' => $row['filename'], 'path' => $row['path'], 'bytes' => $row['bytes'] === null ? null : (int)$row['bytes'],
            'status' => self::status($row), 'detail' => $row['detail'], 'foundPath' => $row['found_path'],
            'checkedAt' => $row['checked_at'], 'contentCheckedAt' => $row['content_checked_at'],
        ];
    }

    public static function status(array $row): string {
        return match (true) {
            $row['excluded_at'] !== null => FileCheckFilter::EXCLUDED,
            $row['target_id'] === null => FileCheckFilter::NOT_UPLOADED,
            default => $row['status'] ?? FileCheckFilter::UNCHECKED,
        };
    }
}
