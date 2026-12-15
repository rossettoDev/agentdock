<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_term_swap\Kernel;

use Drupal\ab_term_swap\EventSubscriber\TermSwapSubscriber;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Render\HtmlResponse;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Verifies the flag gates the display swap.
 *
 * @group ab_term_swap
 */
class TermSwapSubscriberTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'ab_term_swap'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['ab_term_swap']);
  }

  /**
   * A marked flag replaces the term and still records the config cache tag.
   */
  public function testEnabledFlagSwapsHtml(): void {
    $this->configure(TRUE);
    $response = new HtmlResponse('<p>O Mercantil fechou.</p>');
    $this->dispatch($response, 'entity.node.canonical');
    $this->assertStringContainsString('Empresa 1', $response->getContent());
    $this->assertStringNotContainsString('Mercantil', $response->getContent());
    $tags = $response->getCacheableMetadata()->getCacheTags();
    $this->assertContains('config:ab_term_swap.settings', $tags);
  }

  /**
   * An unmarked flag leaves the page as it was stored.
   */
  public function testDisabledFlagLeavesHtml(): void {
    $this->configure(FALSE);
    $response = new HtmlResponse('<p>O Mercantil fechou.</p>');
    $this->dispatch($response, 'entity.node.canonical');
    $this->assertStringContainsString('Mercantil', $response->getContent());
    $this->assertStringNotContainsString('Empresa 1', $response->getContent());
    $tags = $response->getCacheableMetadata()->getCacheTags();
    $this->assertContains('config:ab_term_swap.settings', $tags);
  }

  /**
   * The settings screen keeps the original term so it can be edited.
   */
  public function testSettingsRouteIsNotSwapped(): void {
    $this->configure(TRUE);
    $response = new HtmlResponse('<p>Mercantil</p>');
    $this->dispatch($response, 'ab_term_swap.settings');
    $this->assertStringContainsString('Mercantil', $response->getContent());
  }

  /**
   * BigPipe and other AJAX fragments follow the same flag.
   */
  public function testAjaxFragmentIsSwapped(): void {
    $this->configure(TRUE);
    $response = new AjaxResponse();
    $response->addCommand(new ReplaceCommand('#Mercantil', '<p>Mercantil</p>'));
    $this->dispatch($response, 'entity.node.canonical');
    $commands = $response->getCommands();
    $this->assertSame('#Mercantil', $commands[0]['selector']);
    $this->assertSame('<p>Empresa 1</p>', $commands[0]['data']);
  }

  /**
   * JSON that is not a page stays unchanged.
   */
  public function testJsonApiIsNotSwapped(): void {
    $this->configure(TRUE);
    $response = new JsonResponse(['name' => 'Mercantil']);
    $this->dispatch($response, 'ab_api.task');
    $this->assertStringContainsString('Mercantil', (string) $response->getContent());
    $this->assertStringNotContainsString('Empresa 1', (string) $response->getContent());
  }

  /**
   * Plain HTML responses that are not HtmlResponse are still swapped.
   */
  public function testGenericHtmlResponseIsSwapped(): void {
    $this->configure(TRUE);
    $response = new Response('<p>Mercantil</p>', 200, ['Content-Type' => 'text/html']);
    $this->dispatch($response, 'entity.node.canonical');
    $this->assertStringContainsString('Empresa 1', (string) $response->getContent());
  }

  /**
   * Stores the example pair and the flag.
   */
  private function configure(bool $enabled): void {
    $this->config('ab_term_swap.settings')
      ->set('enabled', $enabled)
      ->set('source', 'Mercantil')
      ->set('replacement', 'Empresa 1')
      ->save();
  }

  /**
   * Runs the subscriber against a response.
   */
  private function dispatch(Response $response, string $route): void {
    $request = Request::create('/');
    $request->attributes->set('_route', $route);
    $event = new ResponseEvent(
      $this->container->get('http_kernel'),
      $request,
      HttpKernelInterface::MAIN_REQUEST,
      $response,
    );
    $this->container->get(TermSwapSubscriber::class)->onResponse($event);
  }

}
