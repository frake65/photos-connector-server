<?php
declare(strict_types=1);
namespace OCA\ApplePhotosConnector\Controller;

use OCA\ApplePhotosConnector\AppInfo\Application;
use OCA\ApplePhotosConnector\Service\InventoryService;
use OCA\ApplePhotosConnector\Service\ImportRunFailure;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\DB\Exception as DBException;
use OCP\IRequest;
use OCP\IUserSession;

class InventoryController extends Controller {
    /** Day `api/v1/inventory` was deprecated (RFC 9745 `Deprecation` header, Unix time). */
    public const V1_DEPRECATED_AT = 1797811200; // 2026-12-21T00:00:00Z
    public const V2_INVENTORY_PATH = '/index.php/apps/apple_photos_connector/api/v2/inventory';

    public function __construct(IRequest $request, private InventoryService $service, private IUserSession $userSession) {
        parent::__construct(Application::APP_ID, $request);
    }

    /**
     * Deprecated: the Mac and iOS clients use createV2(). Kept working until a
     * later release removes it; every reply names its successor.
     */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function create(): JSONResponse {
        return self::markDeprecated($this->createV1());
    }

    public static function markDeprecated(JSONResponse $response): JSONResponse {
        $response->addHeader('Deprecation', '@' . self::V1_DEPRECATED_AT);
        $response->addHeader('Link', '<' . self::V2_INVENTORY_PATH . '>; rel="successor-version"');
        return $response;
    }

    private function createV1(): JSONResponse {
        $user = $this->userSession->getUser();
        if ($user === null) { return new JSONResponse(['error' => 'Authentication required'], 401); }
        // Only app-password/Basic-auth API calls; never allow cookie-only CSRF writes.
        if (!$this->request->getHeader('Authorization') || !str_starts_with(strtolower($this->request->getHeader('Authorization')), 'basic ')) {
            return new JSONResponse(['error' => 'HTTP Basic authentication with an app password required'], 401);
        }
        if (strtolower(trim(explode(';', $this->request->getHeader('Content-Type'))[0])) !== 'application/json') {
            return new JSONResponse(['error' => 'Content-Type application/json required'], 415);
        }
        $source = $this->request->getParam('source');
        $assets = $this->request->getParam('assets');
        try {
            return new JSONResponse($this->service->ingest($user->getUID(), $source, $assets));
        } catch (ImportRunFailure $failure) {
            $error = $failure->getPrevious();
            if ($error instanceof \InvalidArgumentException) {
                return new JSONResponse(['runId' => $failure->runId, 'error' => $error->getMessage()], 400);
            }
            if ($error instanceof DBException && $error->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                return new JSONResponse(['runId' => $failure->runId, 'error' => 'Concurrent source registration; retry the inventory'], 409);
            }
            return new JSONResponse(['runId' => $failure->runId, 'error' => 'Inventory processing failed'], 500);
        } catch (DBException $error) {
            // Initial run creation failed, so no persistent runId can be promised.
            return new JSONResponse(['error' => 'Unable to create inventory run'], 503);
        }
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function createV2(): JSONResponse {
        $user = $this->userSession->getUser();
        if ($user === null) { return new JSONResponse(['error' => 'Authentication required'], 401); }
        if (!$this->request->getHeader('Authorization') || !str_starts_with(strtolower($this->request->getHeader('Authorization')), 'basic ')) {
            return new JSONResponse(['error' => 'HTTP Basic authentication with an app password required'], 401);
        }
        if (strtolower(trim(explode(';', $this->request->getHeader('Content-Type'))[0])) !== 'application/json') {
            return new JSONResponse(['error' => 'Content-Type application/json required'], 415);
        }
        try {
            $result = $this->service->ingestIdempotent(
                $user->getUID(), $this->request->getParam('source'), $this->request->getParam('assets'),
                $this->request->getHeader('Idempotency-Key'), $this->request->getParam('scopeFolder')
            );
            return new JSONResponse($result);
        } catch (\InvalidArgumentException $error) {
            return new JSONResponse(['error' => $error->getMessage()], 400);
        } catch (\OCA\ApplePhotosConnector\Service\InventoryIdempotencyConflict $error) {
            return new JSONResponse(['error' => 'Idempotency key conflicts with a different request'], 409);
        } catch (DBException $error) {
            return new JSONResponse(['error' => 'Inventory processing failed'], 503);
        } catch (\Throwable) {
            return new JSONResponse(['error' => 'Inventory processing failed'], 500);
        }
    }
}
