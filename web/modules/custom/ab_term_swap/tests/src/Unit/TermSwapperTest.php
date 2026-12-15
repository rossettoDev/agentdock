<?php

declare(strict_types=1);

namespace Drupal\Tests\ab_term_swap\Unit;

use Drupal\ab_term_swap\TermSwapper;
use PHPUnit\Framework\TestCase;

/**
 * Verifies visible-text replacement and the parts that must stay intact.
 *
 * @group ab_term_swap
 */
class TermSwapperTest extends TestCase {

  /**
   * The swapper under test.
   */
  private TermSwapper $swapper;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->swapper = new TermSwapper();
  }

  /**
   * Visible copy changes and executable or submitted text does not.
   */
  public function testHtmlSwapSkipsCodeAndFormValues(): void {
    $html = <<<'HTML'
<!DOCTYPE html>
<html><head><title>Mercantil</title></head>
<body>
<p class="Mercantil">O Mercantil fechou.</p>
<script>var nome = "Mercantil";</script>
<style>.Mercantil { color: red; }</style>
<textarea>Mercantil</textarea>
<input value="Mercantil" placeholder="Mercantil">
<a href="/Mercantil" title="Mercantil">Mercantil</a>
<span>mercantilismo</span>
</body></html>
HTML;
    $swapped = $this->swapper->swapHtml($html, 'Mercantil', 'Empresa 1');

    $this->assertStringContainsString('<title>Empresa 1</title>', $swapped);
    $this->assertStringContainsString('O Empresa 1 fechou.', $swapped);
    $this->assertStringContainsString('class="Mercantil"', $swapped);
    $this->assertStringContainsString('var nome = "Mercantil";', $swapped);
    $this->assertStringContainsString('.Mercantil { color: red; }', $swapped);
    $this->assertStringContainsString('<textarea>Mercantil</textarea>', $swapped);
    $this->assertStringContainsString('value="Mercantil"', $swapped);
    $this->assertStringContainsString('placeholder="Empresa 1"', $swapped);
    $this->assertStringContainsString('href="/Mercantil"', $swapped);
    $this->assertStringContainsString('title="Empresa 1"', $swapped);
    $this->assertStringContainsString('>Empresa 1</a>', $swapped);
    $this->assertStringContainsString('mercantilismo', $swapped);
  }

  /**
   * The replacement is text, even when it looks like markup.
   */
  public function testReplacementIsEscaped(): void {
    $swapped = $this->swapper->swapHtml('<p>Mercantil</p>', 'Mercantil', 'Empresa <1>');
    $this->assertStringContainsString('Empresa &lt;1&gt;', $swapped);
    $this->assertStringNotContainsString('<1>', $swapped);
  }

  /**
   * AJAX selectors stay intact and the inserted HTML changes.
   */
  public function testStructureSkipsSelectors(): void {
    $command = [
      'command' => 'insert',
      'selector' => '#Mercantil',
      'data' => '<p>Mercantil</p>',
      'settings' => ['name' => 'Mercantil'],
    ];
    $swapped = $this->swapper->swapStructure($command, 'Mercantil', 'Empresa 1');
    $this->assertSame('#Mercantil', $swapped['selector']);
    $this->assertSame('Mercantil', $swapped['settings']['name']);
    $this->assertSame('<p>Empresa 1</p>', $swapped['data']);
  }

}
