<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Marcel Scherello
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ShareReview\Tests\Unit\Service;

use OCA\ShareReview\Db\ShareMapper;
use OCA\ShareReview\Helper\CircleHelper;
use OCA\ShareReview\Helper\DeckHelper;
use OCA\ShareReview\Helper\GroupHelper;
use OCA\ShareReview\Helper\TalkHelper;
use OCA\ShareReview\Helper\UserHelper;
use OCA\ShareReview\Service\ShareService;
use OCA\ShareReview\Sources\ISource;
use OCA\ShareReview\Sources\SourceEvent;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IManager as ShareManager;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class ShareServiceTest extends TestCase {
	private LoggerInterface&MockObject $logger;
	private IEventDispatcher&MockObject $dispatcher;

	protected function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->dispatcher = $this->createMock(IEventDispatcher::class);
	}

	private function getService(): ShareService {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$userSession = $this->createMock(IUserSession::class);
		$userSession->method('getUser')->willReturn($user);

		$shareMapper = $this->createMock(ShareMapper::class);
		$shareMapper->method('findAll')->willReturn([]);

		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		return new ShareService(
			$this->createMock(IAppConfig::class),
			$this->createMock(IConfig::class),
			$this->logger,
			$this->createMock(ShareManager::class),
			$shareMapper,
			$this->createMock(IRootFolder::class),
			$userSession,
			$this->createMock(UserHelper::class),
			$this->createMock(GroupHelper::class),
			$this->createMock(TalkHelper::class),
			$this->createMock(DeckHelper::class),
			$this->createMock(CircleHelper::class),
			$this->dispatcher,
			$l10n,
		);
	}

	/**
	 * @param array<class-string<ISource>, ISource> $sources
	 */
	private function registerSources(array $sources): void {
		foreach ($sources as $class => $source) {
			\OC::$server->getRegisteredAppContainer('sharereview')->registerService($class, static fn () => $source);
		}
		$classes = array_keys($sources);
		$this->dispatcher->method('dispatchTyped')->willReturnCallback(static function (object $event) use ($classes): void {
			if ($event instanceof SourceEvent) {
				foreach ($classes as $class) {
					$event->registerSource($class);
				}
			}
		});
	}

	private function source(string $name, array|\Throwable $shares): ISource {
		return match ($name) {
			'First' => new FirstTestSource($shares),
			'Broken' => new BrokenTestSource($shares),
			'Second' => new SecondTestSource($shares),
		};
	}

	private static function share(string $id, string $object): array {
		return [
			'id' => $id,
			'object' => $object,
			'initiator' => 'alice',
			'type' => 0,
			'recipient' => 'bob',
			'permissions' => 1,
			'time' => '2026-12-22 09:10:51',
			'action' => '',
		];
	}

	public function testAppSharesOfAllSourcesAreListed(): void {
		$this->registerSources([
			FirstTestSource::class => $this->source('First', [self::share('1', 'Report A')]),
			SecondTestSource::class => $this->source('Second', [self::share('2', 'Deck board')]),
		]);
		$this->logger->expects($this->never())->method('error');

		$result = $this->getService()->read(false);

		$this->assertSame(['First', 'Second'], array_column($result, 'app'));
		$this->assertSame(['Report A', 'Deck board'], array_column($result, 'object'));
	}

	public function testFailingSourceIsSkippedAndLogged(): void {
		$this->registerSources([
			FirstTestSource::class => $this->source('First', [self::share('1', 'Report A')]),
			BrokenTestSource::class => $this->source('Broken', new \TypeError('Return value must be of type string, null returned')),
			SecondTestSource::class => $this->source('Second', [self::share('2', 'Deck board')]),
		]);
		$this->logger->expects($this->once())
			->method('error')
			->with(
				'Could not get shares from data source Broken',
				$this->callback(static fn (array $context): bool => ($context['exception'] ?? null) instanceof \TypeError),
			);

		$result = $this->getService()->read(false);

		$this->assertSame(['First', 'Second'], array_column($result, 'app'));
	}

	public function testSourceFailingWithExceptionIsSkipped(): void {
		$this->registerSources([
			BrokenTestSource::class => $this->source('Broken', new \RuntimeException('database gone')),
			SecondTestSource::class => $this->source('Second', [self::share('2', 'Deck board')]),
		]);
		$this->logger->expects($this->once())->method('error');

		$result = $this->getService()->read(true);

		$this->assertSame(['Second'], array_column($result, 'app'));
	}

	public function testSharesCollectedBeforeASourceFailsAreKept(): void {
		$this->registerSources([
			BrokenTestSource::class => $this->source('Broken', [
				self::share('1', 'Report A'),
				'not an array',
			]),
			SecondTestSource::class => $this->source('Second', [self::share('2', 'Deck board')]),
		]);
		$this->logger->expects($this->once())->method('error');

		$result = $this->getService()->read(false);

		$this->assertSame(['Report A', 'Deck board'], array_column($result, 'object'));
	}
}

abstract class AbstractTestSource implements ISource {
	protected string $name;

	public function __construct(
		private array|\Throwable $shares,
	) {
	}

	public function getName(): string {
		return $this->name;
	}

	public function getShares(): array {
		if ($this->shares instanceof \Throwable) {
			throw $this->shares;
		}
		return $this->shares;
	}

	public function deleteShare(string $shareId): bool {
		return true;
	}
}

class FirstTestSource extends AbstractTestSource {
	protected string $name = 'First';
}

class BrokenTestSource extends AbstractTestSource {
	protected string $name = 'Broken';
}

class SecondTestSource extends AbstractTestSource {
	protected string $name = 'Second';
}
