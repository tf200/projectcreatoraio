<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Controller;

use OCA\ProjectCreatorAIO\AppInfo\Application;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Config\IUserConfig;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * The guided tour's welcome card is shown once per person: this remembers
 * whether they have seen it (started the tour, or chose Later).
 *
 * @psalm-suppress UnusedClass
 */
class TourApiController extends Controller {
	public const KEY_SEEN = 'tour_seen';

	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $userSession,
		private IUserConfig $userConfig,
	) {
		parent::__construct($appName, $request);
	}

	#[NoAdminRequired]
	public function state(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['message' => 'Not signed in'], Http::STATUS_UNAUTHORIZED);
		}
		return new JSONResponse(['seen' => $this->userConfig->getValueBool($user->getUID(), Application::APP_ID, self::KEY_SEEN, false)]);
	}

	#[NoAdminRequired]
	public function markSeen(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['message' => 'Not signed in'], Http::STATUS_UNAUTHORIZED);
		}
		$this->userConfig->setValueBool($user->getUID(), Application::APP_ID, self::KEY_SEEN, true);
		return new JSONResponse(['seen' => true]);
	}
}
