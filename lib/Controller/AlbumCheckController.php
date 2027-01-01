<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Controller;

use OCA\ApplePhotosConnector\AppInfo\Application;
use OCA\ApplePhotosConnector\Service\AlbumCheckService;
use OCA\ApplePhotosConnector\Service\FileCheckFilter;
use OCA\ApplePhotosConnector\Service\PhotosUnavailable;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Album part of the administration page; administrators with a request token only, like FileCheckController. */
class AlbumCheckController extends Controller {
    private const SECONDS = 5.0;
    private const PAGE = 50;

    public function __construct(IRequest $request, private AlbumCheckService $service) {
        parent::__construct(Application::APP_ID, $request);
    }

    public function index(): JSONResponse {
        return $this->respond(function (): array {
            $filter = FileCheckFilter::from($this->request->getParam('user'), null, null, $this->request->getParam('search'));
            $status = $this->request->getParam('status');
            if ($status !== null && !is_string($status)) { throw new \InvalidArgumentException('Invalid filter'); }
            $albums = AlbumCheckService::select($this->service->albums($filter->user), search: $filter->search);
            $selected = AlbumCheckService::select($albums, $status === '' ? null : $status);
            $offset = max(0, (int)$this->request->getParam('offset'));
            return ['summary' => AlbumCheckService::summary($albums), 'total' => count($selected), 'offset' => $offset,
                'limit' => self::PAGE, 'albums' => array_slice($selected, $offset, self::PAGE)];
        });
    }

    public function show(int $id): JSONResponse {
        return $this->respond(fn (): array => $this->service->photos($id));
    }

    public function repair(): JSONResponse {
        return $this->respond(function (): array {
            $ids = FileCheckFilter::from(assetIds: $this->request->getParam('ids'))->assetIds;
            $after = $this->request->getParam('after') ?? [0, 0];
            if (!is_array($after) || !array_is_list($after) || count($after) !== 2 || !is_int($after[0]) || !is_int($after[1])) {
                throw new \InvalidArgumentException('Invalid cursor');
            }
            set_time_limit(0);
            return $this->service->repair($ids, $after, self::SECONDS);
        });
    }

    private function respond(callable $work): JSONResponse {
        try { return new JSONResponse($work()); }
        catch (\InvalidArgumentException $error) { return new JSONResponse(['error' => $error->getMessage()], 400); }
        catch (PhotosUnavailable $error) { return new JSONResponse(['error' => $error->getMessage(), 'photosUnavailable' => true], 409); }
    }
}
