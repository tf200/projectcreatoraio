<?php

declare(strict_types=1);

namespace OCA\ProjectCreatorAIO\Tests\Unit\Controller;

use OCA\ProjectCreatorAIO\Controller\TourApiController;
use OCP\Config\IUserConfig;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

final class TourApiControllerTest extends TestCase {
	public function testWelcomeCardIsUnseenUntilMarked(): void {
		$stored = [];
		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueBool')->willReturnCallback(static function (string $uid, string $app, string $key, bool $default) use (&$stored) {
			return $stored[$uid][$app][$key] ?? $default;
		});
		$config->method('setValueBool')->willReturnCallback(static function (string $uid, string $app, string $key, bool $value) use (&$stored) {
			$stored[$uid][$app][$key] = $value;
			return true;
		});
		$controller = $this->controller($config);

		self::assertSame(['seen' => false], $controller->state()->getData());
		self::assertSame(['seen' => true], $controller->markSeen()->getData());
		self::assertSame(['seen' => true], $controller->state()->getData());
		self::assertSame(true, $stored['alice']['projectcreatoraio']['tour_seen']);
	}

	public function testSignedOutGetsNoAnswer(): void {
		$config = $this->createMock(IUserConfig::class);
		$config->expects(self::never())->method('setValueBool');
		$controller = $this->controller($config, false);

		self::assertSame(401, $controller->state()->getStatus());
		self::assertSame(401, $controller->markSeen()->getStatus());
	}

	private function controller(IUserConfig $config, bool $user = true): TourApiController {
		$session = $this->createMock(IUserSession::class);
		if ($user) {
			$account = $this->createMock(IUser::class);
			$account->method('getUID')->willReturn('alice');
			$session->method('getUser')->willReturn($account);
		} else {
			$session->method('getUser')->willReturn(null);
		}
		return new TourApiController('projectcreatoraio', $this->createMock(IRequest::class), $session, $config);
	}
}
