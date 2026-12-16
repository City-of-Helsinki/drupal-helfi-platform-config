<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\helfi_ai\District\DistrictGuessScheduler;
use Drupal\helfi_ai\Event\DistrictGuessInputEvent;
use Drupal\helfi_ai\Service\TextServicesGenerator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Tests deciding what is guessed and from which text.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessScheduler::class)]
#[UsesClass(DistrictGuessInputEvent::class)]
class DistrictGuessSchedulerTest extends UnitTestCase {

  /**
   * The event dispatcher.
   */
  private EventDispatcher $eventDispatcher;

  /**
   * The account switcher mock.
   */
  private AccountSwitcherInterface&MockObject $accountSwitcher;

  /**
   * The account switcher calls, in order.
   *
   * @var list<string>
   */
  private array $switches = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->eventDispatcher = new EventDispatcher();
    $this->accountSwitcher = $this->createMock(AccountSwitcherInterface::class);
    $this->accountSwitcher->method('switchTo')
      ->willReturnCallback(function (AccountInterface $account) {
        $this->switches[] = $account instanceof AnonymousUserSession && $account->isAnonymous() ? 'anonymous' : 'other';
        return $this->accountSwitcher;
      });
    $this->accountSwitcher->method('switchBack')
      ->willReturnCallback(function () {
        $this->switches[] = 'back';
        return $this->accountSwitcher;
      });
  }

  /**
   * Creates the scheduler.
   */
  private function createScheduler(): DistrictGuessScheduler {
    return new DistrictGuessScheduler($this->eventDispatcher, $this->accountSwitcher);
  }

  /**
   * Adds an input event listener.
   *
   * @param callable $listener
   *   The listener.
   */
  private function listen(callable $listener): void {
    $this->eventDispatcher->addListener(DistrictGuessInputEvent::class, $listener);
  }

  /**
   * Creates an entity translation that anonymous users can view.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface&\PHPUnit\Framework\MockObject\MockObject
   *   The entity translation.
   */
  private function createTranslation(): ContentEntityInterface&MockObject {
    $translation = $this->createMock(ContentEntityInterface::class);
    $translation->method('access')->willReturn(TRUE);
    return $translation;
  }

  /**
   * Tests checking for subscribers.
   */
  public function testHasSubscribers(): void {
    $scheduler = $this->createScheduler();
    $this->assertFalse($scheduler->hasSubscribers());

    $this->listen(fn () => NULL);
    $this->assertTrue($scheduler->hasSubscribers());
  }

  /**
   * Tests building the input as the anonymous user.
   */
  public function testBuildInput(): void {
    $translation = $this->createTranslation();
    $this->listen(function (DistrictGuessInputEvent $event) use ($translation): void {
      $this->assertSame($translation, $event->entity);
      $this->assertSame(['anonymous'], $this->switches);
      $event->setText("  \n Kaivotyöt Kampissa \t ");
    });

    $this->assertSame('Kaivotyöt Kampissa', $this->createScheduler()->buildInput($translation));
    $this->assertSame(['anonymous', 'back'], $this->switches);
  }

  /**
   * Tests that the session is switched back when a listener throws.
   */
  public function testBuildInputListenerThrows(): void {
    $this->listen(function (): void {
      throw new \RuntimeException('Listener failed');
    });

    try {
      $this->createScheduler()->buildInput($this->createTranslation());
      $this->fail('No exception thrown');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('Listener failed', $e->getMessage());
    }
    $this->assertSame(['anonymous', 'back'], $this->switches);
  }

  /**
   * Tests that an empty text gives NULL.
   *
   * @param string|null $text
   *   The text set by the listener.
   */
  #[TestWith([NULL])]
  #[TestWith([''])]
  #[TestWith([" \n\t "])]
  public function testBuildInputEmpty(?string $text): void {
    $this->listen(fn (DistrictGuessInputEvent $event) => $event->setText($text));

    $this->assertNull($this->createScheduler()->buildInput($this->createTranslation()));
  }

  /**
   * Tests that no listener gives NULL.
   */
  public function testBuildInputWithoutListeners(): void {
    $this->assertNull($this->createScheduler()->buildInput($this->createTranslation()));
    $this->assertSame(['anonymous', 'back'], $this->switches);
  }

  /**
   * Tests that a long text is passed on whole.
   */
  public function testBuildInputKeepsLongText(): void {
    $long = str_repeat('ö', TextServicesGenerator::MAX_CONTENT_LENGTH + 5);
    $this->listen(fn (DistrictGuessInputEvent $event) => $event->setText($long));

    $this->assertSame($long, $this->createScheduler()->buildInput($this->createTranslation()));
  }

  /**
   * Tests that content anonymous users cannot view is skipped.
   */
  public function testBuildInputWithoutAccess(): void {
    $this->listen(function (DistrictGuessInputEvent $event): void {
      $event->setText('Kaivotyöt Kampissa');
    });
    $translation = $this->createMock(ContentEntityInterface::class);
    $translation->expects($this->once())
      ->method('access')
      ->with('view', $this->callback(fn (AccountInterface $account) => $account->isAnonymous()))
      ->willReturn(FALSE);

    $this->assertNull($this->createScheduler()->buildInput($translation));
    $this->assertSame([], $this->switches);
  }

  /**
   * Tests hashing a text.
   */
  public function testHash(): void {
    $this->assertSame(hash('sha256', 'Teksti'), DistrictGuessScheduler::hash('Teksti'));
    $this->assertNotSame(DistrictGuessScheduler::hash('Teksti'), DistrictGuessScheduler::hash('Teksti.'));
  }

}
